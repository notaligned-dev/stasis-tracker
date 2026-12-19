<?php

declare(strict_types=1);

namespace Stasis\Installer;

use PDO;
use PDOException;
use RuntimeException;

final class SetupProblem extends RuntimeException
{
}

final class Database
{
    /** @return array<string, string> */
    public static function settings(#[\SensitiveParameter] array $input): array
    {
        $driver = $input['driver'];
        $prefix = self::prefix($driver);
        $host = strtolower(trim($input['host']));
        $port = trim($input['port']) ?: ($driver === 'pgsql' ? '5432' : '3306');

        if (State::domain($host) === null && filter_var($host, FILTER_VALIDATE_IP) === false) {
            throw new SetupProblem('Укажите имя или IP-адрес сервера базы из панели хостинга.');
        }
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new SetupProblem('Укажите порт базы от 1 до 65535.');
        }
        if (!preg_match('/\A[\p{L}\p{N}_.-]{1,63}\z/u', $input['database']) || '' === $input['username']
            || '' === $input['password'] || preg_match('/[\x00-\x1f\x7f]/', $input['username'].$input['password'])) {
            throw new SetupProblem('Проверьте имя базы, имя пользователя и пароль из панели хостинга.');
        }
        if (!extension_loaded('pdo_'.$driver)) {
            throw new SetupProblem('Включите расширение PDO для выбранной базы в настройках PHP.');
        }

        return [
            'STASIS_DB_DRIVER' => $driver,
            $prefix.'HOST' => $host === 'localhost' ? '127.0.0.1' : $host,
            $prefix.'PORT' => (string) (int) $port,
            $prefix.'DB' => $input['database'],
            $prefix.'USER' => $input['username'],
            $prefix.'PASSWORD' => $input['password'],
        ];
    }

    private static function prefix(string $driver): string
    {
        return match ($driver) {
            'pgsql' => 'POSTGRES_',
            'mysql' => 'MYSQL_',
            default => throw new SetupProblem('Выберите MySQL 8.4 или PostgreSQL 17.'),
        };
    }

    /** @return array{PDO, string} */
    public static function connect(#[\SensitiveParameter] array $settings, bool $lock = false): array
    {
        $driver = $settings['STASIS_DB_DRIVER'];
        $prefix = self::prefix($driver);
        $name = $settings[$prefix.'DB'];
        $dsn = sprintf('%s:host=%s;port=%s;dbname=%s', $driver, $settings[$prefix.'HOST'], $settings[$prefix.'PORT'], $name);
        try {
            $db = new PDO($dsn.($driver === 'mysql' ? ';charset=utf8mb4' : ''),
                $settings[$prefix.'USER'], $settings[$prefix.'PASSWORD'], [PDO::ATTR_TIMEOUT => 5]);
        } catch (PDOException) {
            throw new SetupProblem('Подключение не удалось. Сверьте адрес, порт, имя базы, пользователя, пароль и разрешённые подключения в панели.');
        }

        $version = (string) $db->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!preg_match($driver === 'pgsql' ? '/\A(17(?:\.\d+)?)(?:\s|$)/' : '/\A(8\.4\.\d+)(?:[-+\s]|$)/', $version, $match)) {
            throw new SetupProblem('Версия подключённой базы не подходит. Выберите MySQL 8.4 или PostgreSQL 17.');
        }
        if ($driver === 'mysql') {
            if ($db->query('SELECT DATABASE()')->fetchColumn() !== $name
                || $db->query('SELECT @@character_set_database')->fetchColumn() !== 'utf8mb4'
                || strcasecmp((string) $db->query('SELECT @@default_storage_engine')->fetchColumn(), 'InnoDB') !== 0) {
                throw new SetupProblem('Проверьте имя базы, кодировку utf8mb4 и используемый движок InnoDB.');
            }
            if ($lock) {
                $query = $db->prepare('SELECT GET_LOCK(?, 0)');
                $query->execute(['stasis-install-'.substr(hash('sha256', $name), 0, 40)]);
                if ((int) $query->fetchColumn() !== 1) {
                    throw new SetupProblem('Другая установка уже работает с этой базой. Повторите после её завершения.');
                }
            }
            $occupied = $db->query(
                'SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE())
                     OR EXISTS (SELECT 1 FROM information_schema.routines WHERE routine_schema = DATABASE())
                     OR EXISTS (SELECT 1 FROM information_schema.events WHERE event_schema = DATABASE())',
            )->fetchColumn();
        } else {
            if ($db->query('SELECT current_database()')->fetchColumn() !== $name
                || !(bool) $db->query("SELECT current_schema() = 'public'
                    AND has_schema_privilege('public', 'USAGE') AND has_schema_privilege('public', 'CREATE')")->fetchColumn()) {
                throw new SetupProblem('Проверьте имя базы и права USAGE и CREATE в схеме public.');
            }
            if ($lock && !$db->query('SELECT pg_try_advisory_lock(1937006963, 132)')->fetchColumn()) {
                throw new SetupProblem('Другая установка уже работает с этой базой. Повторите после её завершения.');
            }
            $occupied = $db->query(
                "SELECT EXISTS (SELECT 1 FROM pg_namespace
                    WHERE nspname NOT IN ('public', 'information_schema') AND nspname NOT LIKE 'pg_%')
                    OR EXISTS (SELECT 1 FROM pg_class WHERE relnamespace = 'public'::regnamespace)
                    OR EXISTS (SELECT 1 FROM pg_proc WHERE pronamespace = 'public'::regnamespace)
                    OR EXISTS (SELECT 1 FROM pg_type WHERE typnamespace = 'public'::regnamespace)
                    OR EXISTS (SELECT 1 FROM pg_extension WHERE extname <> 'plpgsql')",
            )->fetchColumn();
        }
        if ($occupied) {
            throw new SetupProblem('В базе уже есть объекты. Создайте другую пустую базу в панели хостинга и укажите её параметры.');
        }

        return [$db, $match[1]];
    }

    public static function versionKey(string $driver): string
    {
        return self::prefix($driver).'SERVER_VERSION';
    }
}
