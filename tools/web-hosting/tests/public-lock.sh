#!/usr/bin/env bash
set -euo pipefail

hosting=$(dirname -- "$0")/..
gateway=$(realpath -- "${1:-$hosting/public.php}")
sed -n '/^CGIPassAuth On$/,/^APACHE$/p' "$hosting/check-host.sh" | sed '$d' | cmp -- "$hosting/apache.htaccess" -
fixture=$(mktemp -d)
requestPid=
deployPid=
cleanup() {
    [[ -z $requestPid ]] || kill "$requestPid" 2>/dev/null || true
    [[ -z $deployPid ]] || kill "$deployPid" 2>/dev/null || true
    rm -rf -- "$fixture"
}
trap cleanup EXIT
cd -- "$fixture"

a=$(printf '%040d' 1)
b=$(printf '%040d' 2)
mkdir -p shared/sessions barrier releases/"$a"/{public,vendor} releases/"$b"/{public,vendor}
touch shared/requests.lock
ln -s -- "releases/$a" current

cat > instrument.php <<'PHP'
<?php
$source = file_get_contents($argv[1]);
$needle = '$release = @readlink($root.\'/current\');';
$source = str_replace($needle, $needle.' stasisTestBarrier("selected");', $source, $count);
if (1 !== $count) {
    throw new RuntimeException('The test could not place the selection barrier.');
}
file_put_contents($argv[2], $source);
PHP
cat > request.php <<'PHP'
<?php
namespace App {
    final class Kernel {
        public function __construct(...$args) {}
    }
}
namespace Symfony\Component\Dotenv {
    final class Dotenv {
        public function populate(...$args): void {}
    }
}
namespace Symfony\Component\HttpFoundation {
    final class Request {
        public static function createFromGlobals(): self { return new self(); }
        public function getPathInfo(): string { return $_SERVER['REQUEST_URI']; }
    }
}
namespace {
    function stasisTestBarrier(string $name): void {
        if (getenv('STASIS_TEST_BLOCK') !== 'yes') {
            return;
        }
        touch('barrier/'.$name);
        while (!is_file('barrier/allow-'.$name)) {
            clearstatcache();
            usleep(10000);
        }
    }

    $_SERVER['HTTP_HOST'] = getenv('STASIS_TEST_HOST') ?: 'tracker.test';
    $_SERVER['HTTPS'] = getenv('STASIS_TEST_HTTPS') ?: 'on';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    $_SERVER['HTTP_FORWARDED'] = 'proto=https';
    $_SERVER['REQUEST_METHOD'] = $argv[1];
    $_SERVER['REQUEST_URI'] = $argv[2];
    $_SERVER['SCRIPT_FILENAME'] = __DIR__.'/current/public/index.php';
    if ($legacyRelease = getenv('STASIS_TEST_LEGACY_RELEASE')) {
        $_SERVER['SCRIPT_FILENAME'] = __DIR__.'/releases/'.$legacyRelease.'/public/index.php';
        define('STASIS_WEB_ENTRY', $_SERVER['SCRIPT_FILENAME']);
    }
    http_response_code(200);
    register_shutdown_function(static function (): void {
        echo 'HTTP ', http_response_code(), "\n";
    });
    require $_SERVER['SCRIPT_FILENAME'];
}
PHP
for rev in "$a" "$b"; do
    php instrument.php "$gateway" "releases/$rev/public/index.php"
    cat > "releases/$rev/hosting.php" <<'PHP'
<?php
const STASIS_PACKAGE_DIR = __DIR__;
const STASIS_SHARED_DIR = __DIR__.'/../../shared';
function stasisSettings(): array { return ['STASIS_HOST' => 'tracker.test']; }
PHP
    cat > "releases/$rev/vendor/autoload_runtime.php" <<'PHP'
<?php
$resolve = require $_SERVER['SCRIPT_FILENAME'];
$resolve();
stasisTestBarrier('runtime');
echo 'Runtime ', basename(dirname(__DIR__)), "\n";
exit;
PHP
    printf '%s\n' "$rev" > "releases/$rev/REVISION"
done

waitFor() {
    local file=$1
    for attempt in $(seq 1 200); do
        [[ ! -e $file ]] || return 0
        sleep 0.02
    done
    echo "Missing marker $file." >&2
    return 1
}
assertResult() {
    local actual=$1 expected=$2
    if [[ $actual != "$expected" ]]; then
        printf 'Expected [%s], got [%s].\n' "$expected" "$actual" >&2
        exit 1
    fi
}

STASIS_TEST_BLOCK=yes php request.php PATCH '/api/projects' > request.log &
requestPid=$!
waitFor barrier/selected
touch shared/maintenance
if flock -xn shared/requests.lock true; then
    # RED: deployment can switch while a request has already selected A.
    ln -s -- "releases/$b" next
    mv -Tf -- next current
    rm -- shared/maintenance
    touch barrier/allow-selected barrier/allow-runtime
    wait "$requestPid"
    requestPid=
    cat request.log
    echo 'Stale request crossed the deployment gate after selecting its release.' >&2
    exit 1
fi

(
    exec 9> shared/requests.lock
    flock -x 9
    ln -s -- "releases/$b" next
    mv -Tf -- next current
    touch barrier/switched
    waitFor barrier/allow-deploy
    rm -- shared/maintenance
) &
deployPid=$!

# Simulate a new HTTP process while the old request still blocks the updater.
assertResult "$(php request.php POST '/api/auth/login')" 'HTTP 503'
[[ ! -e barrier/switched ]]
touch barrier/allow-selected
waitFor barrier/runtime
[[ ! -e barrier/switched ]]
if flock -xn shared/requests.lock true; then
    echo 'Symfony runtime ran after the request lock was released.' >&2
    exit 1
fi
touch barrier/allow-runtime
wait "$requestPid"
requestPid=
assertResult "$(cat request.log)" "$(printf 'Runtime %s\nHTTP 200' "$a")"
waitFor barrier/switched

assertResult "$(php request.php GET '/api/health?revision=test')" "$(printf 'Runtime %s\nHTTP 200' "$b")"
for path in '/api/health/' '/api/%68ealth' '/projects/1'; do
    assertResult "$(php request.php GET "$path")" 'HTTP 503'
done
assertResult "$(php request.php HEAD '/api/health')" 'HTTP 503'
assertResult "$(php request.php POST '/api/health')" 'HTTP 503'
touch barrier/allow-deploy
wait "$deployPid"
deployPid=
assertResult "$(php request.php GET '/api/projects')" "$(printf 'Runtime %s\nHTTP 200' "$b")"
assertResult "$(STASIS_TEST_LEGACY_RELEASE=$b php request.php GET '/api/projects')" "$(printf 'Runtime %s\nHTTP 200' "$b")"
assertResult "$(STASIS_TEST_LEGACY_RELEASE=$a php request.php GET '/api/projects')" 'HTTP 503'
assertResult "$(STASIS_TEST_HTTPS=1 php request.php GET '/api/health')" "$(printf 'Runtime %s\nHTTP 200' "$b")"
for path in '/' '/api/health' '/api/auth/login'; do
    assertResult "$(STASIS_TEST_HTTPS=off php request.php GET "$path")" 'HTTP 400'
done
assertResult "$(STASIS_TEST_HTTPS=off php request.php POST '/api/auth/login')" 'HTTP 400'
assertResult "$(STASIS_TEST_HOST=other.test php request.php GET '/api/health')" 'HTTP 400'
[[ ! -e shared/login-rate.json ]]
echo 'Request lock and exact health exemption preserved. PHP requires server HTTPS and the configured host.'
