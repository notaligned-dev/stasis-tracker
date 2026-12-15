<?php

namespace App\Board;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final class TaskHistory
{
    public function __construct(private Connection $connection)
    {
    }

    public function record(
        int $taskId,
        int $authorId,
        TaskHistoryOperation $operation,
        ?int $projectId,
        ?array $oldValues,
        ?array $newValues,
        ?int $relatedTaskId = null,
    ): void {
        $this->connection->insert('task_history', [
            'task_id' => $taskId,
            'author_id' => $authorId,
            'operation' => $operation->value,
            'project_id' => $projectId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'related_task_id' => $relatedTaskId,
        ], ['old_values' => Types::JSON, 'new_values' => Types::JSON]);
    }
}
