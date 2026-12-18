#!/usr/bin/env bash
set -euo pipefail

output=${1:?Provide an absolute output directory outside the checkout}
revision=${2:?Provide the exact source revision}
[[ $output == /* && $revision =~ ^[0-9a-f]{40}$ ]]
repo=$(cd -- "$(dirname -- "$0")/../.." && pwd -P)
mkdir -p -- "$output"
output=$(cd -- "$output" && pwd -P)
[[ $output != "$repo" && $output != "$repo/"* ]]

build=$(mktemp -d)
trap 'rm -rf -- "$build"' EXIT
package=$build/package
mkdir -p -- "$package/public" "$build/frontend"

cp -R -- "$repo/backend/"{bin,config,migrations,src,composer.json,composer.lock} "$package/"
rm -f -- "$package/bin/phpunit" "$package/config/reference.php"
printf '%s\n' 'APP_ENV=prod' 'APP_DEBUG=0' > "$package/.env"
cp -- "$repo/tools/web-hosting/"{hosting.php,deploy.sh,web-gateway.php} "$package/"
cp -- "$repo/tools/web-hosting/public.php" "$package/public/index.php"
cp -- "$repo/tools/web-hosting/apache.htaccess" "$package/public/.htaccess"
cp -- "$repo/tools/web-hosting/settings.example" "$package/settings.example"
cp -- "$repo/frontend/"{index.html,package.json,package-lock.json,tsconfig.json,vite.config.ts} "$build/frontend/"
cp -R -- "$repo/frontend/src" "$build/frontend/"
find "$build/frontend/src" -name '*.test.ts' -delete

composer --working-dir="$package" install --no-dev --no-interaction --no-scripts --prefer-dist
composer --working-dir="$package" dump-autoload --no-dev --classmap-authoritative --no-interaction
test -s "$package/vendor/autoload_runtime.php"
rm -f -- "$package/vendor/bin/"phpunit

npm --prefix "$build/frontend" ci --no-audit --no-fund
npm --prefix "$build/frontend" run typecheck
npm --prefix "$build/frontend" run build
cp -R -- "$build/frontend/dist/." "$package/public/"
printf '%s\n' "$revision" > "$package/REVISION"

tar --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner --mode='u+rwX,go+rX,go-w' \
    -C "$package" -cf - . | gzip -n > "$build/stasis-web.tar.gz"
cp -- "$build/stasis-web.tar.gz" "$output/stasis-web.tar.gz"
(cd -- "$output" && sha256sum stasis-web.tar.gz > stasis-web.tar.gz.sha256)
