<?php

declare(strict_types=1);

namespace App\Project;

use App\Database\Sql;
use Doctrine\DBAL\Connection;

final class ProjectWriteLock
{
    /** The caller holds a transaction until the project write is complete. */
    public static function active(Connection $db, int $id, bool $exclusive = false): bool
    {
        return false !== $db->fetchOne(
            'SELECT id FROM project WHERE id = ? AND archived_at IS NULL'
            .($exclusive ? Sql::writeLock($db) : ' FOR SHARE'),
            [$id],
        );
    }
}
