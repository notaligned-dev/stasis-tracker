<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

const STASIS_PACKAGE_DIR = __DIR__;
const STASIS_SHARED_DIR = __DIR__.'/../../shared';

function stasisSettings(): array
{
    require_once STASIS_PACKAGE_DIR.'/vendor/autoload.php';

    $path = STASIS_SHARED_DIR.'/.env.local';
    if (!is_file($path) || (fileperms($path) & 0077) !== 0) {
        throw new RuntimeException('Private settings are missing or writable/readable by other users.');
    }

    $settings = (new Dotenv())->parse((string) file_get_contents($path));
    foreach (['STASIS_HOST', 'APP_SECRET', 'POSTGRES_HOST', 'POSTGRES_DB', 'POSTGRES_USER', 'POSTGRES_PASSWORD'] as $name) {
        if ('' === ($settings[$name] ?? '')) {
            throw new RuntimeException('A required setting is missing.');
        }
    }

    $port = $settings['POSTGRES_PORT'] ?? '5432';
    if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
        || !preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/D', $settings['STASIS_HOST'])
        || strlen($settings['APP_SECRET']) < 32) {
        throw new RuntimeException('The port, domain or application secret is invalid.');
    }

    $settings['POSTGRES_PORT'] = $port;
    $settings['APP_ENV'] = 'prod';
    $settings['APP_DEBUG'] = '0';
    $settings['DEFAULT_URI'] = 'https://'.$settings['STASIS_HOST'].'/';
    $settings['STASIS_PUBLIC_URL'] = $settings['DEFAULT_URI'];
    $settings += ['STASIS_SMTP_DSN' => '', 'STASIS_MAIL_FROM' => ''];

    return $settings;
}

function stasisProcess(array $command, array $environment): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, STASIS_PACKAGE_DIR, $environment + ['PATH' => (string) getenv('PATH')]);
    if (!is_resource($process) || 0 !== proc_close($process)) {
        throw new RuntimeException('A host command failed.');
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $settings = stasisSettings();
        switch ($argv[1] ?? '') {
            case 'check':
                if (PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600) {
                    throw new RuntimeException('PHP 8.5 is required.');
                }
                foreach (['ctype', 'iconv', 'mbstring', 'pdo_pgsql', 'xml'] as $extension) {
                    if (!extension_loaded($extension)) {
                        throw new RuntimeException('A PHP extension is missing.');
                    }
                }
                break;
            case 'domain':
                echo $settings['STASIS_HOST'], "\n";
                break;
            case 'backup':
                $output = $argv[2] ?? throw new RuntimeException('Missing backup path.');
                stasisProcess(['pg_dump', '--no-password', '--format=custom', '--file='.$output, '--dbname='.$settings['POSTGRES_DB']], [
                    'PGHOST' => $settings['POSTGRES_HOST'],
                    'PGPORT' => $settings['POSTGRES_PORT'],
                    'PGUSER' => $settings['POSTGRES_USER'],
                    'PGPASSWORD' => $settings['POSTGRES_PASSWORD'],
                ] + array_intersect_key($settings, array_flip(['PGSSLMODE', 'PGSSLROOTCERT'])));
                stasisProcess(['pg_restore', '--list', $output], []);
                break;
            case 'console':
                stasisProcess([PHP_BINARY, 'bin/console', ...array_slice($argv, 2)], $settings);
                break;
            default:
                throw new RuntimeException('Expected check, domain, backup, or console.');
        }
    } catch (Throwable) {
        fwrite(STDERR, "Hosting command failed. Check the private settings, PHP 8.5 extensions and host tools.\n");
        exit(1);
    }
}
