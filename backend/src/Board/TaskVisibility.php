<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use Doctrine\DBAL\Connection;

final class TaskVisibility
{
    // Keep permission checks and reads or writes within one database snapshot.
    public const PROJECTS = <<<'SQL'
        WITH visible_projects AS (
            SELECT project.id, project.name, project.code, project.archived_at
            FROM project
            WHERE project.owner_id = :owner_id OR EXISTS (
                SELECT 1
                FROM project_member membership
                WHERE membership.project_id = project.id AND membership.user_id = :member_id
            )
        )
        SQL;

    private const ACCESS = <<<'SQL'
        ,
        visible_placements AS %1$s(
            SELECT placement.task_id, placement.project_id, placement.section_id, placement.position,
                   visible_projects.name AS project_name, visible_projects.code,
                   visible_projects.archived_at AS project_archived_at
            FROM task_placement placement
            JOIN visible_projects ON visible_projects.id = placement.project_id
        ),
        visible_tasks AS %1$s(
            SELECT DISTINCT task_id FROM visible_placements
            UNION
            SELECT link.child_id
            FROM task_subtask link
            WHERE EXISTS (SELECT 1 FROM visible_placements WHERE task_id = link.parent_id)
              AND NOT EXISTS (SELECT 1 FROM task_placement WHERE task_id = link.child_id)
        ),
        active_visible_tasks AS %1$s(
            SELECT DISTINCT task_id FROM visible_placements WHERE project_archived_at IS NULL
            UNION
            SELECT link.child_id FROM task_subtask link
            WHERE EXISTS (
                SELECT 1 FROM visible_placements WHERE task_id = link.parent_id AND project_archived_at IS NULL
            ) AND NOT EXISTS (SELECT 1 FROM task_placement WHERE task_id = link.child_id)
        )
        SQL;

    private const TASK = <<<'SQL'
        , visible_task AS (
            SELECT task_id FROM visible_tasks WHERE task_id = :task_id
        ),
        active_visible_task AS (
            SELECT task_id FROM active_visible_tasks WHERE task_id = :task_id
        )
        SQL;

    private const EDITABLE = <<<'SQL'
        , editable_task AS (
            SELECT task.id FROM task JOIN active_visible_task ON active_visible_task.task_id = task.id
            WHERE task.archived_at IS NULL
        )
        SQL;

    public static function access(Connection $db): string
    {
        $hint = Sql::isMysql($db) ? '' : 'NOT MATERIALIZED ';

        return self::PROJECTS.sprintf(self::ACCESS, $hint);
    }

    public static function forTask(Connection $db): string
    {
        return self::access($db).self::TASK;
    }

    public static function editable(Connection $db): string
    {
        return self::forTask($db).self::EDITABLE;
    }

    public static function parameters(int $taskId, int $accountId): array
    {
        return ['task_id' => $taskId, 'owner_id' => $accountId, 'member_id' => $accountId];
    }

    /** The caller must recheck write access in a new statement after obtaining this lock. */
    public static function lockVisibleTaskForWrite(Connection $connection, int $taskId, int $accountId): bool
    {
        if (false === $connection->fetchOne(self::forTask($connection).<<<'SQL'
            SELECT task.id FROM task JOIN visible_task ON visible_task.task_id = task.id
            WHERE task.archived_at IS NULL
            SQL.Sql::writeLock($connection, 'task'), self::parameters($taskId, $accountId))) {
            return false;
        }
        $connection->fetchFirstColumn(<<<'SQL'
            SELECT project.id FROM project
            WHERE EXISTS (
                SELECT 1 FROM task_placement p
                WHERE p.project_id = project.id AND p.task_id IN (
                    SELECT :task_id UNION SELECT parent_id FROM task_subtask WHERE child_id = :task_id
                )
            ) ORDER BY project.id FOR SHARE
            SQL, ['task_id' => $taskId]);

        return false !== $connection->fetchOne(self::editable($connection).' SELECT id FROM editable_task',
            self::parameters($taskId, $accountId));
    }

    /** @return array<int, bool> Project IDs and access, for internal permission decisions. */
    public static function placementAccess(Connection $connection, int $taskId, int $accountId, bool $activeOnly = false): array
    {
        return array_map(static fn ($allowed): bool => (bool) $allowed, $connection->fetchAllKeyValue(self::PROJECTS.<<<'SQL'
            SELECT placement.project_id,
                   visible_projects.id IS NOT NULL AND (:active_only = 0 OR visible_projects.archived_at IS NULL)
            FROM task_placement placement LEFT JOIN visible_projects ON visible_projects.id = placement.project_id
            WHERE placement.task_id = :task_id ORDER BY placement.project_id
            SQL, self::parameters($taskId, $accountId) + ['active_only' => (int) $activeOnly]));
    }

    /** @param array<int, bool> $access */
    public static function removalAction(int $projectId, array $access): string
    {
        if (!($access[$projectId] ?? false)) {
            return 'task_not_found';
        }
        if (1 === count($access)) {
            return 'archive_required';
        }
        unset($access[$projectId]);

        return in_array(true, $access, true) ? 'unplace' : 'task_action_unavailable';
    }
}
