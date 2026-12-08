<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;

final class TaskCommentStore
{
    // Keep permission checks and the read or insert in the same SQL statement.
    private const VISIBLE_TASK = <<<'SQL'
        WITH visible_task AS (
            SELECT placement.task_id
            FROM task_placement placement
            JOIN project ON project.id = placement.project_id
            WHERE placement.task_id = :task_id
                AND (project.owner_id = :owner_id OR EXISTS (
                    SELECT 1
                    FROM project_member member
                    WHERE member.project_id = project.id AND member.user_id = :member_id
                ))
            LIMIT 1
        )
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function list(int $taskId, int $accountId): ?array
    {
        $rows = $this->connection->fetchAllAssociative(self::VISIBLE_TASK.<<<'SQL'

            SELECT comment.id, comment.author_id, account.login, comment.created_at, comment.text, comment.source
            FROM visible_task
            LEFT JOIN task_comment comment ON comment.task_id = visible_task.task_id
            LEFT JOIN app_user account ON account.id = comment.author_id
            ORDER BY comment.created_at, comment.id
            SQL, $this->visibilityParameters($taskId, $accountId));

        if ([] === $rows) {
            return null;
        }

        return null === $rows[0]['id'] ? [] : array_map($this->commentData(...), $rows);
    }

    public function create(int $taskId, int $accountId, string $text, TaskCommentSource $source): ?array
    {
        $row = $this->connection->fetchAssociative(self::VISIBLE_TASK.<<<'SQL'
            ,
            inserted AS (
                INSERT INTO task_comment (task_id, author_id, text, source)
                SELECT task_id, :author_id, :text, :source FROM visible_task
                RETURNING id, author_id, created_at, text, source
            )
            SELECT inserted.*, account.login
            FROM inserted
            JOIN app_user account ON account.id = inserted.author_id
            SQL, $this->visibilityParameters($taskId, $accountId) + [
            'author_id' => $accountId,
            'text' => $text,
            'source' => $source->value,
        ]);

        return false === $row ? null : $this->commentData($row);
    }

    private function visibilityParameters(int $taskId, int $accountId): array
    {
        return ['task_id' => $taskId, 'owner_id' => $accountId, 'member_id' => $accountId];
    }

    private function commentData(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'author' => ['id' => (int) $row['author_id'], 'login' => $row['login']],
            'createdAt' => (new \DateTimeImmutable($row['created_at']))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.uP'),
            'text' => $row['text'],
            'source' => $row['source'],
        ];
    }
}
