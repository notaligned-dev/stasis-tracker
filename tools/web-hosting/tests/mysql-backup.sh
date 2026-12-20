#!/usr/bin/env bash
set -euo pipefail
umask 077

# Run in the PHP 8.5 MySQL backend test image, with both fixture databases empty.
hosting=$(cd -- "$(dirname -- "$0")/.." && pwd -P)
clients=$(realpath -- "${1:?Provide the directory with the Oracle MySQL clients}")
dbHost=${TEST_MYSQL_HOST:?Provide the isolated MySQL test server}
sourceDb=stasis_hosting_source
targetDb=stasis_hosting_restore
php=$(command -v php)
export HOME
HOME=$(mktemp -d)
trap 'rm -rf -- "$HOME"' EXIT

name=stasis-hosting-mysql
root=$HOME/$name
mkdir -p -- "$root"/{shared/sessions,releases,incoming,backups} "$HOME/bin" "$HOME/package/public"
cd -- "$root"
trap 'tail -v -n 25 -- shared/deploy.* >&2 || true' ERR
printf '%s\n' "$name" > shared/installation
cat > shared/.env.local <<EOF
APP_SECRET=synthetic-hosting-test-secret-0000
STASIS_HOST=tracker.test
STASIS_DB_DRIVER=mysql
MYSQL_HOST=$dbHost
MYSQL_DB=$sourceDb
MYSQL_USER=stasis_hosting
MYSQL_PASSWORD=hosting-fixture
EOF
sed "s/^MYSQL_DB=.*/MYSQL_DB=$targetDb/" shared/.env.local > "$HOME/restore.env"

# Only the external HTTPS probe is replaced. PHP, the deployer, clients and database are real.
cat > "$HOME/bin/curl" <<'EOF'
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
[[ -f shared/maintenance && $(readlink current) == "releases/$revision" ]]
printf 'X-Stasis-Revision: %s\r\n' "$revision" > "$headers"
printf '%s\n' '{"status":"ok"}' > "$body"
printf %s 200
EOF
chmod +x -- "$HOME/bin/curl"
export PATH="$HOME/bin:$PATH"
for client in mysql mysqldump; do
    if command -v "$client" >/dev/null; then
        echo "Use a PHP test image without $client on the default PATH." >&2
        exit 1
    fi
    "$clients/$client" --no-defaults --no-login-paths --version
    ln -s -- "$clients/$client" "$HOME/bin/$client"
done

sql() {
    MYSQL_PWD=hosting-fixture "$clients/mysql" --no-defaults --no-login-paths --protocol=TCP \
        --host="$dbHost" --user=stasis_hosting --default-character-set=utf8mb4 --batch --skip-column-names "$@"
}

package=$HOME/package
app=/var/www/html
cp -R -- "$app"/{bin,config,migrations,src,vendor,composer.json} "$package/"
printf '%s\n' 'APP_ENV=prod' 'APP_DEBUG=0' > "$package/.env"
cp -- "$hosting/hosting.php" "$package/"
cp -- "$hosting/public.php" "$package/public/index.php"
cp -- "$hosting/apache.htaccess" "$package/public/.htaccess"

makeArchive() {
    printf '%s\n' "$1" > "$package/REVISION"
    tar -C "$package" -czf "$HOME/$1.tar.gz" .
}

deploy() {
    local revision=$1 sequence=$2 attempt=$3 digest archive
    archive=incoming/$revision-$sequence-$attempt.tar.gz
    cp -- "$HOME/$revision.tar.gz" "$archive"
    read -r digest _ < <(sha256sum -- "$archive")
    bash "$hosting/deploy.sh" "$name" "$revision" "$digest" "$sequence" "$attempt"
}

a=$(printf '%040d' 1)
b=$(printf '%040d' 2)
makeArchive "$a"
deploy "$a" 0 1

sql "$sourceDb" <<'SQL'
INSERT INTO app_user (id, login, password) VALUES (10, 'fixture', 'synthetic');
INSERT INTO project (id, owner_id, name, description, code) VALUES (20, 10, 'Тест проекта', '', 'FIX');
INSERT INTO board_section (id, project_id, name, position) VALUES (30, 20, 'В работе', 0);
INSERT INTO task (id, name, description, deadline, completed) VALUES
    (40, 'Задача 🧵', CONCAT('Первая строка', CHAR(10), 'Вторая строка'), '2030-01-02', 1),
    (41, 'Зависимость', '', NULL, 0);
INSERT INTO task_placement (project_id, task_id, section_id, position) VALUES (20, 40, 30, 0), (20, 41, 30, 1);
INSERT INTO project_task_field (id, project_id, name, type, options)
    VALUES (50, 20, 'Статус', 'choice', JSON_ARRAY('Выбрано', 'Другое'));
INSERT INTO task_field_value (task_id, field_id, value) VALUES (40, 50, 'Выбрано');
INSERT INTO task_relation (id, first_task_id, second_task_id, kind) VALUES (60, 40, 41, 'waits_for');
INSERT INTO task_history (id, task_id, author_id, created_at, operation, related_task_id, new_values)
    VALUES (70, 40, 10, '2030-01-02 12:34:56.123456', 'relation_added', 41, JSON_OBJECT('kind', 'waits_for'));
INSERT INTO task_comment (id, task_id, author_id, created_at, text, source)
    VALUES (80, 40, 10, '2030-01-02 12:35:00.654321', 'Комментарий 🧵', 'ai');
SQL

snapshot() {
    sql "$1" <<'SQL'
SELECT * FROM app_user ORDER BY id;
SELECT * FROM project ORDER BY id;
SELECT * FROM board_section ORDER BY id;
SELECT id, name, description, deadline, archived_at, completed FROM task ORDER BY id;
SELECT * FROM task_placement ORDER BY project_id, task_id;
SELECT * FROM project_task_field ORDER BY id;
SELECT * FROM task_field_value ORDER BY task_id, field_id;
SELECT * FROM task_relation ORDER BY id;
SELECT * FROM task_history ORDER BY id;
SELECT * FROM task_comment ORDER BY id;
SQL
}
snapshot "$sourceDb" > "$HOME/before"

assertData() {
    snapshot "$1" > "$HOME/actual"
    cmp -- "$HOME/before" "$HOME/actual"
}

markerColumns() {
    sql "$1" -e "SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'task' AND column_name = 'hosting_test_marker'"
}

cat > "$package/migrations/mysql/Version20990101000000.php" <<'PHP'
<?php

namespace DoctrineMigrationsMysql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20990101000000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task ADD COLUMN hosting_test_marker INT NOT NULL DEFAULT 23');
    }
}
PHP
makeArchive "$b"

assertUntouched() {
    [[ $(readlink current) == "releases/$a" && $(<shared/confirmed-release) == "releases/$a" &&
        ! -e shared/maintenance && ! -e shared/pending-deploy && ! -e shared/mysql-migration &&
        $(<shared/deploy-order) == "0 $a" && $(markerColumns "$sourceDb") == 0 &&
        -z $(find backups -type f -print -quit) ]]
    assertData "$sourceDb"
}

exec 7>> shared/deploy.lock
flock -n -x 7
if deploy "$b" 1 1 7>&- > "$HOME/locked" 2>&1; then
    echo 'A concurrent deployment bypassed deploy.lock.' >&2
    exit 1
fi
grep -Fq 'Installation is already updating.' "$HOME/locked"
exec 7>&-
assertUntouched

attempt=1
for client in mysqldump mysql; do
    ((attempt += 1))
    rm -- "$HOME/bin/$client"
    if deploy "$b" 1 "$attempt" > "$HOME/missing-client" 2>&1; then
        echo "Deployment unexpectedly succeeded without $client." >&2
        exit 1
    fi
    if [[ -e shared/maintenance ]]; then
        echo "Maintenance was enabled despite missing $client." >&2
        exit 1
    fi
    grep -F "Required MySQL client $client is unavailable." "$HOME/missing-client"
    assertUntouched
    ln -s -- "$clients/$client" "$HOME/bin/$client"
done
echo 'MySQL deployment lock and both missing-client checks passed.'

deploy "$b" 1 4
backup=$root/backups/before-$b-1.dump
[[ -s $backup && $(stat -c '%a' -- "$backup") == 600 &&
    $(readlink current) == "releases/$b" && $(<shared/confirmed-release) == "releases/$b" &&
    ! -e shared/maintenance && ! -e shared/pending-deploy && ! -e shared/mysql-migration ]]
assertData "$sourceDb"
[[ $(sql "$sourceDb" -e 'SELECT GROUP_CONCAT(hosting_test_marker ORDER BY id) FROM task') == '23,23' ]]

damaged=$root/backups/truncated.dump
head -c -64 -- "$backup" > "$damaged"
if "$php" current/hosting.php restore "$damaged" "$HOME/restore.env"; then
    echo 'Restore unexpectedly accepted a truncated dump.' >&2
    exit 1
fi
[[ $(sql "$targetDb" -e 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()') == 0 ]]
"$php" current/hosting.php restore "$backup" "$HOME/restore.env"
assertData "$targetDb"
[[ $(markerColumns "$targetDb") == 0 ]]

# Upgrade the restored schema using the candidate's normal console path.
cp -- "$HOME/restore.env" shared/.env.local
"$php" current/hosting.php console doctrine:migrations:migrate --no-interaction
[[ $(sql "$targetDb" -e 'SELECT GROUP_CONCAT(hosting_test_marker ORDER BY id) FROM task') == '23,23' ]]
assertData "$targetDb"
echo 'MySQL pre-migration snapshot, truncated dump rejection, restore and upgrade passed.'
