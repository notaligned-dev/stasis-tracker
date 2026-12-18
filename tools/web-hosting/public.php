<?php

declare(strict_types=1);

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

ini_set('display_errors', '0');

// Acquire the deployment gate before looking up current, including when a
// previously cached gateway has already supplied a tentative entry path.
if (!defined('STASIS_WEB_HEALTH_PROBE')) {
    $root = dirname(__DIR__, 3);
    $unavailable = static function (): never {
        http_response_code(503);
        header('Cache-Control: no-store');
        exit;
    };

    clearstatcache(true);
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
    $healthProbe = '/api/health' === $path && 'GET' === ($_SERVER['REQUEST_METHOD'] ?? '');
    if (!$healthProbe) {
        $requests = @fopen($root.'/shared/requests.lock', 'c+');
        if (false === $requests || !flock($requests, LOCK_SH | LOCK_NB) || is_file($root.'/shared/maintenance')) {
            $unavailable();
        }
        // PHP releases this resource at request teardown, after shutdown callbacks.
        $GLOBALS['stasisWebRequestLock'] = $requests;
    }

    $release = @readlink($root.'/current');
    if (!is_string($release) || !preg_match('~\Areleases/[0-9a-f]{40}\z~D', $release)) {
        $unavailable();
    }

    $entry = $root.'/'.$release.'/public/index.php';
    if (defined('STASIS_WEB_ENTRY')) {
        if (STASIS_WEB_ENTRY !== $entry) {
            $unavailable();
        }
    } else {
        define('STASIS_WEB_ENTRY', $entry);
    }

    define('STASIS_WEB_HEALTH_PROBE', $healthProbe);
    $_SERVER['SCRIPT_FILENAME'] = $entry;
}
if (__FILE__ !== STASIS_WEB_ENTRY) {
    return require STASIS_WEB_ENTRY;
}

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'prod';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';
require_once dirname(__DIR__).'/hosting.php';

return static function (): Kernel {
    $stop = static function (int $status): never {
        http_response_code($status);
        header('Cache-Control: no-store');
        exit;
    };

    try {
        $settings = stasisSettings();
        if (strtolower($_SERVER['HTTP_HOST'] ?? '') !== $settings['STASIS_HOST']
            || !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
            $stop(400);
        }

        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (STASIS_WEB_HEALTH_PROBE) {
            header('X-Stasis-Revision: '.trim((string) file_get_contents(STASIS_PACKAGE_DIR.'/REVISION')));
            header('Cache-Control: no-store');
        }
        if ('/' === $path || preg_match('~\A/(?:projects|tasks)/~', $path)) {
            if (!in_array($method, ['HEAD', 'GET'], true)) {
                $stop(405);
            }
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-cache');
            if ('GET' === $method) {
                readfile(__DIR__.'/index.html');
            }
            exit;
        }
        if ('/api' !== $path && !str_starts_with($path, '/api/')) {
            $stop(404);
        }

        // Match the request as Symfony sees it, including percent-encoded paths.
        $apiPath = Symfony\Component\HttpFoundation\Request::createFromGlobals()->getPathInfo();
        if ('POST' === $method && '/api/auth/login' === rawurldecode($apiPath)) {
            $rateFile = fopen(STASIS_SHARED_DIR.'/login-rate.json', 'c+');
            if (false === $rateFile || !flock($rateFile, LOCK_EX)) {
                $stop(503);
            }
            $window = intdiv(time(), 300);
            $state = json_decode(stream_get_contents($rateFile), true);
            if (($state['window'] ?? null) !== $window) {
                $state = ['window' => $window, 'total' => 0, 'clients' => []];
            }
            $client = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
            $attempts = $state['clients'][$client] ?? 0;
            if ($attempts >= 30 || $state['total'] >= 300) {
                header('Retry-After: '.(300 - (time() % 300)));
                $stop(429);
            }

            ++$state['total'];
            $state['clients'][$client] = $attempts + 1;
            rewind($rateFile);
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            if (!ftruncate($rateFile, 0) || fwrite($rateFile, $encoded) !== strlen($encoded) || !fflush($rateFile)) {
                $stop(503);
            }
            fclose($rateFile);
        }

        if (false === session_save_path(STASIS_SHARED_DIR.'/sessions')) {
            $stop(503);
        }
        (new Dotenv())->populate($settings, overrideExistingVars: true);
    } catch (Throwable) {
        $stop(503);
    }
    return new Kernel('prod', false);
};
