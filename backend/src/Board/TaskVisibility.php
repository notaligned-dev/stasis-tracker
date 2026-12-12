<?php

declare(strict_types=1);

namespace App\Board;

final class TaskVisibility
{
    // Keep permission checks and reads or writes within one database snapshot.
    public const PROJECTS = <<<'SQL'
        WITH visible_projects AS (
            SELECT project.id, project.name
            FROM project
            WHERE project.owner_id = :owner_id OR EXISTS (
                SELECT 1
                FROM project_member member
                WHERE member.project_id = project.id AND member.user_id = :member_id
            )
        )
        SQL;

    public const CTE = self::PROJECTS.<<<'SQL'
        ,
        visible_task AS (
            SELECT placement.task_id
            FROM task_placement placement
            JOIN visible_projects ON visible_projects.id = placement.project_id
            WHERE placement.task_id = :task_id
            LIMIT 1
        )
        SQL;

    public static function parameters(int $taskId, int $accountId): array
    {
        return ['task_id' => $taskId, 'owner_id' => $accountId, 'member_id' => $accountId];
    }
}
