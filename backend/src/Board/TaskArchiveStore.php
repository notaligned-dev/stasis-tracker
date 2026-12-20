<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use Doctrine\DBAL\Connection;

final class TaskArchiveStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function list(int $projectId, int $accountId): ?array
    {
        $rows = $this->connection->fetchAllAssociative(TaskVisibility::PROJECTS.<<<'SQL'
            SELECT visible_projects.name AS project_name, visible_projects.code,
                   visible_projects.archived_at AS project_archived_at, archived.*
            FROM visible_projects
            LEFT JOIN LATERAL (
                SELECT task.id, task.name, task.archived_at, section.name AS section_name
                FROM task_placement placement
                JOIN task ON task.id = placement.task_id AND task.archived_at IS NOT NULL
                JOIN board_section section ON section.project_id = placement.project_id AND section.id = placement.section_id
                WHERE placement.project_id = visible_projects.id
            ) archived ON TRUE
            WHERE visible_projects.id = :project_id
            ORDER BY archived.archived_at DESC, archived.id DESC
            SQL, ['project_id' => $projectId, 'owner_id' => $accountId, 'member_id' => $accountId]);
        if ([] === $rows) {
            return null;
        }

        $tasks = [];
        foreach ($rows as $row) {
            if (null !== $row['id']) {
                $tasks[] = [
                    'id' => (int) $row['id'], 'name' => $row['name'], 'sectionName' => $row['section_name'],
                    'archivedAt' => self::archiveDate($row['archived_at']),
                ] + (null === $row['code'] ? [] : ['key' => $row['code'].'-'.$row['id']]);
            }
        }

        return ['projectName' => $rows[0]['project_name'], 'tasks' => $tasks]
            + (null === $rows[0]['project_archived_at'] ? [] : ['projectArchived' => true]);
    }

    public function lockArchiveState(int $taskId, int $accountId): string|null|false
    {
        return $this->connection->fetchOne(TaskVisibility::forTask($this->connection).<<<'SQL'
            SELECT task.archived_at FROM task JOIN visible_task ON visible_task.task_id = task.id
            SQL.Sql::writeLock($this->connection, 'task'), TaskVisibility::parameters($taskId, $accountId));
    }

    public function lockPlacementBoards(int $taskId): void
    {
        // Use the same board locks as reordering while the task lock freezes placement membership.
        $this->connection->fetchFirstColumn(
            'SELECT project.id FROM project JOIN task_placement placement ON placement.project_id = project.id
             WHERE placement.task_id = ? ORDER BY project.id'.Sql::writeLock($this->connection, 'project'), [$taskId],
        );
    }

    public function lockForDeletion(int $taskId, int $accountId): bool
    {
        return false !== $this->connection->fetchOne(TaskVisibility::forTask($this->connection).<<<'SQL'
            SELECT task.id FROM task JOIN visible_task ON visible_task.task_id = task.id FOR UPDATE OF task
            SQL, TaskVisibility::parameters($taskId, $accountId));
    }

    public function deletePermanently(int $taskId): void
    {
        // Placements, comments and field values cascade. Task history has no foreign key.
        $this->connection->delete('task', ['id' => $taskId]);
        $this->connection->delete('task_history', ['task_id' => $taskId]);
    }

    public function setArchived(int $taskId, bool $archived): void
    {
        $this->connection->executeStatement(
            $archived ? 'UPDATE task SET archived_at = '.Sql::statementTime($this->connection).' WHERE id = ?' : 'UPDATE task SET archived_at = NULL WHERE id = ?',
            [$taskId],
        );
    }

    public static function archiveDate(string $date): string
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }
}
