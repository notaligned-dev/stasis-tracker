<?php

declare(strict_types=1);

namespace App\Board;

use App\Entity\User;
use Doctrine\DBAL\Connection;

final class TaskDeletion
{
    public function __construct(
        private Connection $connection,
        private TaskArchiveStore $store,
        private TaskLookup $lookup,
    ) {
    }

    public function delete(int $taskId, User $user, string $confirmation): array|string
    {
        return $this->connection->transactional(function () use ($taskId, $user, $confirmation): array|string {
            if (!$this->store->lockForDeletion($taskId, $user->getId())) {
                return 'task_not_found';
            }
            // Same lock order as placement and archive writes: task, then projects by ID.
            $this->store->lockPlacementBoards($taskId);
            $task = $this->lookup->find($user, (string) $taskId);
            if (null === $task) {
                return 'task_not_found';
            }
            if (!isset($task['deleteConfirmation']) || !hash_equals($task['deleteConfirmation'], $confirmation)) {
                return 'task_action_unavailable';
            }
            $this->store->deletePermanently($taskId);

            return ['id' => $taskId];
        });
    }
}
