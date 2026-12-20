#!/usr/bin/env bash
set -euo pipefail

deploy=$(realpath -- "${1:-$(dirname -- "$0")/../deploy.sh}")
name=stasis-regression-$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')
root=$HOME/$name
mkdir -- "$root"
trap 'rm -rf -- "$root"' EXIT
cd -- "$root"
mkdir -p {shared/sessions,releases,incoming,backups,fixture,bin}
printf '%s\n' "$name" > shared/installation
printf '%s\n' 'synthetic settings, preserve on retry' > shared/.env.local
settings=$(sha256sum shared/.env.local)
mkdir -p fixture/{public,vendor}
touch fixture/{hosting.php,public/index.php,vendor/autoload_runtime.php}
printf '%s\n' 'RewriteRule ^ index.php [END]' > fixture/public/.htaccess

# The production scripts operate on real directories, tar archives, backup
# files, symlinks, flock and processes; hosting commands are simulated.
cat > bin/php <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
case $2 in
    driver|check) printf '%s\n' "${TEST_DRIVER:-pgsql}" ;;
    check-empty) [[ ${TEST_DB_OCCUPIED:-no} == no ]] ;;
    console)
        printf '%s\n' "$3" >> shared/console-calls
        if [[ $3 == doctrine:migrations:migrate && ${TEST_MIGRATION_FAILURE:-no} == yes ]]; then exit 1; fi
        ;;
    domain) printf '%s\n' tracker.test ;;
    backup)
        printf 'backup %s\n' "$3" > "$3"
        printf '%s\n' "$3" >> shared/backup-calls
        ;;
    *) exit 99 ;;
esac
EOF
cat > bin/curl <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
while (($#)); do
    case $1 in
        --dump-header) headers=$2; shift ;;
        --output) body=$2; shift ;;
        https://tracker.test/*) revision=${1##*=} ;;
    esac
    shift
done
[[ $(readlink current) == "releases/$revision" && -e shared/maintenance ]]
case $TEST_PROBE in
    kill) kill -KILL "$FIXTURE_DEPLOY_PID"; exit 91 ;;
    fail) exit 22 ;;
    ok)
        printf 'X-Stasis-Revision: %s\r\n' "$revision" > "$headers"
        printf '%s\n' '{"status":"ok"}' > "$body"
        printf %s 200
        ;;
    *) exit 99 ;;
esac
EOF
cat > bin/rm <<'EOF'
#!/usr/bin/env bash
for argument; do
    if [[ $argument == shared/maintenance && ${TEST_KILL_AT_CLEANUP:-} == yes ]]; then
        kill -KILL "$PPID"
        exit 91
    fi
done
exec /bin/rm "$@"
EOF
cat > bin/mv <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
/bin/mv "$@"
if [[ ${!#} == current && ${TEST_KILL_AT_BOOT_SWITCH:-} == yes ]]; then
    kill -KILL "$PPID"
    exit 91
fi
EOF
chmod +x bin/{php,curl,rm,mv}
cat > bin/mysql <<'EOF'
#!/usr/bin/env bash
[[ $* == '--no-defaults --no-login-paths --version' ]]
EOF
cp -- bin/mysql bin/mysqldump
chmod +x -- bin/{mysql,mysqldump}
export PATH="$root/bin:$PATH"

a=$(printf '%040d' 1)
b=$(printf '%040d' 2)
c=$(printf '%040d' 3)
for sha in "$a" "$b" "$c"; do
    printf '%s\n' "$sha" > fixture/REVISION
    tar -C fixture -czf "$sha.tar.gz" .
done

run() {
    local sha=$1 sequence=$2 attempt=$3 probe=$4 cleanup=${5:-no}
    local archive=incoming/$sha-$sequence-$attempt.tar.gz
    cp -- "$sha.tar.gz" "$archive"
    (
        export FIXTURE_DEPLOY_PID=$BASHPID TEST_PROBE=$probe TEST_KILL_AT_CLEANUP=$cleanup
        exec bash "$deploy" "$name" "$sha" "$(sha256sum "$archive" | cut -d ' ' -f 1)" "$sequence" "$attempt"
    )
}

expectFailure() {
    local expected=$1
    shift
    local actual=0
    run "$@" || actual=$?
    if [[ $actual != "$expected" ]]; then
        echo "Expected exit $expected, got $actual." >&2
        tail -n 12 shared/deploy.* >&2 || true
        exit 1
    fi
}

find backups -name '*.dump' | wc -l | grep -Fxq 0
# No HTTPS domain is wired yet. An interruption after committing a first
# installation can finish without probing HTTP or taking an update backup.
TEST_KILL_AT_BOOT_SWITCH=yes expectFailure 137 "$a" 0 1 fail
[[ $(readlink current) == "releases/$a" && ! -e shared/confirmed-release && -e shared/maintenance ]]
expectFailure 137 "$a" 0 2 fail yes
run "$a" 0 3 fail
[[ $(readlink current) == "releases/$a" && $(<shared/confirmed-release) == "releases/$a" && ! -e shared/maintenance ]]
[[ $(<shared/database-driver) == pgsql ]]
TEST_DRIVER=mysql expectFailure 1 "$b" 1 1 fail
[[ ! -e shared/maintenance && $(readlink current) == "releases/$a" && ! -e shared/pending-deploy ]]

expectFailure 137 "$b" 1 1 kill
[[ $(readlink current) == "releases/$b" && -e shared/maintenance ]]
snapshot=$(sha256sum "backups/before-$b-1.dump")
expectFailure 1 "$b" 1 2 fail
if [[ $(readlink current) != "releases/$a" ]]; then
    echo 'Retry left unverified B selected instead of confirmed A.' >&2
    exit 1
fi
[[ -e shared/maintenance ]]
expectFailure 1 "$b" 2 1 fail
[[ $(readlink current) == "releases/$a" && -e shared/maintenance ]]
[[ $(sha256sum "backups/before-$b-1.dump") == "$snapshot" ]]
[[ $(wc -l < shared/backup-calls) == 1 && $(sha256sum shared/.env.local) == "$settings" ]]
[[ ! -e backups/before-$b-2.dump ]]

# A successful probe commits B before maintenance is lifted. Abrupt termination
# during final cleanup must not roll B back or start another backup/migration.
expectFailure 137 "$b" 2 2 ok yes
[[ $(readlink current) == "releases/$b" && $(<shared/confirmed-release) == "releases/$b" ]]
console=$(sha256sum shared/console-calls)
run "$b" 3 1 fail
[[ $(readlink current) == "releases/$b" && ! -e shared/maintenance && ! -e shared/pending-deploy ]]
[[ $(sha256sum shared/console-calls) == "$console" && $(wc -l < shared/backup-calls) == 1 ]]
run "$c" 4 1 ok
[[ $(readlink current) == "releases/$c" && $(<shared/confirmed-release) == "releases/$c" ]]
[[ -s backups/before-$c-4.dump && $(wc -l < shared/backup-calls) == 2 ]]
echo 'SIGKILL, same/new run retries, original backup, confirmed cleanup and fresh next backup passed.'

# Reuse the same archive, mock clients and assertions in a fresh MySQL installation.
export HOME="$root"
name=stasis-regression-mysql
mkdir -- "$HOME/$name"
cd -- "$HOME/$name"
mkdir -p {shared/sessions,releases,incoming,backups}
printf '%s\n' "$name" > shared/installation
cp -- "$root/$a.tar.gz" "$root/$b.tar.gz" .
export TEST_DRIVER=mysql
TEST_DB_OCCUPIED=yes expectFailure 1 "$a" 0 1 fail
[[ ! -e current && ! -e shared/database-driver && ! -e shared/maintenance ]]
run "$a" 0 2 fail
[[ $(<shared/database-driver) == mysql ]]
TEST_MIGRATION_FAILURE=yes expectFailure 1 "$b" 1 1 ok
[[ $(<shared/mysql-migration) == "$b" && -e shared/maintenance && $(readlink current) == "releases/$a" ]]
snapshot=$(sha256sum "backups/before-$b-1.dump")
console=$(sha256sum shared/console-calls)
expectFailure 1 "$b" 1 2 ok
[[ $(sha256sum shared/console-calls) == "$console" ]]
# Simulate operator reconciliation before trying the same release again.
rm -- shared/mysql-migration
run "$b" 2 1 ok
[[ $(sha256sum "backups/before-$b-1.dump") == "$snapshot" && ! -e shared/maintenance && ! -e shared/mysql-migration ]]
echo 'MySQL empty database check, interrupted migration hold and recovery with original backup passed.'
