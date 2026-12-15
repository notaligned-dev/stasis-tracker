<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;

final class TaskVisibility
{
    // Keep permission checks and reads or writes within one database snapshot.
    public const PROJECTS = <<<'SQL'
        WITH visible_projects AS (
            SELECT project.id, project.name, project.code
            FROM project
            WHERE project.owner_id = :owner_id OR EXISTS (
                SELECT 1
                FROM project_member member
                WHERE member.project_id = project.id AND member.user_id = :member_id
            )
        )
        SQL;

    public const ACCESS = self::PROJECTS.<<<'SQL'
        ,
        visible_placements AS NOT MATERIALIZED (
            SELECT placement.task_id, placement.project_id, placement.section_id, placement.position,
                   visible_projects.name AS project_name, visible_projects.code
            FROM task_placement placement
            JOIN visible_projects ON visible_projects.id = placement.project_id
        ),
        visible_tasks AS NOT MATERIALIZED (
            SELECT DISTINCT task_id FROM visible_placements
            UNION
            SELECT link.child_id
            FROM task_subtask link
            WHERE EXISTS (SELECT 1 FROM visible_placements WHERE task_id = link.parent_id)
              AND NOT EXISTS (SELECT 1 FROM task_placement WHERE task_id = link.child_id)
        )
        SQL;

    public const CTE = self::ACCESS.<<<'SQL'
        , visible_task AS (
            SELECT task_id FROM visible_tasks WHERE task_id = :task_id
        )
        SQL;

    public static function parameters(int $taskId, int $accountId): array
    {
        return ['task_id' => $taskId, 'owner_id' => $accountId, 'member_id' => $accountId];
    }

    public const EDITABLE = self::CTE.<<<'SQL'
        , editable_task AS (
            SELECT task.id FROM task JOIN visible_task ON visible_task.task_id = task.id
            WHERE task.archived_at IS NULL
        )
        SQL;

    /** The caller must recheck write access in a new statement after obtaining this lock. */
    public static function lockVisibleTaskForWrite(Connection $connection, int $taskId, int $accountId): bool
    {
        return false !== $connection->fetchOne(self::CTE.<<<'SQL'
            SELECT task.id FROM task JOIN visible_task ON visible_task.task_id = task.id
            WHERE task.archived_at IS NULL FOR NO KEY UPDATE OF task
            SQL, self::parameters($taskId, $accountId));
    }

    /** @return array<int, bool> Project IDs and access, for internal permission decisions. */
    public static function placementAccess(Connection $connection, int $taskId, int $accountId): array
    {
        return array_map(static fn ($allowed): bool => (bool) $allowed, $connection->fetchAllKeyValue(self::PROJECTS.<<<'SQL'
            SELECT placement.project_id, CAST(visible_projects.id IS NOT NULL AS int)
            FROM task_placement placement LEFT JOIN visible_projects ON visible_projects.id = placement.project_id
            WHERE placement.task_id = :task_id ORDER BY placement.project_id
            SQL, self::parameters($taskId, $accountId)));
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
