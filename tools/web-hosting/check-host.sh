#!/usr/bin/env bash
# Standalone preflight. Keep this file UTF-8 with LF line endings.
set +x
set -uo pipefail
umask 077
export LC_ALL=C

ok() { printf '[OK] %s\n' "$*"; }
problem() { printf '[ПРОБЛЕМА] %s\n' "$*"; failed=1; }
skip() { printf '[НЕ ПРОВЕРЕНО] %s\n' "$*"; }
usage() {
    cat <<'HELP'
Проверка хостинга Stasis Tracker для MySQL 8.4 или PostgreSQL 17.

  bash check-host.sh
  bash check-host.sh --php /opt/alt/php85/usr/bin/php
  bash check-host.sh --db pgsql
  bash check-host.sh --web https://example.org "$HOME/site/public_html"

Укажите путь к PHP 8.5 CLI из панели хостинга. По умолчанию используется
php из PATH. По умолчанию проверяется MySQL. Для PostgreSQL добавьте
--db pgsql к любой команде. Для --web укажите DocumentRoot вторым аргументом и запустите
скрипт из любой папки. Нужен отдельный сайт с пустым физическим public_html.
Проба создаёт две временные папки внутри этого сайта. Изоляцию сайтов оставьте включённой.
Код выхода 0 — проверенные условия выполнены, 1 — есть
проблема, 2 — неверный вызов. Строки «НЕ ПРОВЕРЕНО» требуют отдельной проверки.
HELP
}

failed=0
php=php
db_driver=mysql
web_url=
document_root=
while (( $# )); do
    case $1 in
        --db)
            if (( $# < 2 )) || [[ $2 != mysql && $2 != pgsql ]]; then
                printf 'Укажите --db mysql или --db pgsql.\n' >&2
                exit 2
            fi
            db_driver=$2
            shift 2
            ;;
        --php)
            if (( $# < 2 )) || [[ ! $2 =~ ^/[a-zA-Z0-9/_.-]+$ ]]; then
                printf 'Укажите абсолютный путь к PHP CLI после --php.\n' >&2
                exit 2
            fi
            php=$2
            shift 2
            ;;
        --web)
            if (( $# < 3 )) || [[ -n $web_url || -z $2 || $3 != /* ]]; then
                usage >&2
                exit 2
            fi
            web_url=$2
            document_root=$3
            shift 3
            ;;
        --help|-h) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done
if [[ -n $web_url && $php != php ]]; then
    printf 'Путь --php применяется только к проверке PHP CLI.\n' >&2
    exit 2
fi

scratch=
scratch_id=
web_dir=
web_dir_id=
creating=0
interrupted=0

same_directory() {
    [[ -n $2 && -d $1 && ! -L $1 && -O $1 && $(stat -c '%d:%i' -- "$1" 2>/dev/null) == "$2" ]]
}

cleanup() {
    local status=$? clean=1
    trap '' HUP INT TERM
    if [[ -n $web_dir ]]; then
        if ! same_directory "$web_dir" "$web_dir_id" ||
            ! rm -rf --one-file-system -- "$web_dir" 2>/dev/null ||
            [[ -e $web_dir || -L $web_dir ]]; then
            problem 'Не удалось подтвердить уборку временного публичного каталога stasis-probe-*.'
            clean=0
        fi
    fi
    if [[ -n $scratch ]]; then
        if ! same_directory "$scratch" "$scratch_id" ||
            ! rm -rf --one-file-system -- "$scratch" 2>/dev/null ||
            [[ -e $scratch || -L $scratch ]]; then
            problem 'Не удалось подтвердить уборку временного приватного каталога .stasis-check.*.'
            clean=0
        fi
        if (( clean )); then ok 'Временные файлы удалены.'; fi
    fi
    if (( ! clean )); then status=1; fi
    exit "$status"
}
trap cleanup EXIT
trap 'interrupted=1; (( creating )) || exit 1' HUP INT TERM

physical_home() {
    [[ ${HOME:-} == /* && -d $HOME && -O $HOME ]] || return 1
    (cd -P -- "$HOME" 2>/dev/null && [[ $PWD != / ]] && pwd -P)
}

make_scratch() {
    local home status=1
    home=$(physical_home) || return 1
    command -v stat >/dev/null || return 1
    creating=1
    if scratch=$(trap '' HUP INT TERM; mktemp -d -- "${1:-$home}/.stasis-check.XXXXXXXXXXXXXXXX" 2>/dev/null) &&
        scratch_id=$(stat -c '%d:%i' -- "$scratch" 2>/dev/null); then
        status=0
    fi
    creating=0
    (( ! interrupted )) || exit 1
    return "$status"
}

check_cli_php() {
    local output line version
    if ! output=$("$php" -d display_errors=0 -d log_errors=0 -f /dev/stdin -- "$db_driver" 2>/dev/null <<'PHP'
<?php
echo 'CLI ', PHP_SAPI, ' ', PHP_VERSION_ID, "\n";
foreach (['ctype', 'iconv', 'mbstring', 'pdo', 'pdo_'.$argv[1], 'xml'] as $name) {
    if (!extension_loaded($name)) {
        echo 'MISSING ', $name, "\n";
    }
}
if (function_exists('proc_open') && function_exists('proc_close')) {
    $spec = array_fill(0, 3, ['file', '/dev/null', 'r+']);
    $child = @proc_open([PHP_BINARY, '-n', '-r', 'exit(0);'], $spec, $pipes);
    if (is_resource($child) && proc_close($child) === 0) {
        echo "PROCESS OK\n";
    }
}
PHP
    ); then
        problem 'Не удалось запустить PHP CLI. Укажите доступный PHP 8.5 через --php /абсолютный/путь.'
        skip 'Расширения PHP CLI и proc_open.'
        return
    fi

    if [[ $output =~ ^CLI\ cli\ ([0-9]{5,6})($|$'\n') ]]; then
        version=${BASH_REMATCH[1]}
        if (( 10#$version >= 80500 && 10#$version < 80600 )); then
            ok "PHP 8.5 CLI (PHP_VERSION_ID=$version)."
        else
            problem "Требуется PHP 8.5 CLI (найден PHP_VERSION_ID=$version). Задайте --php."
        fi
    else
        problem 'Не получен ожидаемый ответ PHP CLI. Проверьте путь --php.'
        skip 'Расширения PHP CLI и proc_open.'
        return
    fi
    local missing=0 process=0
    while IFS= read -r line; do
        case $line in
            'MISSING ctype'|'MISSING iconv'|'MISSING mbstring'|'MISSING pdo'|'MISSING pdo_mysql'|'MISSING pdo_pgsql'|'MISSING xml')
                problem "В PHP CLI отсутствует расширение ${line#MISSING }."
                missing=1
                ;;
            'PROCESS OK') process=1 ;;
        esac
    done <<< "$output"
    if (( ! missing )); then ok "PHP CLI: ctype, iconv, mbstring, pdo, pdo_$db_driver, xml."; fi
    if (( process )); then
        ok 'PHP CLI: proc_open запустил дочерний PHP.'
    else
        problem 'PHP CLI: proc_open/proc_close не смогли запустить дочерний PHP.'
    fi
}

check_client() {
    local cmd=$1 output version
    if ! output=$("$cmd" --no-defaults --version 2>/dev/null); then
        problem "Клиент $cmd отсутствует или не запускается."
        return
    fi
    if [[ $output == *MariaDB* && $output =~ ([0-9]+\.[0-9]+\.[0-9]+) ]]; then
        version=${BASH_REMATCH[1]}
        skip "Клиент $cmd (MariaDB $version). Совместимость с MySQL 8.4 требует проверки."
    elif [[ $output =~ Distrib[[:space:]]+([0-9]+\.[0-9]+\.[0-9]+) ||
            $output =~ [Vv]er[[:space:]]+([0-9]+\.[0-9]+\.[0-9]+) ]]; then
        version=${BASH_REMATCH[1]}
        if [[ $version == 8.4.* ]]; then
            ok "Клиент $cmd $version; версию сервера он не показывает."
        else
            skip "Клиент $cmd $version. Совместимость с MySQL 8.4 требует проверки."
        fi
    else
        skip "Версию клиента $cmd определить не удалось."
    fi
}

check_archive() (
    cd -- "$scratch" &&
    mkdir -- packed unpacked &&
    printf '%s\n' 'stasis-host-check' > packed/probe &&
    tar -C packed -czf probe.tar.gz . &&
    sha256sum probe.tar.gz > digest &&
    sha256sum --strict -c --status digest &&
    tar --quoting-style=escape -tzf probe.tar.gz | grep -Fx './probe' &&
    tar --quoting-style=escape -tvzf probe.tar.gz | awk '$1 !~ /^[-d]/ { exit 1 }' &&
    tar --no-same-owner --no-same-permissions -xzf probe.tar.gz -C unpacked &&
    [[ $(<unpacked/probe) == stasis-host-check ]]
)

check_pointer() (
    cd -- "$scratch" || return 1
    printf 'A\n' > current-release &&
        printf 'B\n' > candidate &&
        mv -nT -- candidate current-release &&
        [[ $(<current-release) == A && -f candidate ]] &&
        mv -Tf -- candidate current-release &&
        [[ $(<current-release) == B && ! -e candidate ]]
)

check_lock() (
    cd -- "$scratch" || return 1
    exec 9> probe.lock
    flock -n -x 9 || return 1
    local result=0
    flock -n -x -E 75 probe.lock true 9>&- || result=$?
    [[ $result == 75 ]] || return 1
    flock -u 9 &&
        flock -w 2 -x probe.lock true 9>&-
)

check_shell() {
    local command missing=0 tar_version
    local -a required=(awk cat chmod cmp cp curl find flock grep gzip install mkdir mktemp mv rm sed sha256sum sleep stat tar touch)
    for command in "${required[@]}"; do
        if ! type -P "$command" >/dev/null; then
            problem "В PATH отсутствует утилита $command."
            missing=1
        fi
    done
    if (( ! missing )); then
        ok 'Утилиты развёртывания найдены в PATH.'
    fi
    tar_version=$(tar --version 2>/dev/null) || tar_version=
    if [[ $tar_version == 'tar (GNU tar) '* ]]; then
        ok 'GNU tar.'
    else
        problem 'Для распаковки архива требуется GNU tar.'
    fi
    if ! make_scratch; then
        problem 'Не удалось подготовить уникальный временный каталог в HOME.'
        skip 'Распаковка, контрольная сумма, указатель версии и файловые блокировки.'
        return
    fi
    if check_archive >/dev/null 2>&1; then
        ok 'Пробный архив создан и распакован, sha256sum --strict -c прошёл.'
    else
        problem 'Сбой пробной проверки tar, gzip или sha256sum.'
    fi
    if check_pointer >/dev/null 2>&1; then
        ok 'Обычный файл версии атомарно заменяется, mv -nT сохраняет занятое место.'
    else
        problem 'Не подтверждены операции mv -Tf и mv -nT для обычного файла.'
    fi
    if check_lock >/dev/null 2>&1; then
        ok 'flock: конкурент не получил блокировку, после освобождения она доступна.'
    else
        problem 'flock: не подтверждена файловая блокировка в HOME.'
    fi
}

check_web_location() {
    local home port
    local url_pattern='^https://[a-zA-Z0-9][a-zA-Z0-9.-]*(:([0-9]{1,5}))?/?$'
    if [[ ! $web_url =~ $url_pattern ]]; then
        printf 'Укажите HTTPS-адрес корня отдельного пустого сайта.\n' >&2
        return 2
    fi
    port=${BASH_REMATCH[2]}
    if [[ -n $port ]] && (( 10#$port < 1 || 10#$port > 65535 )); then return 2; fi
    home=$(physical_home) || return 2
    local site=${document_root%/public_html}
    [[ $document_root == "$site/public_html" && $site == "$home/"* &&
       $document_root != "$home/public_html" &&
       -O $site && -O $document_root && -w $document_root &&
       $(cd -P -- "$document_root" 2>/dev/null && pwd -P) == "$document_root" ]] || {
        printf 'Укажите физический public_html внутри отдельной папки сайта в HOME.\n' >&2
        return 2
    }
    local contents
    contents=$(find "$document_root" -mindepth 1 -maxdepth 1 -printf x -quit 2>/dev/null) || return 2
    if [[ -n $contents ]]; then
        printf 'Для HTTPS-пробы нужен пустой public_html на отдельном сайте.\n' >&2
        return 2
    fi
    if [[ $(stat -c '%d' -- "$site") != "$(stat -c '%d' -- "$document_root")" ]]; then
        problem 'Веб-корень и приватная часть сайта находятся на разных файловых системах.'
        return 1
    fi
    make_scratch "$site" || return 1
    creating=1
    local status=1
    if web_dir=$(trap '' HUP INT TERM; mktemp -d -- "$document_root/stasis-probe-XXXXXXXXXXXXXXXX" 2>/dev/null) &&
        web_dir_id=$(stat -c '%d:%i' -- "$web_dir" 2>/dev/null); then
        status=0
    fi
    creating=0
    (( ! interrupted )) || exit 1
    return "$status"
}

write_web_fixture() {
    local private=${scratch##*/} version
    mkdir -- "$web_dir/assets" "$scratch/A" "$scratch/B" "$scratch/sessions" || return 1
    chmod 0755 -- "$web_dir" "$web_dir/assets" || return 1
    printf '%s\n' "$private" > "$web_dir/assets/probe.txt" || return 1
    touch -- "$scratch/requests.lock" || return 1
    cat > "$web_dir/.htaccess" <<'APACHE' || return 1
CGIPassAuth On
RewriteEngine On

RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^assets/ - [END]

RewriteRule ^ index.php [END]
APACHE

    { printf '%s\n' '<?php' "const STASIS_PROBE_PRIVATE = '$private';"
      cat <<'PHP'
ini_set('display_errors', '0');
ini_set('log_errors', '0');
clearstatcache(true);
$private = dirname(__DIR__, 2).'/'.STASIS_PROBE_PRIVATE;
$lock = @fopen($private.'/requests.lock', 'r');
$version = @file_get_contents($private.'/current-release', false, null, 0, 3);
if (!$lock || !flock($lock, LOCK_SH | LOCK_NB) || !in_array($version, ["A\n", "B\n"], true)) {
    http_response_code(503);
    exit;
}
$entry = $private.'/'.rtrim($version, "\n").'/probe.php';
if (realpath($entry) !== $entry) {
    http_response_code(503);
    exit;
}
require $entry;
PHP
    } > "$web_dir/index.php" || return 1

    for version in A B; do
        { printf '%s\n' '<?php' "const STASIS_PROBE_VERSION = '$version';" "const STASIS_PROBE_DRIVER = '$db_driver';"
          cat <<'PHP'
$stop = static function (int $code, string $stage): never {
    http_response_code($code);
    header('X-Stasis-Probe-Stage: '.$stage);
    exit;
};
header('Cache-Control: no-store');
if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
    $stop(400, 'https');
}
if (PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600) {
    $stop(500, 'php-version');
}
foreach (['ctype', 'iconv', 'mbstring', 'pdo', 'xml', 'pdo_'.STASIS_PROBE_DRIVER] as $extension) {
    if (!extension_loaded($extension)) {
        $stop(500, 'extensions');
    }
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'StasisProbe '.STASIS_PROBE_PRIVATE) {
    $stop(403, 'authorization');
}
umask(0077);
$directory = dirname(__DIR__).'/sessions';
if (!function_exists('session_start') || session_module_name() !== 'files') {
    $stop(500, 'session');
}
session_save_path($directory);
session_name('StasisPreflight');
session_set_cookie_params(['path' => dirname($_SERVER['SCRIPT_NAME']), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
if (!@session_start()) {
    $stop(500, 'session');
}
if (STASIS_PROBE_VERSION === 'A') {
    $_SESSION['marker'] = STASIS_PROBE_PRIVATE;
} elseif (($_SESSION['marker'] ?? '') !== STASIS_PROBE_PRIVATE) {
    $stop(500, 'session');
}
if (!session_write_close()) {
    $stop(500, 'session');
}
echo STASIS_PROBE_PRIVATE, ' ', STASIS_PROBE_VERSION, "\n";
PHP
        } > "$scratch/$version/probe.php" || return 1
    done
    chmod 0644 -- "$web_dir"/{.htaccess,index.php,assets/probe.txt} || return 1
    printf 'A\n' > "$scratch/current-release"
}

fetch_probe() {
    local path=$1 label=$2 expected=$3 result code stage
    local url=${web_url%/}/${web_dir##*/}/$path
    result=$(curl -q --silent --max-time 15 --max-filesize 4096 --proto '=https' \
        --cookie "$scratch/cookies" --cookie-jar "$scratch/cookies" \
        --header "Authorization: StasisProbe ${scratch##*/}" \
        --dump-header "$scratch/headers" --output "$scratch/body" \
        --write-out '%{http_code}' "$url" 2>/dev/null)
    code=$?
    if (( code )); then
        problem "$label: HTTPS-запрос не завершён (curl $code, HTTP ${result:-000})."
        return 1
    fi
    if [[ $result != 200 ]]; then
        stage=$(awk 'tolower($1)=="x-stasis-probe-stage:" {sub(/\r$/, "", $2); print $2}' "$scratch/headers")
        case $stage in
            https) stage=' PHP не получил серверный признак HTTPS.' ;;
            php-version) stage=' Требуется веб-PHP 8.5.' ;;
            extensions) stage=' В веб-PHP отсутствует обязательное расширение.' ;;
            authorization) stage=' PHP не получил тестовый Authorization.' ;;
            session) stage=' Не подтверждена файловая сессия в приватном каталоге.' ;;
            *) stage= ;;
        esac
        problem "$label получил HTTP $result.$stage"
        return 1
    fi
    if ! cmp -s -- "$scratch/body" <(printf '%s\n' "$expected"); then
        problem "$label: HTTP 200 без ожидаемой метки."
        return 1
    fi
    ok "$label: HTTP 200, метка совпала."
}

run_web() {
    local status private
    if ! command -v curl >/dev/null || ! command -v cmp >/dev/null; then
        problem 'Для HTTPS-пробы нужны curl и cmp.'
        return
    fi
    check_web_location
    status=$?
    if (( status == 2 )); then exit 2; fi
    if (( status != 0 )) || ! write_web_fixture; then
        problem 'Не удалось подготовить временную физическую HTTPS-фикстуру.'
        return
    fi
    private=${scratch##*/}
    fetch_probe assets/probe.txt 'Статический файл assets/probe.txt' "$private"
    if fetch_probe route-without-file 'PHP-маршрут route-without-file, выпуск A' "$private A"; then
        if printf 'B\n' > "$scratch/next-release" && mv -Tf -- "$scratch/next-release" "$scratch/current-release"; then
            if fetch_probe route-without-file 'PHP-маршрут route-without-file, выпуск B' "$private B"; then
                ok 'Приватный require, веб-PHP 8.5, PDO выбранной СУБД, Authorization, flock, сессия и переключение обычным файлом.'
            fi
        else
            problem 'Не удалось атомарно заменить файл активной версии.'
        fi
    else
        skip 'Смена версии требует успешного первого PHP-запроса.'
    fi
    skip 'Доступ из GitHub Actions, версия и права сервера БД.'
}

if [[ -n $web_url ]]; then
    run_web
    exit "$failed"
fi

check_cli_php
check_shell
if [[ $db_driver == mysql ]]; then
    check_client mysql
    check_client mysqldump
else
    for client in pg_dump pg_restore; do
        if ! version=$("$client" --version 2>/dev/null); then
            problem "Клиент $client отсутствует или не запускается."
        elif [[ $version =~ PostgreSQL\)\ (17\.[0-9]+)($|[[:space:]]) ]]; then
            ok "Клиент $client ${BASH_REMATCH[1]}; версию сервера он не показывает."
        else
            skip "Совместимость клиента $client с PostgreSQL 17 требует проверки."
        fi
    done
fi
skip 'Версия сервера и права БД. Выполните отдельный SELECT по инструкции.'
skip 'Веб-PHP, HTTPS и Apache. Проверяются отдельно после выпуска сертификата.'
skip 'Доступ из GitHub Actions.'
exit "$failed"
