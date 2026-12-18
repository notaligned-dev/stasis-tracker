"""Exercise the release gate and publication across installations without network access."""

import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch


SCRIPT = Path(__file__).resolve().parents[1]
ROOT = SCRIPT.parents[1]
sys.path.insert(0, str(SCRIPT))
import send


class WorkflowTests(unittest.TestCase):
    def test_slow_old_build_does_not_replace_latest_pending_publication(self):
        workflow = (ROOT / ".github/workflows/web-hosting.yml").read_text(encoding="utf-8")
        publish = workflow.split("\n  publish:\n", 1)[1]
        concurrency = publish.split("    concurrency:\n", 1)[1].split("    steps:\n", 1)[0]
        self.assertRegex(concurrency, r"(?m)^\s+cancel-in-progress: false\s*$")
        queue = re.search(r"(?m)^\s+queue: (\w+)\s*$", concurrency)
        gate = re.search(r"(?m)^        run: \|\n((?:^          .*(?:\n|$))+)", publish)
        self.assertIsNotNone(gate)
        run_gate = "\n".join(line[10:] for line in gate[1].splitlines())

        # A is publishing while C finishes building. Slower, older B finishes
        # afterwards. Model the documented single/max waiting slots locally.
        pending = []
        for revision in ["C", "B"]:
            if not queue or queue[1] == "single":
                pending.clear()
            pending.append(revision)

        published = ["A"]
        with tempfile.TemporaryDirectory() as work:
            scratch = Path(work)
            gh = scratch / "gh"
            gh.write_text("#!/usr/bin/env bash\nprintf '%s\\n' C\n", encoding="utf-8")
            gh.chmod(0o700)
            for revision in pending:
                output = scratch / "output"
                output.write_text("", encoding="utf-8")
                subprocess.run(
                    [os.getenv("STASIS_TEST_BASH", "bash"), "-e", "-c", run_gate],
                    env={
                        **os.environ,
                        "PATH": f"{scratch}{os.pathsep}{os.environ['PATH']}",
                        "REVISION": revision,
                        "GITHUB_REPOSITORY": "synthetic/fixture",
                        "GITHUB_OUTPUT": output.as_posix(),
                        "GITHUB_STEP_SUMMARY": (scratch / "summary").as_posix(),
                    },
                    check=True,
                )
                if output.read_text(encoding="utf-8") == "publish=true\n":
                    published.append(revision)
        self.assertEqual(published, ["A", "C"])
        self.assertIn("needs: [source, build]", publish)
        self.assertIn("needs: [source, test]", workflow)


class TargetsTests(unittest.TestCase):
    def test_physical_target_preflights_and_uses_site_relative_paths(self):
        target = {
            "host": "127.0.0.1",
            "port": 2201,
            "user": "fixture",
            "host_key": "ssh-ed25519 YWJj",
            "key_secret": "STASIS_DEPLOY_KEY_1",
            "site": "sites/docs.fixture",
        }
        revision = "a" * 40
        digest = "b" * 64
        with patch.dict(os.environ, {"STASIS_DEPLOY_KEY_1": "synthetic"}):
            for invalid in ("", "/sites/site", "sites/../other", "site;true", "sites/public_html/other"):
                with self.subTest(invalid=invalid), patch.dict(os.environ, {
                    "STASIS_HOSTS": json.dumps({"team": {**target, "site": invalid}}),
                }), self.assertRaisesRegex(SystemExit, "Invalid site path"):
                    send.configuration("team")
            with patch.dict(os.environ, {"STASIS_HOSTS": json.dumps({"team": target})}):
                self.assertEqual(send.configuration("team"), [("team", target)])
            archive = Path("release/stasis-web.tar.gz")
            with patch.object(send.subprocess, "run") as process:
                send.send("team", target, archive, revision, digest, "3", "1")
                preflight, upload, release = [call.args[0] for call in process.call_args_list]
                self.assertEqual(preflight[0], "ssh")
                self.assertIn(f"--check-upload sites/docs.fixture stasis-team {revision} - 3 1", preflight[-1])
                self.assertEqual(upload[0], "scp")
                self.assertEqual(upload[-1], f"fixture@127.0.0.1:sites/docs.fixture/stasis-team/incoming/{revision}-3-1.tar.gz")
                self.assertTrue(release[-1].endswith("3 1 sites/docs.fixture"))
            with patch.object(send.subprocess, "run", side_effect=subprocess.CalledProcessError(1, ["ssh"])) as process:
                with self.assertRaises(subprocess.CalledProcessError):
                    send.send("team", target, archive, revision, digest, "3", "1")
                process.assert_called_once()

    def test_same_package_selection_and_first_failure(self):
        targets = {
            name: {
                "host": "127.0.0.1",
                "port": 2200 + index,
                "user": f"fixture{index}",
                "host_key": "ssh-ed25519 YWJj",
                "key_secret": f"STASIS_DEPLOY_KEY_{index}",
            }
            for index, name in enumerate(["alpha", "beta", "gamma"], 1)
        }
        synthetic = b"one synthetic package"
        digest = hashlib.sha256(synthetic).hexdigest()
        revision = "a" * 40
        previous = Path.cwd()
        with tempfile.TemporaryDirectory() as work:
            try:
                os.chdir(work)
                release = Path("release")
                release.mkdir()
                archive = release / "stasis-web.tar.gz"
                archive.write_bytes(synthetic)
                Path(f"{archive}.sha256").write_text(f"{digest}  {archive.name}\n", encoding="utf-8")
                with patch.dict(os.environ, {
                    "STASIS_HOSTS": json.dumps(targets),
                    "STASIS_SELECTION": "",
                    "STASIS_REVISION": revision,
                    "GITHUB_RUN_NUMBER": "4",
                    "GITHUB_RUN_ATTEMPT": "1",
                    **{target["key_secret"]: "synthetic" for target in targets.values()},
                }), patch.object(send, "send") as transmit:
                    send.main()
                    self.assertEqual(
                        [call.args for call in transmit.call_args_list],
                        [(name, target, archive, revision, digest, "4", "1") for name, target in targets.items()],
                    )

                    transmit.reset_mock()
                    transmit.side_effect = [None, subprocess.CalledProcessError(1, ["synthetic"])]
                    with self.assertRaisesRegex(SystemExit, "stopped at beta"):
                        send.main()
                    self.assertEqual([call.args[0] for call in transmit.call_args_list], ["alpha", "beta"])

                    transmit.reset_mock()
                    transmit.side_effect = None
                    with patch.dict(os.environ, {"STASIS_SELECTION": "gamma"}):
                        send.main()
                    transmit.assert_called_once_with("gamma", targets["gamma"], archive, revision, digest, "4", "1")
            finally:
                os.chdir(previous)


if __name__ == "__main__":
    unittest.main()
