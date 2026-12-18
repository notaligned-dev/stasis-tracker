#!/usr/bin/env bash
set -euo pipefail

source_dir=$(cd -- "$(dirname -- "$0")/.." && pwd -P)
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
export HOME=$tmp
site=sites/fixture
name=stasis-physical
root=$HOME/$site/$name
web=$HOME/$site/public_html
mkdir -p -- "$web" "$tmp/bin" "$tmp/package"/{public/assets,vendor}
for file in settings.example web-gateway.php; do cp "$source_dir/$file" "$tmp/package/$file"; done
cp "$source_dir/apache.htaccess" "$tmp/package/public/.htaccess"
touch -- "$tmp/package"/{hosting.php,public/index.php,vendor/autoload_runtime.php}
export PATH="$tmp/bin:$PATH"

cat > "$tmp/bin/php" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
case $2 in
    driver|check) printf '%s\n' pgsql ;;
    console) printf '%s\n' "$3" >> shared/console-calls ;;
    backup) printf '%s\n' 'private fixture backup' > "$3" ;;
    domain) printf '%s\n' fixture.test ;;
    *) exit 99 ;;
esac
SH
cat > "$tmp/bin/curl" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
while (($#)); do
    case $1 in
        --dump-header) headers=$2; shift ;;
        --output) body=$2; shift ;;
        https://fixture.test/*) revision=${1##*=} ;;
    esac
    shift
done
[[ $(<shared/current-release) == "releases/$revision" ]]
case ${FAIL_PROBE:-} in
    fail) exit 22 ;;
    moved) status=302 ;;
    kill) kill -KILL "$FIXTURE_DEPLOY_PID"; exit 91 ;;
    *) status=200 ;;
esac
printf 'X-Stasis-Revision: %s\r\n' "$revision" > "$headers"
printf '%s\n' '{"status":"ok"}' > "$body"
printf '%s' "$status"
SH
chmod +x -- "$tmp/bin/"{php,curl}

a=$(printf '%040d' 1)
b=$(printf '%040d' 2)
c=$(printf '%040d' 3)
package() {
    local revision=$1 asset=$2
    printf '%s\n' "$revision" > "$tmp/package/REVISION"
    printf '%s\n' "$revision" > "$tmp/package/public/assets/index-$asset.js"
    tar -C "$tmp/package" -czf "$HOME/stasis-web.tar.gz" .
    rm -- "$tmp/package/public/assets/index-$asset.js"
    (cd -- "$HOME" && sha256sum stasis-web.tar.gz > stasis-web.tar.gz.sha256)
}
deploy() ( export FIXTURE_DEPLOY_PID=$BASHPID; exec bash "$source_dir/deploy.sh" "--$1" "$site" "$name" "${@:2}"; )
must_fail() {
    local expected=$1 status=0
    shift
    "$@" || status=$?
    [[ $status == "$expected" ]] || { echo "Expected $expected, got $status." >&2; exit 1; }
}

package "$a" AAAAAAAA
mkdir -- "$web/.well-known"
must_fail 1 deploy prepare
[[ ! -e $root && -d $web/.well-known ]]
rmdir -- "$web/.well-known"
ln -s -- "$HOME/sites" "$HOME/alias"
must_fail 1 bash "$source_dir/deploy.sh" --prepare alias/fixture "$name"
must_fail 1 bash "$source_dir/deploy.sh" --prepare sites/../sites/fixture "$name"
deploy prepare
[[ $(stat -c '%a' "$root") == 700 ]]
cp -- "$root/shared/.env.local" "$tmp/settings"
deploy prepare
cmp -- "$root/shared/.env.local" "$tmp/settings"
printf other-site > "$web/foreign.txt"
must_fail 1 deploy local
[[ $(<"$web/foreign.txt") == other-site && ! -e $root/shared/database-driver ]]
rm -- "$web/foreign.txt"
mv -- "$web" "$HOME/$site/public_html-original"
mkdir -- "$web"
must_fail 1 deploy local
rmdir -- "$web"
mv -- "$HOME/$site/public_html-original" "$web"

bash "$source_dir/deploy.sh" --check-upload "$site" "$name" "$a" - 2 1
ln -s -- "$tmp/settings" "$root/incoming/$a-2-1.tar.gz"
must_fail 1 bash "$source_dir/deploy.sh" --check-upload "$site" "$name" "$a" - 2 1
rm -- "$root/incoming/$a-2-1.tar.gz"

FAIL_PROBE=moved must_fail 1 deploy local
[[ ! -e $root/shared/current-release && -f $root/shared/maintenance ]]
deploy local
[[ $(<"$root/shared/current-release") == "releases/$a" && ! -e $root/shared/maintenance ]]
baseline=$(sha256sum "$web/index.php" "$web/.htaccess" "$web/assets/index-AAAAAAAA.js")
console=$(sha256sum "$root/shared/console-calls")
deploy local
[[ $(sha256sum "$root/shared/console-calls") == "$console" ]]

package "$b" BBBBBBBB
FAIL_PROBE=kill must_fail 137 deploy local
[[ $(<"$root/shared/current-release") == "releases/$b" && $(<"$root/shared/confirmed-release") == "releases/$a" &&
   -e $root/shared/maintenance ]]
read -r _ backup < "$root/shared/pending-deploy"
snapshot=$(sha256sum "$root/$backup")
FAIL_PROBE=fail must_fail 1 deploy local
[[ $(<"$root/shared/current-release") == "releases/$a" && -e $root/shared/maintenance ]]
deploy local
[[ $(<"$root/shared/current-release") == "releases/$b" && ! -e $root/shared/maintenance ]]
[[ $(sha256sum "$root/$backup") == "$snapshot" ]]
[[ $(sha256sum "$web/index.php" "$web/.htaccess" "$web/assets/index-AAAAAAAA.js") == "$baseline" ]]
[[ $(<"$web/assets/index-BBBBBBBB.js") == "$b" ]]

package "$c" AAAAAAAA
must_fail 1 deploy local
[[ $(<"$root/shared/current-release") == "releases/$b" && ! -e $root/shared/maintenance ]]
FAIL_PROBE=fail must_fail 1 deploy rollback "$a"
[[ $(<"$root/shared/current-release") == "releases/$b" && -e $root/shared/maintenance ]]
deploy rollback "$a"
[[ $(<"$root/shared/current-release") == "releases/$a" && ! -e $root/shared/maintenance ]]
[[ $(<"$web/assets/index-BBBBBBBB.js") == "$b" ]]
echo 'Physical installation, path ownership, conflicts, health, retries and rollback passed.'
