<?php

declare(strict_types=1);

namespace App\Tests;

use App\Database\Sql;
use Doctrine\DBAL\Connection;

final class TestDatabase
{
    /** @return array{string, string} */
    public static function identity(Connection $db): array
    {
        return $db->fetchNumeric(Sql::isMysql($db)
            ? "SELECT DATABASE(), SUBSTRING_INDEX(CURRENT_USER(), '@', 1)"
            : 'SELECT current_database(), current_user');
    }

    public static function connectionId(Connection $db): int
    {
        return (int) $db->fetchOne(Sql::isMysql($db) ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()');
    }

    public static function setWorkerTimeout(Connection $db, int $seconds = 10): void
    {
        $db->executeStatement(Sql::isMysql($db) ? "SET innodb_lock_wait_timeout = $seconds" : "SET statement_timeout = '{$seconds}s'");
    }

    public static function blocks(Connection $db, int $writer, int $worker): bool
    {
        $sql = Sql::isMysql($db) ? <<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM performance_schema.data_lock_waits wait
                JOIN performance_schema.threads blocker ON blocker.thread_id = wait.blocking_thread_id
                JOIN performance_schema.threads blocked ON blocked.thread_id = wait.requesting_thread_id
                WHERE blocker.processlist_id = ? AND blocked.processlist_id = ?
            )
            SQL : 'SELECT CAST(? AS int) = ANY(pg_blocking_pids(?))';

        return (bool) $db->fetchOne($sql, [$writer, $worker]);
    }
}
