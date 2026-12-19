<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
umask(0077);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$setupWeb = __DIR__;
$setupSite = dirname($setupWeb);
$setupPrivate = $setupSite.'/stasis-setup';
if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)
    || basename($setupWeb) !== 'public_html'
    || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== $setupWeb
    || realpath($setupPrivate) !== $setupPrivate
    || !is_file($setupPrivate.'/wizard.php')) {
    http_response_code(404);
    exit;
}

require $setupPrivate.'/wizard.php';
