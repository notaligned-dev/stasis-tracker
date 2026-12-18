<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class TaskHistoryReader
{
    public function __construct(private Connection $connection)
    {
    }

    /** @param array{createdAt: string, rank: int}|null $before */
    public function list(int $taskId, int $accountId, int $limit, ?array $before): ?array
    {
        $mysql = Sql::isMysql($this->connection);
        $hint = $mysql ? '' : 'NOT MATERIALIZED ';
        $timeType = $mysql ? 'DATETIME(6)' : 'timestamptz';
        $beforeTime = $mysql && null !== $before
            ? (new \DateTimeImmutable($before['createdAt']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')
            : ($before['createdAt'] ?? null);
        $boundary = null === $before ? '' : <<<SQL
            AND (event.created_at, event.id) < (
                SELECT tied.created_at, tied.id
                FROM visible_events tied
                WHERE tied.created_at = CAST(:before_time AS $timeType)
                ORDER BY tied.id
                LIMIT 1 OFFSET :before_offset
            )
            SQL;

        $fieldType = $mysql ? "JSON_UNQUOTE(JSON_EXTRACT(event.new_values, '$.field.type')) COLLATE utf8mb4_0900_bin" : "event.new_values->'field'->>'type'";
        $fieldProject = $mysql ? "CAST(JSON_UNQUOTE(JSON_EXTRACT(event.new_values, '$.fieldProjectId')) AS SIGNED)" : "CAST(event.new_values->>'fieldProjectId' AS int)";
        $oldSection = $mysql ? "CAST(JSON_UNQUOTE(JSON_EXTRACT(event.old_values, '$.sectionId')) AS SIGNED)" : "CAST(event.old_values->>'sectionId' AS int)";
        $newSection = $mysql ? "CAST(JSON_UNQUOTE(JSON_EXTRACT(event.new_values, '$.sectionId')) AS SIGNED)" : "CAST(event.new_values->>'sectionId' AS int)";

        $rows = $this->connection->fetchAllAssociative(TaskVisibility::forTask($this->connection).<<<SQL
            ,
            visible_events AS {$hint}(
                SELECT event.id, event.created_at
                FROM visible_task
                JOIN task_history event ON event.task_id = visible_task.task_id
                WHERE (event.project_id IS NULL OR event.project_id IN (SELECT id FROM visible_projects))
                  AND (COALESCE($fieldType, '') <> 'member'
                       OR $fieldProject IN (SELECT id FROM visible_projects))
                  AND (event.related_task_id IS NULL OR event.related_task_id IN (SELECT task_id FROM visible_tasks))
            )
            SELECT event.id, event.operation, event.author_id, account.login, event.created_at,
                project.id AS project_id, project.name AS project_name, event.old_values, event.new_values,
                related.id AS related_task_id, related.name AS related_task_name,
                old_section.name AS old_section_name, new_section.name AS new_section_name,
                CASE WHEN page.ordinal = :cursor_ordinal THEN (
                    SELECT count(*) FROM visible_events tied
                    WHERE tied.created_at = event.created_at AND tied.id <= event.id
                ) END AS cursor_rank
            FROM visible_task
            LEFT JOIN LATERAL (
                SELECT event.id, row_number() OVER (ORDER BY event.created_at DESC, event.id DESC) AS ordinal
                FROM visible_events event
                WHERE TRUE
                    $boundary
                ORDER BY event.created_at DESC, event.id DESC
                LIMIT :event_limit
            ) page ON TRUE
            LEFT JOIN task_history event ON event.id = page.id
            LEFT JOIN task related ON related.id = event.related_task_id
            LEFT JOIN app_user account ON account.id = event.author_id
            LEFT JOIN visible_projects project ON project.id = event.project_id
            LEFT JOIN board_section old_section ON old_section.project_id = project.id
                AND old_section.id = $oldSection
            LEFT JOIN board_section new_section ON new_section.project_id = project.id
                AND new_section.id = $newSection
            ORDER BY event.created_at DESC, event.id DESC
            SQL, TaskVisibility::parameters($taskId, $accountId) + [
                'event_limit' => $limit,
                'cursor_ordinal' => $limit - 1,
            ] + (null === $before ? [] : ['before_time' => $beforeTime, 'before_offset' => $before['rank'] - 1]),
            ['event_limit' => ParameterType::INTEGER, 'cursor_ordinal' => ParameterType::INTEGER, 'before_offset' => ParameterType::INTEGER]);

        if ([] === $rows) {
            return null;
        }

        return null === $rows[0]['id'] ? [] : $rows;
    }
}
