<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;

final class TaskCompletion
{
    public function __construct(
        private Connection $connection,
        private TaskSubtaskStore $tasks,
        private TaskCompletionStore $store,
        private TaskHistory $history,
    ) {
    }

    public function set(int $id, int $account, bool $completed): ?array
    {
        return $this->connection->transactional(function () use ($id, $account, $completed): ?array {
            // Relation edits, placements, archive, restoration, and completion share this lock.
            $this->tasks->lockStructure();
            if (!$this->tasks->lockEditableTasks([$id], $account)) {
                return null;
            }

            $previous = $this->store->completed($id);
            if ($previous === $completed) {
                return ['id' => $id, 'completed' => $completed];
            }
            if ($completed && null !== $blockers = $this->store->blockers($id, $account)) {
                return ['error' => 'completion_blocked', 'blockers' => $blockers];
            }

            $this->store->update($id, $completed);
            $this->history->record($id, $account, TaskHistoryOperation::CompletionChanged, null,
                ['completed' => $previous], ['completed' => $completed]);

            return ['id' => $id, 'completed' => $completed];
        });
    }
}

