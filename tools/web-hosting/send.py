"""Publish a checked package to the selected, explicitly configured SSH accounts."""

import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile


def fail(message):
    raise SystemExit(message)


def configuration(selection):
    try:
        hosts = json.loads(os.environ["STASIS_HOSTS"])
        if not isinstance(hosts, dict) or not hosts:
            fail("No hosting targets are configured.")
        if selection and selection not in hosts:
            fail("The selected installation is not configured.")
        for name, target in hosts.items():
            if not re.fullmatch(r"[a-z0-9][a-z0-9-]{0,40}", name):
                fail("Invalid installation name.")
            fields = {"host", "port", "user", "host_key", "key_secret"}
            if not isinstance(target, dict) or set(target) not in (fields, fields | {"site"}):
                fail("Invalid installation fields.")
            if (
                not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}", target["host"])
                or not re.fullmatch(r"[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}", target["user"])
                or type(target["port"]) is not int
                or not 1 <= target["port"] <= 65535
                or not re.fullmatch(r"ssh-ed25519 [a-zA-Z0-9+/]+={0,2}", target["host_key"])
                or not re.fullmatch(r"STASIS_DEPLOY_KEY_[1-5]", target["key_secret"])
            ):
                fail("Invalid SSH settings.")
            if "site" in target and not (
                isinstance(target["site"], str)
                and len(target["site"]) <= 240
                and re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9._-]*(/[a-zA-Z0-9][a-zA-Z0-9._-]*)*", target["site"])
                and "public_html" not in target["site"].lower().split("/")
            ):
                fail("Invalid site path.")
        if len({target["key_secret"] for target in hosts.values()}) != len(hosts):
            fail("Each installation must use its own SSH key.")
        if len({(target["host"].lower(), target["port"], target["user"]) for target in hosts.values()}) != len(hosts):
            fail("Each installation must use a separate SSH account.")
        selected = [selection] if selection else sorted(hosts)
        if any(not os.environ.get(hosts[name]["key_secret"]) for name in selected):
            fail("An SSH private key for a selected installation is missing.")
        return [(name, hosts[name]) for name in selected]
    except (KeyError, TypeError, json.JSONDecodeError):
        fail("Invalid hosting configuration.")


def send(name, target, archive, revision, digest, sequence, attempt):
    host, port, user = target["host"], target["port"], target["user"]
    host_token = host if port == 22 else f"[{host}]:{port}"
    location = f"{user}@{host}"
    installation = f"stasis-{name}"
    site = target.get("site")
    directory = f"{site}/{installation}" if site else installation
    with tempfile.TemporaryDirectory() as temporary:
        access = Path(temporary)
        key = access / "identity"
        key.touch(mode=0o600)
        key.write_text(os.environ[target["key_secret"]].rstrip() + "\n")
        known_hosts = access / "known_hosts"
        known_hosts.write_text(f"{host_token} {target['host_key']}\n")
        options = [
            "-F", "/dev/null", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes",
            "-o", f"UserKnownHostsFile={known_hosts}", "-o", "GlobalKnownHostsFile=/dev/null",
            "-o", "IdentitiesOnly=yes", "-o", "ConnectTimeout=15", "-i", str(key),
        ]
        ssh = ["ssh", *options, "-p", str(port), location]
        remote_file = f"{directory}/incoming/{revision}-{sequence}-{attempt}.tar.gz"
        args = f"{installation} {revision} {digest} {sequence} {attempt}"
        with Path(__file__).with_name("deploy.sh").open("rb") as script:
            site_arg = site if site else "''"
            preflight = f"bash -s -- --check-upload {site_arg} {installation} {revision} - {sequence} {attempt}"
            subprocess.run([*ssh, preflight], stdin=script, check=True)
            subprocess.run(["scp", "-q", *options, "-P", str(port), str(archive), f"{location}:{remote_file}"], check=True)
            script.seek(0)
            if site:
                args += f" {site}"
            subprocess.run([*ssh, f"bash -s -- {args}"], stdin=script, check=True)


def main():
    selection = os.environ.get("STASIS_SELECTION", "")
    targets = configuration(selection)
    revision = os.environ["STASIS_REVISION"]
    sequence = os.environ["GITHUB_RUN_NUMBER"]
    attempt = os.environ["GITHUB_RUN_ATTEMPT"]
    if (
        not re.fullmatch(r"[0-9a-f]{40}", revision)
        or not re.fullmatch(r"[1-9][0-9]{0,10}", sequence)
        or not re.fullmatch(r"[1-9][0-9]{0,6}", attempt)
    ):
        fail("Invalid release identity.")
    archive = Path("release/stasis-web.tar.gz")
    with archive.open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    if Path(f"{archive}.sha256").read_text().split() != [digest, archive.name]:
        fail("The downloaded package checksum differs.")
    for name, target in targets:
        try:
            send(name, target, archive, revision, digest, sequence, attempt)
        except subprocess.CalledProcessError:
            fail(f"Publication stopped at {name}.")
        print(f"Published {name}.", flush=True)


if __name__ == "__main__":
    main()
