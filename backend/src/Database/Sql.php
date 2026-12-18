<?php

declare(strict_types=1);

namespace App\Database;

use Doctrine\DBAL\Connection;

final class Sql
{
    public static function isMysql(Connection $db): bool
    {
        return 'pdo_mysql' === $db->getParams()['driver'];
    }

    public static function writeLock(Connection $db, ?string $table = null): string
    {
        return (self::isMysql($db) ? ' FOR UPDATE' : ' FOR NO KEY UPDATE').(null === $table ? '' : ' OF '.$table);
    }

    public static function statementTime(Connection $db): string
    {
        return self::isMysql($db) ? 'CURRENT_TIMESTAMP(6)' : 'statement_timestamp()';
    }

    public static function insertSelect(Connection $db, string $into, string $cte, string $select): string
    {
        return self::isMysql($db) ? "$into\n$cte\n$select" : "$cte\n$into\n$select";
    }

    public static function insertId(Connection $db, string $sql, array $parameters, array $types = []): int|string|false
    {
        if (self::isMysql($db)) {
            return 0 === $db->executeStatement($sql, $parameters, $types) ? false : $db->lastInsertId();
        }

        return $db->fetchOne($sql.' RETURNING id', $parameters, $types);
    }
}
