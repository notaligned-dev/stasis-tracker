#!/usr/bin/env bash
set -euo pipefail

package=${1:?Provide the prepared application package directory}
output=${2:?Provide the artifact output directory}
repo=$(cd -- "$(dirname -- "$0")/../.." && pwd -P)
build=$(mktemp -d)
trap 'rm -rf -- "$build"' EXIT
mkdir -p -- "$output"

tar --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner --mode='u+rwX,go+rX,go-w' \
    -C "$package" -cf - . | gzip -n > "$build/stasis-web.tar.gz"
cp -- "$build/stasis-web.tar.gz" "$output/stasis-web.tar.gz"
read -r digest _ < <(sha256sum -- "$output/stasis-web.tar.gz")
printf '%s  stasis-web.tar.gz\n' "$digest" > "$output/stasis-web.tar.gz.sha256"

# Extraction never writes the live application gateway or configuration.
mkdir -p -- "$build/site/public_html" "$build/site/stasis-setup/view"
cp -- "$repo/tools/web-hosting/installer/entry.php" "$build/site/public_html/stasis-setup.php"
cp -- "$repo/tools/web-hosting/installer/"{wizard,state,database,installation}.php "$build/site/stasis-setup/"
cp -- "$repo/tools/web-hosting/installer/view/"{page.php,installer.css,installer.js} "$build/site/stasis-setup/view/"
cp -- "$repo/tools/web-hosting/installer/README.txt" "$build/site/stasis-setup/README.txt"
cp -R -- "$package" "$build/site/stasis-setup/package"
printf '%s\n' "$digest" > "$build/site/stasis-setup/package/.package-sha256"
php -r '
$root = $argv[1];
$zip = new ZipArchive();
if (true !== $zip->open($argv[2], ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
    exit(1);
}
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isLink() || !$file->isFile()) {
        exit(1);
    }
    $files[$file->getPathname()] = str_replace("\\", "/", substr($file->getPathname(), strlen($root) + 1));
}
ksort($files);
foreach ($files as $path => $name) {
    if (!$zip->addFile($path, $name) || !$zip->setMtimeName($name, 315532800)
        || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
        exit(1);
    }
}
exit($zip->close() ? 0 : 1);
' "$build/site" "$output/stasis-install.zip"
read -r digest _ < <(sha256sum -- "$output/stasis-install.zip")
printf '%s  stasis-install.zip\n' "$digest" > "$output/stasis-install.zip.sha256"
