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
        private TaskSubtaskStore $subtasks,
    ) {
    }

    public function delete(int $taskId, User $user, string $confirmation): array|string
    {
        return $this->connection->transactional(function () use ($taskId, $user, $confirmation): array|string {
            $this->subtasks->lockStructure();
            if (!$this->store->lockForDeletion($taskId, $user->getId())) {
                return 'task_not_found';
            }
            $children = array_map('intval', array_column($this->subtasks->internalChildren($taskId), 'id'));
            $this->subtasks->lockTasks($children);
            // Same lock order as placement and archive writes: task, then projects by ID.
            $this->store->lockPlacementBoards($taskId);
            $task = $this->lookup->find($user, (string) $taskId);
            if (null === $task) {
                return 'task_not_found';
            }
            if (!isset($task['deleteConfirmation']) || !hash_equals($task['deleteConfirmation'], $confirmation)) {
                return 'task_action_unavailable';
            }
            foreach ([...$children, $taskId] as $id) {
                $this->store->deletePermanently($id);
            }

            return ['id' => $taskId];
        });
    }
}
