<?php

declare(strict_types=1);

ini_set('display_errors', '0');
$unavailable = static function (): never {
    http_response_code(503);
    header('Cache-Control: no-store');
    exit;
};

clearstatcache(true);
$root = dirname(__DIR__).'/@STASIS_INSTALLATION@';
$shared = $root.'/shared';
if (realpath($shared) !== $shared) {
    $unavailable();
}

$path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
$healthProbe = '/api/health' === $path && 'GET' === ($_SERVER['REQUEST_METHOD'] ?? '');
if (!$healthProbe) {
    $lock = $shared.'/requests.lock';
    $requests = is_file($lock) && !is_link($lock) ? @fopen($lock, 'r') : false;
    if (false === $requests || !flock($requests, LOCK_SH | LOCK_NB) || is_file($shared.'/maintenance')) {
        $unavailable();
    }
    // Keep the lock through PHP shutdown callbacks.
    $GLOBALS['stasisWebRequestLock'] = $requests;
}

$pointer = $shared.'/current-release';
$selection = is_file($pointer) && !is_link($pointer) ? @file_get_contents($pointer, false, null, 0, 51) : false;
if (!is_string($selection) || !preg_match('~\Areleases/[0-9a-f]{40}\n\z~D', $selection)) {
    $unavailable();
}

$entry = $root.'/'.rtrim($selection, "\n").'/public/index.php';
if (realpath($entry) !== $entry || !is_file($entry)) {
    $unavailable();
}
// Symfony Runtime re-enters SCRIPT_FILENAME. Set the verified private path so
// the stable gateway never runs twice and OPcache keys each release separately.
define('STASIS_WEB_ENTRY', $entry);
define('STASIS_WEB_HEALTH_PROBE', $healthProbe);
$_SERVER['SCRIPT_FILENAME'] = $entry;

return require $entry;
