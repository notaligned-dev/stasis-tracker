#!/usr/bin/env bash
set -euo pipefail
umask 077

# This script can be supplied over SSH stdin. All arguments are validated before use.
installation=${1:-}
revision=${2:-}
digest=${3:-}
sequence=${4:-}
attempt=${5:-}
[[ $installation =~ ^stasis-[a-z0-9][a-z0-9-]{0,40}$ && $revision =~ ^[0-9a-f]{40}$ &&
   $digest =~ ^[0-9a-f]{64}$ && $sequence =~ ^(0|[1-9][0-9]{0,10})$ &&
   $attempt =~ ^[1-9][0-9]{0,6}$ ]] || { echo 'Invalid deployment arguments.' >&2; exit 1; }

root=$HOME/$installation
for directory in "$root" "$root/shared" "$root/shared/sessions" "$root/releases" "$root/incoming" "$root/backups"; do
    [[ -d $directory && ! -L $directory && -O $directory ]] || { echo 'Installation layout is invalid.' >&2; exit 1; }
done
cd -- "$root"
[[ -f shared/installation && ! -L shared/installation && -O shared/installation &&
   $(<shared/installation) == "$installation" ]] || { echo 'Installation marker is missing or different.' >&2; exit 1; }
exec 9> shared/deploy.lock
flock -n -x 9 || { echo 'Installation is already updating.' >&2; exit 1; }
archive=incoming/$revision-$sequence-$attempt.tar.gz
[[ -f $archive && ! -L $archive && -O $archive ]] || { echo 'Package is missing.' >&2; exit 1; }
printf '%s  %s\n' "$digest" "$archive" | sha256sum --strict -c --status || { echo 'Package checksum failed.' >&2; exit 1; }

isRelease() {
    [[ $1 =~ ^releases/[0-9a-f]{40}$ && -d $1 && ! -L $1 ]]
}

active=-
if [[ -L current ]]; then
    active=$(readlink -- current)
    isRelease "$active" || exit 1
else
    [[ ! -e current ]] || exit 1
fi

if [[ -f shared/deploy-order ]]; then
    read -r previousSequence previousRevision < shared/deploy-order
    [[ $previousSequence =~ ^(0|[1-9][0-9]{0,10})$ && $previousRevision =~ ^[0-9a-f]{40}$ ]] || exit 1
    if (( sequence < previousSequence )) || { (( sequence == previousSequence )) && [[ $revision != "$previousRevision" ]]; }; then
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
        isRelease "$pendingBase" && [[ $backup =~ ^backups/before-[0-9a-f]{40}-(0|[1-9][0-9]{0,10})\.dump$ ]] || exit 1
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
if [[ $active == "$release" && $confirmed == "$release" ]] &&
   { [[ ! -e shared/maintenance ]] || [[ -n $pendingBase && $pendingBase != "$confirmed" ]]; }; then
    [[ -f $release/.package-sha256 && $(<"$release/.package-sha256") == "$digest" ]] || exit 1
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
linkDir=
onExit() {
    [[ -z $scratch ]] || rm -rf -- "$scratch"
    [[ -z $linkDir ]] || rm -rf -- "$linkDir"
}

pointCurrent() {
    linkDir=$(mktemp -d .pointer.XXXXXXXX)
    ln -s -- "$1" "$linkDir/current"
    mv -Tf -- "$linkDir/current" current
    rmdir -- "$linkDir"
    linkDir=
}
trap onExit EXIT
tar --no-same-owner --no-same-permissions -xzf "$archive" -C "$scratch"
[[ $(<"$scratch/REVISION") == "$revision" && -f $scratch/public/.htaccess &&
   -f $scratch/public/index.php && -f $scratch/vendor/autoload_runtime.php && ! -e $scratch/.env.local ]] || exit 1
if [[ -e $release || -L $release ]]; then
    [[ -d $release && ! -L $release && -f $release/.package-sha256 &&
       $(<"$release/.package-sha256") == "$digest" ]] || { echo 'Existing release differs from the package.' >&2; exit 1; }
else
    # Apache's static file worker can differ from the PHP/SSH account.
    chmod 0711 -- "$root" releases "$scratch"
    chmod 0700 -- shared shared/sessions backups incoming
    find "$scratch/public" -type d -exec chmod 0755 {} +
    find "$scratch/public" -type f -exec chmod 0644 {} +
    printf '%s\n' "$digest" > "$scratch/.package-sha256"
    mv -T -- "$scratch" "$release"
    scratch=
fi

php=php
if [[ -f shared/php-path ]]; then
    read -r php < shared/php-path
    [[ $php =~ ^/[a-zA-Z0-9/_.-]+$ && -x $php ]] || exit 1
fi
log=$(mktemp shared/deploy.XXXXXXXX)
trap 'echo "Deployment stopped. Check the private deployment log in shared/." >&2; exit 1' ERR

"$php" "$release/hosting.php" check >"$log" 2>&1
touch shared/maintenance
exec 8> shared/requests.lock
flock -w 60 -x 8
writeOrder

if [[ -z $pendingBase || $pendingBase != "$confirmed" ]]; then
    backup=-
    if [[ $confirmed != - ]]; then
        backup=backups/before-$revision-$sequence.dump
    fi
    writeState pending-deploy "$confirmed $backup"
fi

# An interrupted probe may have left current pointing at an unconfirmed candidate.
# Keep the confirmed version selected under maintenance until the next probe.
if [[ $confirmed != - && $active != "$confirmed" ]]; then
    pointCurrent "$confirmed"
fi

if [[ $backup != - && ! -f $backup ]]; then
    partial=$(mktemp backups/.dump.XXXXXXXX)
    if ! "$php" "$release/hosting.php" backup "$root/$partial" >>"$log" 2>&1; then
        rm -- "$partial"
        echo 'Backup failed. Maintenance remains enabled.' >&2
        exit 1
    fi
    mv -Tf -- "$partial" "$backup"
fi

"$php" "$release/hosting.php" console doctrine:migrations:migrate --no-interaction >>"$log" 2>&1
"$php" "$release/hosting.php" console cache:warmup --no-interaction >>"$log" 2>&1
checkHttps() {
    local domain observed cutoff
    domain=$("$php" "$release/hosting.php" domain 2>>"$log") || return 1
    cutoff=$((SECONDS + 130))
    while curl --fail --silent --show-error --max-time 20 --proto '=https' \
        --dump-header "$log.headers" --output "$log.body" "https://$domain/api/health?revision=$revision" 2>>"$log" &&
        grep -Fxq '{"status":"ok"}' "$log.body"; do
        observed=$(awk 'tolower($1) == "x-stasis-revision:" { sub(/\r$/, "", $2); print $2 }' "$log.headers")
        [[ $observed != "$revision" ]] || return 0
        # A previously deployed gateway can still be cached by a PHP worker.
        [[ "releases/$observed" == "$confirmed" && $SECONDS -lt $cutoff ]] || return 1
        sleep 2
    done
    return 1
}

pointCurrent "$release"
if [[ $confirmed != - ]] && ! checkHttps; then
    pointCurrent "$confirmed"
    echo 'HTTPS verification failed. Previous release selected under maintenance.' >&2
    exit 1
fi
# Commit the selected version before reopening HTTP traffic. Leave the pending
# record until after maintenance is lifted so a retry can finish cleanly.
writeState confirmed-release "$release"
rm -- shared/maintenance
rm -- shared/pending-deploy "$archive"
echo "Activated $revision."
