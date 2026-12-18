<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

const STASIS_PACKAGE_DIR = __DIR__;
const STASIS_SHARED_DIR = __DIR__.'/../../shared';
const STASIS_BACKUPS_DIR = __DIR__.'/../../backups';

function stasisPrivateSettings(string $path): array
{
    require_once STASIS_PACKAGE_DIR.'/vendor/autoload.php';
    if (is_link($path) || !is_file($path) || (fileperms($path) & 0077) !== 0) {
        throw new RuntimeException('Private settings are missing or writable/readable by other users.');
    }

    return (new Dotenv())->parse((string) file_get_contents($path));
}

function stasisDatabaseSettings(array $settings): array
{
    $driver = $settings['STASIS_DB_DRIVER'] ?? 'pgsql';
    $prefix = match ($driver) {
        'pgsql' => 'POSTGRES_',
        'mysql' => 'MYSQL_',
        default => throw new RuntimeException('Unsupported database driver.'),
    };
    $other = $driver === 'pgsql' ? 'MYSQL_' : 'POSTGRES_';
    foreach ($settings as $key => $value) {
        if (str_starts_with($key, $other) && $value !== '') {
            throw new RuntimeException('Settings for two database drivers are present.');
        }
    }

    foreach (['HOST', 'DB', 'USER', 'PASSWORD'] as $name) {
        if ('' === ($settings[$prefix.$name] ?? '')) {
            throw new RuntimeException('A required database setting is missing.');
        }
    }

    $port = $settings[$prefix.'PORT'] ?? ($driver === 'pgsql' ? '5432' : '3306');
    $version = $settings[$prefix.'SERVER_VERSION'] ?? ($driver === 'pgsql' ? '17' : '8.4.0');
    // Keep host/database values as separate DSN components and client arguments.
    if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
        || preg_match('/[;=\x00-\x1f\x7f]/', $settings[$prefix.'HOST'].$settings[$prefix.'DB'])
        || preg_match('~\Apostgres(?:ql)?://~i', $settings[$prefix.'DB'])
        || !stasisSupportedDatabaseVersion($driver, $version)) {
        throw new RuntimeException('A database setting is invalid.');
    }
    if ($driver === 'mysql' && strcasecmp($settings['MYSQL_HOST'], 'localhost') === 0) {
        // PDO and the backup/restore clients must all use the same TCP endpoint.
        $settings['MYSQL_HOST'] = '127.0.0.1';
    }
    $settings[$prefix.'PORT'] = $port;
    $settings[$prefix.'SERVER_VERSION'] = $version;
    $settings['STASIS_DB_DRIVER'] = $driver;

    return $settings;
}

function stasisSupportedDatabaseVersion(string $driver, string $version): bool
{
    return 1 === preg_match($driver === 'pgsql' ? '/\A17(?:[.\s]|\z)/' : '/\A8\.4(?:[.\s]|\z)/', $version);
}

function stasisSettings(): array
{
    $settings = stasisDatabaseSettings(stasisPrivateSettings(STASIS_SHARED_DIR.'/.env.local'));
    $marker = STASIS_SHARED_DIR.'/database-driver';
    if (is_link($marker) || (file_exists($marker) && (!is_file($marker)
        || trim((string) file_get_contents($marker)) !== $settings['STASIS_DB_DRIVER']))) {
        throw new RuntimeException('Database driver differs from the installation.');
    }
    if (!preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/D', $settings['STASIS_HOST'] ?? '')
        || strlen($settings['APP_SECRET'] ?? '') < 32) {
        throw new RuntimeException('The domain or application secret is invalid.');
    }
    $settings['APP_ENV'] = 'prod';
    $settings['APP_DEBUG'] = '0';
    $settings['DEFAULT_URI'] = 'https://'.$settings['STASIS_HOST'].'/';
    $settings['STASIS_PUBLIC_URL'] = $settings['DEFAULT_URI'];
    $settings += ['STASIS_SMTP_DSN' => '', 'STASIS_MAIL_FROM' => ''];

    return $settings;
}

function stasisCheckPhp(string $driver): void
{
    if (PHP_VERSION_ID < 80500 || PHP_VERSION_ID >= 80600) {
        throw new RuntimeException('PHP 8.5 is required.');
    }
    foreach (['ctype', 'iconv', 'mbstring', 'pdo', 'pdo_'.$driver, 'xml'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('A PHP extension is missing.');
        }
    }
}

function stasisCheckDatabase(array $settings, bool $empty = false): void
{
    $driver = $settings['STASIS_DB_DRIVER'];
    $prefix = $driver === 'pgsql' ? 'POSTGRES_' : 'MYSQL_';
    $dsn = sprintf('%s:host=%s;port=%s;dbname=%s', $driver, $settings[$prefix.'HOST'],
        $settings[$prefix.'PORT'], $settings[$prefix.'DB']);
    if ($driver === 'mysql') {
        $dsn .= ';charset=utf8mb4';
    } elseif (isset($settings['PGSSLMODE'])) {
        if (!in_array($settings['PGSSLMODE'], ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
            throw new RuntimeException('Invalid PostgreSQL SSL mode.');
        }
        $dsn .= ';sslmode='.$settings['PGSSLMODE'];
    }
    if ($driver === 'pgsql' && isset($settings['PGSSLROOTCERT'])) {
        putenv('PGSSLROOTCERT='.$settings['PGSSLROOTCERT']);
    }

    $database = new PDO($dsn, $settings[$prefix.'USER'], $settings[$prefix.'PASSWORD'], [PDO::ATTR_TIMEOUT => 5]);
    if (!stasisSupportedDatabaseVersion($driver, (string) $database->getAttribute(PDO::ATTR_SERVER_VERSION))) {
        throw new RuntimeException('Unsupported database server version.');
    }
    $name = $database->query($driver === 'pgsql' ? 'SELECT current_database()' : 'SELECT DATABASE()')->fetchColumn();
    if ($name !== $settings[$prefix.'DB']) {
        throw new RuntimeException('Connected to a different database.');
    }
    if ($empty) {
        $probe = $driver === 'pgsql'
            ? "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema())"
            : 'SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE())';
        if ((bool) $database->query($probe)->fetchColumn()) {
            throw new RuntimeException('The database must be empty.');
        }
    }
}

function stasisProcess(array $command, array $environment, ?array $streams = null): void
{
    $process = proc_open($command, $streams ?? [STDIN, STDOUT, STDERR], $pipes, STASIS_PACKAGE_DIR,
        $environment + ['PATH' => (string) getenv('PATH')]);
    if (!is_resource($process) || 0 !== proc_close($process)) {
        throw new RuntimeException('A host command failed.');
    }
}

function stasisPostgresEnvironment(array $settings): array
{
    return [
        'PGHOST' => $settings['POSTGRES_HOST'],
        'PGPORT' => $settings['POSTGRES_PORT'],
        'PGUSER' => $settings['POSTGRES_USER'],
        'PGPASSWORD' => $settings['POSTGRES_PASSWORD'],
        'PGDATABASE' => $settings['POSTGRES_DB'],
    ] + array_intersect_key($settings, array_flip(['PGSSLMODE', 'PGSSLROOTCERT']));
}

function stasisMysqlProcess(array $settings, array $arguments, array $streams): void
{
    $file = tempnam(STASIS_SHARED_DIR, '.mysql-client.');
    if ($file === false) {
        throw new RuntimeException('Unable to prepare private MySQL client options.');
    }
    try {
        $options = "[client]\nprotocol=TCP\ndefault-character-set=utf8mb4\n";
        foreach (['host' => 'HOST', 'port' => 'PORT', 'user' => 'USER', 'password' => 'PASSWORD'] as $name => $key) {
            $value = strtr($settings['MYSQL_'.$key], ["\\" => "\\\\", '"' => '\\"', "\n" => '\n', "\r" => '\r',
                "\t" => '\t', "\x08" => '\b']);
            $options .= $name.'="'.$value."\"\n";
        }
        if (file_put_contents($file, $options) !== strlen($options)) {
            throw new RuntimeException('Unable to write private MySQL client options.');
        }
        $command = array_shift($arguments);
        stasisProcess([$command, '--defaults-file='.$file, '--no-login-paths', ...$arguments], [], $streams);
    } finally {
        unlink($file);
    }
}

function stasisBackupPath(string $path): string
{
    $backups = realpath(STASIS_BACKUPS_DIR);
    if ($backups === false || is_link(STASIS_BACKUPS_DIR) || (fileperms($backups) & 0077) !== 0
        || realpath(dirname($path)) !== $backups
        || !str_ends_with(basename($path), '.dump') || is_link($path)) {
        throw new RuntimeException('The dump must be in the private backups directory.');
    }

    return $backups.'/'.basename($path);
}

function stasisCheckMysqlDump($file): void
{
    rewind($file);
    if (!str_starts_with((string) fgets($file, 128), '-- MySQL dump ') || fseek($file, -128, SEEK_END) !== 0
        || !preg_match('/\n-- Dump completed on [^\r\n]+\r?\n\z/', (string) stream_get_contents($file))) {
        throw new RuntimeException('MySQL dump is incomplete or has a different format.');
    }
    rewind($file);
}

function stasisBackup(array $settings, string $output): void
{
    $destination = stasisBackupPath($output);
    if (file_exists($destination)) {
        throw new RuntimeException('A backup with this name already exists.');
    }
    $temporary = tempnam(dirname($destination), '.dump.');
    if ($temporary === false) {
        throw new RuntimeException('Unable to create a private temporary dump.');
    }
    try {
        $quiet = ['file', '/dev/null', 'w'];
        if ($settings['STASIS_DB_DRIVER'] === 'pgsql') {
            stasisProcess(['pg_dump', '--no-password', '--format=custom', '--file='.$temporary],
                stasisPostgresEnvironment($settings), [STDIN, $quiet, STDERR]);
            stasisProcess(['pg_restore', '--list', $temporary], [], [STDIN, $quiet, STDERR]);
        } else {
            $stream = fopen($temporary, 'w+b');
            if ($stream === false) {
                throw new RuntimeException('Unable to open the temporary dump.');
            }
            try {
                stasisMysqlProcess($settings, ['mysqldump', '--single-transaction', '--quick', '--skip-lock-tables',
                    '--skip-add-locks', '--no-tablespaces', '--set-gtid-purged=OFF', '--column-statistics=0',
                    '--skip-triggers', '--skip-add-drop-table', '--hex-blob', '--', $settings['MYSQL_DB']],
                    [STDIN, $stream, STDERR]);
                stasisCheckMysqlDump($stream);
            } finally {
                fclose($stream);
            }
        }
        if (file_exists($destination) || is_link($destination) || !rename($temporary, $destination)) {
            throw new RuntimeException('Unable to publish the complete dump.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function stasisRestore(array $source, string $input, string $settingsPath): void
{
    $target = stasisDatabaseSettings(stasisPrivateSettings($settingsPath));
    $driver = $source['STASIS_DB_DRIVER'];
    $db = $driver === 'pgsql' ? 'POSTGRES_DB' : 'MYSQL_DB';
    if ($driver !== $target['STASIS_DB_DRIVER'] || strcasecmp($source[$db], $target[$db]) === 0) {
        throw new RuntimeException('Restore requires a separate database of the same type.');
    }
    stasisCheckPhp($driver);
    $input = stasisBackupPath($input);
    if (!is_file($input) || (fileperms($input) & 0077) !== 0) {
        throw new RuntimeException('The private dump is missing.');
    }
    stasisCheckDatabase($target, empty: true);
    if ($driver === 'pgsql') {
        stasisProcess(['pg_restore', '--no-password', '--no-owner', '--no-acl', '--exit-on-error', '--single-transaction',
            '--dbname='.$target['POSTGRES_DB'], $input], stasisPostgresEnvironment($target));

        return;
    }
    $stream = fopen($input, 'rb');
    if ($stream === false) {
        throw new RuntimeException('Unable to open the dump.');
    }
    try {
        stasisCheckMysqlDump($stream);
        stasisMysqlProcess($target, ['mysql', '--batch', '--binary-mode', '--local-infile=0',
            '--database='.$target['MYSQL_DB']], [$stream, STDOUT, STDERR]);
    } finally {
        fclose($stream);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    umask(0077);
    $command = $argv[1] ?? '';
    try {
        $settings = stasisSettings();
        switch ($command) {
            case 'check':
            case 'check-empty':
                stasisCheckPhp($settings['STASIS_DB_DRIVER']);
                stasisCheckDatabase($settings, empty: $command === 'check-empty');
                echo $settings['STASIS_DB_DRIVER'], "\n";
                break;
            case 'driver':
                echo $settings['STASIS_DB_DRIVER'], "\n";
                break;
            case 'domain':
                echo $settings['STASIS_HOST'], "\n";
                break;
            case 'backup':
                stasisBackup($settings, $argv[2] ?? '');
                break;
            case 'restore':
                stasisRestore($settings, $argv[2] ?? '', $argv[3] ?? '');
                break;
            case 'console':
                stasisProcess([PHP_BINARY, 'bin/console', ...array_slice($argv, 2)], $settings);
                break;
            default:
                throw new RuntimeException('Unknown hosting command.');
        }
    } catch (Throwable) {
        fwrite(STDERR, "Hosting command failed. Check private settings, PHP 8.5, the database version, host tools and paths.\n");
        exit(1);
    }
}
