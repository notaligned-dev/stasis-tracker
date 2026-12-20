<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use App\Project\ProjectWriteLock;
use Doctrine\DBAL\Connection;

final class TaskFieldDisplayStore
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, list<string>> */
    public function read(int $projectId, int $accountId): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT view_kind, field_keys FROM project_view_field_display WHERE account_id = ? AND project_id = ?',
            [$accountId, $projectId],
        );

        return array_map(static fn (string $keys): array => json_decode($keys, true, flags: JSON_THROW_ON_ERROR), $rows);
    }

    /** @param list<string> $keys */
    public function replace(int $projectId, int $accountId, string $view, array $keys): bool
    {
        return $this->connection->transactional(function () use ($projectId, $accountId, $view, $keys): bool {
            if (!ProjectWriteLock::active($this->connection, $projectId)) {
                return false;
            }
            $upsert = Sql::isMysql($this->connection)
                ? 'AS incoming ON DUPLICATE KEY UPDATE field_keys = incoming.field_keys'
                : 'ON CONFLICT (account_id, project_id, view_kind) DO UPDATE SET field_keys = EXCLUDED.field_keys';
            $this->connection->executeStatement(<<<SQL
                INSERT INTO project_view_field_display (project_id, account_id, view_kind, field_keys)
                VALUES (?, ?, ?, ?) $upsert
                SQL, [$projectId, $accountId, $view, json_encode($keys, JSON_THROW_ON_ERROR)]);

            return true;
        });
    }
}
