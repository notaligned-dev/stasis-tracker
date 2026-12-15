<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;

final class TaskCommentStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function list(int $taskId, int $accountId): ?array
    {
        $rows = $this->connection->fetchAllAssociative(TaskVisibility::CTE.<<<'SQL'

            SELECT comment.id, comment.author_id, account.login, comment.created_at, comment.text, comment.source
            FROM visible_task
            LEFT JOIN task_comment comment ON comment.task_id = visible_task.task_id
            LEFT JOIN app_user account ON account.id = comment.author_id
            ORDER BY comment.created_at, comment.id
            SQL, TaskVisibility::parameters($taskId, $accountId));

        if ([] === $rows) {
            return null;
        }

        return null === $rows[0]['id'] ? [] : array_map($this->commentData(...), $rows);
    }

    public function create(int $taskId, int $accountId, string $text, TaskCommentSource $source): ?array
    {
        return $this->connection->transactional(function () use ($taskId, $accountId, $text, $source): ?array {
            if (!TaskVisibility::lockVisibleTaskForWrite($this->connection, $taskId, $accountId)) {
                return null;
            }

            // The first placement can remove inherited access while this writer waits for the task lock.
            $row = $this->connection->fetchAssociative(TaskVisibility::EDITABLE.<<<'SQL'
                ,
                inserted AS (
                    INSERT INTO task_comment (task_id, author_id, text, source)
                    SELECT id, :author_id, :text, :source FROM editable_task
                    RETURNING id, author_id, created_at, text, source
                )
                SELECT inserted.*, account.login
                FROM inserted
                JOIN app_user account ON account.id = inserted.author_id
                SQL, TaskVisibility::parameters($taskId, $accountId) + [
                'author_id' => $accountId,
                'text' => $text,
                'source' => $source->value,
            ]);

            return false === $row ? null : $this->commentData($row);
        });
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
