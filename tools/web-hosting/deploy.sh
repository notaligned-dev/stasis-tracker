#!/usr/bin/env bash
set -euo pipefail
umask 077

# This script can be supplied over SSH stdin. All arguments are validated before use.
die() { echo "$*" >&2; exit 1; }

mode=deploy
site=
case ${1:-} in
    --prepare|--local|--rollback|--check-upload)
        mode=${1#--}
        site=${2:-}
        shift 2 || die 'Missing site path.'
        [[ -n $site || $mode == check-upload ]] || die 'Missing site path.'
        ;;
esac
installation=${1:-}
revision=${2:-}
digest=${3:-}
sequence=${4:-}
attempt=${5:-}
if [[ $mode == deploy ]]; then site=${6:-}; fi
[[ $# -le 6 && $installation =~ ^stasis-[a-z0-9][a-z0-9-]{0,40}$ ]] || die 'Invalid installation name.'

home=$(cd -P -- "$HOME" && pwd -P)
root=$home/$installation
web=
if [[ -n $site ]]; then
    [[ ${#site} -le 240 && $site =~ ^[a-zA-Z0-9][a-zA-Z0-9._-]*(/[a-zA-Z0-9][a-zA-Z0-9._-]*)*$ &&
       /${site,,}/ != */public_html/* ]] || die 'Invalid site path.'
    parent=$home/$site
    web=$parent/public_html
    root=$parent/$installation
    for directory in "$parent" "$web"; do
        [[ -d $directory && -r $directory && -x $directory && -O $directory && $(cd -P -- "$directory" && pwd -P) == "$directory" ]] ||
            die 'The site and its public_html must be existing physical directories of this account.'
    done
    identity=$(stat -c '%d:%i' -- "$web")
fi

checkLayout() {
    local directory file
    for directory in "$root" "$root/shared" "$root/shared/sessions" "$root/releases" "$root/incoming" "$root/backups"; do
        [[ -d $directory && ! -L $directory && -O $directory ]] || die 'Installation layout is invalid.'
    done
    [[ -f $root/shared/installation && ! -L $root/shared/installation && -O $root/shared/installation &&
       $(<"$root/shared/installation") == "$installation" ]] || die 'Installation marker is missing or different.'
    if [[ -n $web ]]; then
        [[ -f $root/shared/physical-web && ! -L $root/shared/physical-web && -O $root/shared/physical-web &&
           $(<"$root/shared/physical-web") == "$identity" &&
           $(stat -c '%a:%d' -- "$root") == "700:${identity%%:*}" &&
           ! -e $root/current && ! -L $root/current ]] || die 'Physical site marker or private directory is invalid.'
        for file in deploy.lock requests.lock maintenance deploy-order .env.local php-path; do
            file=$root/shared/$file
            [[ ! -L $file && ( ! -e $file || ( -f $file && -O $file ) ) ]] ||
                die 'A private state file or lock is occupied.'
        done
    else
        [[ ! -e $root/shared/physical-web && ! -L $root/shared/physical-web &&
           ! -e $root/shared/current-release && ! -L $root/shared/current-release ]] ||
            die 'Specify the site path for a physical installation.'
    fi
}

homeArchive=$home/stasis-web.tar.gz
checkHomePackage() {
    local name extra
    [[ -f $homeArchive && ! -L $homeArchive && -O $homeArchive &&
       -f $homeArchive.sha256 && ! -L $homeArchive.sha256 && -O $homeArchive.sha256 ]] ||
        die 'Place the package and its checksum in HOME.'
    read -r digest name extra < "$homeArchive.sha256"
    [[ $name == stasis-web.tar.gz && -z $extra && $digest =~ ^[0-9a-f]{64}$ ]] ||
        die 'Invalid package checksum file.'
    printf '%s  %s\n' "$digest" "$homeArchive" | sha256sum --strict -c --status || die 'Package checksum failed.'
}

if [[ $mode == prepare ]]; then
    checkHomePackage
    if [[ -e $root || -L $root ]]; then
        checkLayout
        [[ -f $root/shared/.env.local && ! -L $root/shared/.env.local && -O $root/shared/.env.local ]] ||
            die 'Private settings are missing or invalid.'
        echo 'The physical installation is already prepared.'
        exit 0
    fi
    contents=$(find "$web" -mindepth 1 -maxdepth 1 -printf x -quit)
    [[ -z $contents && -w $web ]] ||
        die 'public_html is occupied. No files have been changed.'
    [[ $(stat -c '%d' -- "$parent") == "${identity%%:*}" ]] ||
        die 'The private and public directories must be on the same filesystem.'
    prepare=$(mktemp -d -- "$parent/.stasis-prepare.XXXXXXXX")
    trap 'rm -rf -- "$prepare"' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP
    mkdir -p -- "$prepare"/{incoming,releases,shared/sessions,backups}
    printf '%s\n' "$installation" > "$prepare/shared/installation"
    printf '%s\n' "$identity" > "$prepare/shared/physical-web"
    tar -xOzf "$homeArchive" ./settings.example > "$prepare/shared/.env.local"
    mv -nT -- "$prepare" "$root"
    [[ ! -e $prepare ]] || die 'The private directory appeared during preparation.'
    echo 'Private settings are ready.'
    exit 0
fi

if [[ $mode == local ]]; then
    checkHomePackage
    revision=$(tar -xOzf "$homeArchive" ./REVISION)
    sequence=0
    attempt=1
fi
[[ $revision =~ ^[0-9a-f]{40}$ ]] || die 'Invalid revision.'
if [[ $mode != rollback ]]; then
    [[ ( $mode == check-upload || $digest =~ ^[0-9a-f]{64}$ ) &&
       $sequence =~ ^(0|[1-9][0-9]{0,10})$ && $attempt =~ ^[1-9][0-9]{0,6}$ ]] ||
        die 'Invalid deployment arguments.'
fi
checkLayout
cd -- "$root"
archive=incoming/$revision-$sequence-$attempt.tar.gz
if [[ $mode == check-upload ]]; then
    [[ ! -L $archive && ( ! -e $archive || ( -f $archive && -O $archive ) ) ]] ||
        die 'Incoming package path is occupied.'
    exit 0
fi
exec 9>> shared/deploy.lock
flock -n -x 9 || die 'Installation is already updating.'

if [[ $mode == local ]]; then
    if [[ ! -e $archive && ! -L $archive ]]; then
        upload=$(mktemp incoming/.upload.XXXXXXXX)
        trap 'rm -f -- "$upload"' EXIT
        cp -- "$homeArchive" "$upload"
        mv -nT -- "$upload" "$archive"
        [[ ! -e $upload ]] || die 'The incoming package path appeared during upload.'
        trap - EXIT
    fi
fi
if [[ $mode != rollback ]]; then
    [[ -f $archive && ! -L $archive && -O $archive ]] || die 'Package is missing.'
    printf '%s  %s\n' "$digest" "$archive" | sha256sum --strict -c --status || die 'Package checksum failed.'
fi

isRelease() {
    [[ $1 =~ ^releases/[0-9a-f]{40}$ && -d $1 && ! -L $1 ]]
}

active=-
if [[ -n $web ]]; then
    if [[ -e shared/current-release || -L shared/current-release ]]; then
        [[ -f shared/current-release && ! -L shared/current-release && -O shared/current-release ]] ||
            die 'The active release file is invalid.'
        read -r active < shared/current-release
        isRelease "$active" && cmp -s -- shared/current-release <(printf '%s\n' "$active") ||
            die 'The active release file is invalid.'
    fi
elif [[ -L current ]]; then
    active=$(readlink -- current)
    isRelease "$active" || exit 1
else
    [[ ! -e current ]] || exit 1
fi

if [[ $mode != rollback && -f shared/deploy-order ]]; then
    read -r previousSequence previousRevision < shared/deploy-order
    [[ $previousSequence =~ ^(0|[1-9][0-9]{0,10})$ && $previousRevision =~ ^[0-9a-f]{40}$ ]] || exit 1
    if [[ $mode == local ]]; then
        sequence=$previousSequence
    elif (( sequence < previousSequence )) || { (( sequence == previousSequence )) && [[ $revision != "$previousRevision" ]]; }; then
        echo 'A newer deployment has already started.'
        exit 1
    fi
fi

writeState() {
    local stateFile
    stateFile=$(mktemp shared/.state.XXXXXXXX)
    printf '%s\n' "$2" > "$stateFile"
    mv -Tf -- "$stateFile" "shared/$1"
}

writeOrder() {
    writeState deploy-order "$sequence $revision"
}

if [[ -e shared/mysql-migration || -L shared/mysql-migration ]]; then
    echo 'An interrupted MySQL migration requires operator recovery before deployment can resume.' >&2
    exit 1
fi

confirmed=-
if [[ -e shared/confirmed-release || -L shared/confirmed-release ]]; then
    [[ -f shared/confirmed-release && ! -L shared/confirmed-release && -O shared/confirmed-release ]] || exit 1
    confirmed=$(<shared/confirmed-release)
    isRelease "$confirmed" || exit 1
fi

pendingBase=
backup=-
if [[ -e shared/pending-deploy || -L shared/pending-deploy ]]; then
    [[ -f shared/pending-deploy && ! -L shared/pending-deploy && -O shared/pending-deploy ]] || exit 1
    read -r pendingBase backup extra < shared/pending-deploy
    [[ -z $extra ]] || exit 1
    if [[ $pendingBase == - ]]; then
        [[ $backup == - ]] || exit 1
    else
        isRelease "$pendingBase" && [[ $backup =~ ^backups/before-[0-9a-f]{40}-(0|[1-9][0-9]{0,10})(-[a-zA-Z0-9]{8})?\.dump$ ]] || exit 1
        [[ ! -L $backup && ( ! -e $backup || ( -f $backup && -O $backup && -s $backup ) ) ]] || exit 1
    fi
elif [[ $confirmed == - && $active != - ]]; then
    # Adopt only a legacy installation that finished deployment and left maintenance.
    [[ -f shared/deploy-order && ! -e shared/maintenance ]] || {
        echo 'No confirmed release. Verify the last healthy release before resuming the interrupted legacy deployment.' >&2
        exit 1
    }
    confirmed=$active
    writeState confirmed-release "$confirmed"
fi

release=releases/$revision
scratch=
linkDir=
shopt -s dotglob nullglob
webStage=
webRules=
checkPhysical() {
    local payload=$1 item name destination
    local -a rootItems assets
    [[ -O $web && ! -L $web && $(stat -c '%d:%i' -- "$web") == "$identity" ]] ||
        die 'The physical public_html has changed.'
    [[ -f $payload/web-gateway.php && ! -L $payload/web-gateway.php &&
       -f $payload/public/.htaccess && ! -L $payload/public/.htaccess &&
       -d $payload/public/assets && ! -L $payload/public/assets ]] || die 'Package lacks the physical web files.'
    if [[ -n $webStage ]]; then rm -rf -- "$webStage"; fi
    webStage=$(mktemp -d shared/.publish.XXXXXXXX)
    sed "s/@STASIS_INSTALLATION@/$installation/g" "$payload/web-gateway.php" > "$webStage/index.php"
    webRules="$payload/public/.htaccess"
    local installerEntry="$root/shared/installer-entry" installerRules="$root/shared/installer-rules"
    if [[ -f $root/shared/web-setup && ! -L $root/shared/web-setup ]]; then
        [[ -f $installerEntry && ! -L $installerEntry && -O $installerEntry &&
           -f $installerRules && ! -L $installerRules && -O $installerRules ]] ||
            die 'The installer publication references are missing.'
        samePublic "$installerEntry" "$web/stasis-setup.php" ||
            [[ ! -e $web/stasis-setup.php && ! -L $web/stasis-setup.php ]] ||
            die 'The public installer entry differs from the original.'
        webRules="$installerRules"
    fi
    rootItems=("$web"/*)
    if (( ${#rootItems[@]} )); then
        samePublic "$webStage/index.php" "$web/index.php" || die 'public_html belongs to another installation or contains other files.'
        for item in "${rootItems[@]}"; do
            case ${item##*/} in
                index.php|.htaccess|assets) ;;
                stasis-setup.php) [[ $webRules == "$installerRules" ]] || die 'Unexpected installer entry.' ;;
                *) die 'Unexpected file in public_html.' ;;
            esac
        done
    fi
    if [[ -e $web/.htaccess || -L $web/.htaccess ]]; then
        samePublic "$webRules" "$web/.htaccess" || die 'The public .htaccess differs from this release.'
    fi
    if [[ -e $web/assets || -L $web/assets ]]; then
        [[ -d $web/assets && ! -L $web/assets && -O $web/assets ]] || die 'The public assets directory is occupied.'
        for item in "$web/assets"/*; do
            assetName "${item##*/}" && [[ -f $item && ! -L $item && -O $item ]] ||
                die 'Unexpected file in the public assets directory.'
        done
    fi
    assets=("$payload/public/assets"/*)
    (( ${#assets[@]} )) || die 'Package has no assets.'
    for item in "${assets[@]}"; do
        name=${item##*/}
        assetName "$name" && [[ -f $item && ! -L $item ]] || die 'Invalid asset in the package.'
        destination=$web/assets/$name
        if [[ -e $destination || -L $destination ]]; then
            samePublic "$item" "$destination" || die 'An existing public asset has different content.'
        fi
    done
}

assetName() {
    [[ $1 =~ ^[A-Za-z0-9][A-Za-z0-9_-]*-[A-Za-z0-9_-]{8,}\.(css|js|mjs|json|png|jpe?g|gif|webp|avif|ico|svg|woff2?|ttf)$ ]]
}

samePublic() {
    [[ -f $2 && ! -L $2 && -O $2 ]] && cmp -s -- "$1" "$2"
}

publishFile() {
    local source=$1 destination=$2
    if [[ ! -e $destination && ! -L $destination ]]; then
        install -m 0644 -- "$source" "$webStage/file"
        mv -nT -- "$webStage/file" "$destination"
    fi
    samePublic "$source" "$destination" || die 'A public destination changed during installation.'
}

publishPhysical() {
    local item
    publishFile "$webStage/index.php" "$web/index.php"
    if [[ ! -e $web/assets && ! -L $web/assets ]]; then
        mkdir -m 0755 -- "$web/assets"
    fi
    [[ -d $web/assets && ! -L $web/assets && -O $web/assets &&
       $(stat -c '%d' -- "$web/assets") == "${identity%%:*}" ]] ||
        die 'The public assets directory changed during installation.'
    for item in "$1/public/assets"/*; do
        publishFile "$item" "$web/assets/${item##*/}"
    done
    publishFile "$webRules" "$web/.htaccess"
}

onExit() {
    [[ -z $scratch ]] || rm -rf -- "$scratch"
    [[ -z $linkDir ]] || rm -rf -- "$linkDir"
    [[ -z $webStage ]] || rm -rf -- "$webStage"
}
trap onExit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

pointCurrent() {
    if [[ -n $web ]]; then
        if [[ $1 == - ]]; then
            rm -f -- shared/current-release
        else
            writeState current-release "$1"
        fi
        return
    fi
    linkDir=$(mktemp -d .pointer.XXXXXXXX)
    ln -s -- "$1" "$linkDir/current"
    mv -Tf -- "$linkDir/current" current
    rmdir -- "$linkDir"
    linkDir=
}

php=php
if [[ -f shared/php-path ]]; then
    read -r php < shared/php-path
    [[ $php =~ ^/[a-zA-Z0-9/_.-]+$ && -x $php ]] || exit 1
fi

checkHttps() {
    local domain observed cutoff status
    domain=$("$php" "$release/hosting.php" domain 2>>"$log") || return 1
    cutoff=$((SECONDS + 130))
    while status=$(curl -q --fail --silent --show-error --max-time 20 --proto '=https' \
        --dump-header "$log.headers" --output "$log.body" --write-out '%{http_code}' \
        "https://$domain/api/health?revision=$revision" 2>>"$log") &&
        [[ $status == 200 && $(<"$log.body") == '{"status":"ok"}' ]]; do
        observed=$(awk 'tolower($1) == "x-stasis-revision:" { sub(/\r$/, "", $2); print $2 }' "$log.headers")
        [[ $observed != "$revision" ]] || return 0
        # A previously deployed gateway can still be cached by a PHP worker.
        [[ "releases/$observed" == "$confirmed" && $SECONDS -lt $cutoff ]] || return 1
        sleep 2
    done
    return 1
}

gateRequests() {
    touch shared/maintenance
    exec 8>> shared/requests.lock
    flock -w 60 -x 8
}

if [[ $mode == rollback ]]; then
    isRelease "$release" && [[ $confirmed != - && $(<"$release/REVISION") == "$revision" ]] ||
        die 'Select a saved release from this installation.'
    checkPhysical "$release"
    log=$(mktemp shared/deploy.XXXXXXXX)
    "$php" "$release/hosting.php" check >>"$log" 2>&1 || die 'Check the database settings in the private log.'
    gateRequests
    publishPhysical "$release"
    pointCurrent "$release"
    if ! checkHttps; then
        pointCurrent "$confirmed"
        die 'Rollback health failed. Confirmed release selected under maintenance.'
    fi
    writeState confirmed-release "$release"
    rm -f -- shared/maintenance shared/pending-deploy
    echo "Activated saved release $revision."
    exit 0
fi

if [[ $active == "$release" && $confirmed == "$release" ]] &&
   { [[ ! -e shared/maintenance ]] || [[ -n $pendingBase && $pendingBase != "$confirmed" ]]; }; then
    [[ -f $release/.package-sha256 && $(<"$release/.package-sha256") == "$digest" ]] || exit 1
    if [[ -n $web ]]; then
        checkPhysical "$release"
        log=$(mktemp shared/deploy.XXXXXXXX)
        checkHttps || die 'HTTPS verification failed for the active revision.'
        for item in "$release"/public/assets/*; do
            samePublic "$item" "$web/assets/${item##*/}" || die 'An active public asset is missing or different.'
        done
        samePublic "$webRules" "$web/.htaccess" || die 'The active public .htaccess is missing or different.'
    fi
    writeOrder
    rm -f -- shared/maintenance shared/pending-deploy
    rm -- "$archive"
    echo 'This revision is already active.'
    exit 0
fi

# Reject links, special files, absolute paths and traversal before unpacking.
tar --quoting-style=escape -tzf "$archive" | awk '
    $0 !~ /^\.\// || $0 ~ /(^|\/)\.\.(\/|$)|\\/ { invalid = 1 }
    END { exit invalid }
'
tar --quoting-style=escape -tvzf "$archive" | awk '
    $1 !~ /^[-d]/ { invalid = 1 }
    END { exit invalid }
'
scratch=$(mktemp -d releases/.unpack.XXXXXXXX)
tar --no-same-owner --no-same-permissions -xzf "$archive" -C "$scratch"
[[ $(<"$scratch/REVISION") == "$revision" && -f $scratch/public/.htaccess &&
   -f $scratch/public/index.php && -f $scratch/vendor/autoload_runtime.php && ! -e $scratch/.env.local ]] || exit 1
if [[ -n $web ]]; then checkPhysical "$scratch"; fi
if [[ -e $release || -L $release ]]; then
    [[ -d $release && ! -L $release && -f $release/.package-sha256 &&
       $(<"$release/.package-sha256") == "$digest" ]] || { echo 'Existing release differs from the package.' >&2; exit 1; }
else
    # Apache's static file worker can differ from the PHP/SSH account.
    if [[ -z $web ]]; then chmod 0711 -- "$root" releases "$scratch"; fi
    chmod 0700 -- shared shared/sessions backups incoming
    find "$scratch/public" -type d -exec chmod 0755 {} +
    find "$scratch/public" -type f -exec chmod 0644 {} +
    printf '%s\n' "$digest" > "$scratch/.package-sha256"
    mv -T -- "$scratch" "$release"
    scratch=
fi

log=$(mktemp shared/deploy.XXXXXXXX)
trap 'echo "Deployment stopped. Check the private deployment log in shared/." >&2; exit 1' ERR

driver=$("$php" "$release/hosting.php" driver 2>>"$log")
[[ $driver == pgsql || $driver == mysql ]] || { echo 'Unsupported database driver.' >&2; exit 1; }
if [[ -e shared/database-driver || -L shared/database-driver ]]; then
    [[ -f shared/database-driver && ! -L shared/database-driver && -O shared/database-driver &&
       $(<shared/database-driver) == "$driver" ]] || { echo 'Database driver differs from the installation.' >&2; exit 1; }
elif [[ $confirmed != - || $active != - || -n $pendingBase ]]; then
    # Releases and pending states created before the marker supported PostgreSQL only.
    [[ $driver == pgsql ]] || { echo 'Existing installation is PostgreSQL.' >&2; exit 1; }
fi

if [[ $driver == mysql ]]; then
    for client in mysql mysqldump; do
        command "$client" --no-defaults --no-login-paths --version >>"$log" 2>&1 ||
            die "Required MySQL client $client is unavailable. Check PATH and the private deployment log."
    done
fi

if [[ $driver == mysql && $confirmed == - && $active == - && -z $pendingBase ]]; then
    "$php" "$release/hosting.php" check-empty >>"$log" 2>&1
else
    "$php" "$release/hosting.php" check >>"$log" 2>&1
fi
if [[ ! -e shared/database-driver ]]; then
    writeState database-driver "$driver"
fi

gateRequests
writeOrder

if [[ -z $pendingBase || $pendingBase != "$confirmed" ]]; then
    backup=-
    if [[ $confirmed != - ]]; then
        backup=backups/before-$revision-$sequence.dump
        if [[ -n $web ]]; then
            # Reserve the name in pending-deploy under deploy.lock before dumping.
            # A revision activated again after rollback needs a fresh snapshot.
            backup=$(mktemp -u -- "backups/before-$revision-$sequence-XXXXXXXX.dump")
        fi
    fi
    writeState pending-deploy "$confirmed $backup"
fi

# An interrupted probe may have left current pointing at an unconfirmed candidate.
# Keep the confirmed version selected under maintenance until the next probe.
if [[ $confirmed != - && $active != "$confirmed" ]]; then
    pointCurrent "$confirmed"
fi

if [[ $backup != - && ! -f $backup ]]; then
    if ! "$php" "$release/hosting.php" backup "$root/$backup" >>"$log" 2>&1; then
        echo 'Backup failed. Maintenance remains enabled.' >&2
        exit 1
    fi
fi

if [[ $driver == mysql ]]; then
    # MySQL DDL commits implicitly. An interruption may leave an unrecorded migration partially applied.
    writeState mysql-migration "$revision"
fi
"$php" "$release/hosting.php" console doctrine:migrations:migrate --no-interaction >>"$log" 2>&1
if [[ $driver == mysql ]]; then
    rm -- shared/mysql-migration
fi
"$php" "$release/hosting.php" console cache:warmup --no-interaction >>"$log" 2>&1

if [[ -n $web ]]; then
    checkPhysical "$release"
    publishPhysical "$release"
fi
pointCurrent "$release"
if [[ $confirmed != - || -n $web ]] && ! checkHttps; then
    pointCurrent "$confirmed"
    if [[ $confirmed == - ]]; then
        die 'HTTPS verification failed. No release selected; maintenance remains enabled.'
    fi
    die 'HTTPS verification failed. Previous release selected under maintenance.'
fi
# Commit the selected version before reopening HTTP traffic. Leave the pending
# record until after maintenance is lifted so a retry can finish cleanly.
writeState confirmed-release "$release"
rm -- shared/maintenance
rm -- shared/pending-deploy "$archive"
echo "Activated $revision."
