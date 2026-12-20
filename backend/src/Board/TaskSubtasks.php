<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use Doctrine\DBAL\Connection;

final class TaskSubtasks
{
    public function __construct(
        private Connection $connection,
        private TaskSubtaskStore $store,
        private TaskHistory $history,
        private Boards $boards,
    ) {
    }

    public function create(int $parentId, int $accountId, string $name, string $description): array|string
    {
        return $this->connection->transactional(function () use ($parentId, $accountId, $name, $description): array|string {
            $this->store->lockStructure();
            $this->store->lockTasks([$parentId]);
            if (null === $this->store->editableTask($parentId, $accountId)) {
                return 'task_not_found';
            }
            if ($this->store->hasParent($parentId)) {
                return 'subtask_unavailable';
            }

            $childId = (int) Sql::insertId($this->connection,
                'INSERT INTO task (name, description) VALUES (?, ?)', [$name, $description],
            );
            $this->store->add($parentId, $childId);
            $this->history->record($childId, $accountId, TaskHistoryOperation::SubtaskCreated, null, null,
                ['name' => $name, 'description' => $description]);
            $this->recordLink($parentId, $childId, $accountId, TaskHistoryOperation::SubtaskLinked);

            return ['id' => $childId, 'name' => $name, 'description' => $description, 'placements' => []];
        });
    }

    public function link(int $parentId, int $childId, int $accountId): array|string
    {
        return $this->connection->transactional(function () use ($parentId, $childId, $accountId): array|string {
            $this->store->lockStructure();
            $this->store->lockTasks([$parentId, $childId]);
            if (null === $this->store->editableTask($parentId, $accountId) || null === $this->store->editableTask($childId, $accountId)) {
                return 'task_not_found';
            }
            if ($parentId === $childId || $this->store->hasParent($parentId) || $this->store->hasParent($childId)
                || $this->store->hasChildren($childId)) {
                return 'subtask_unavailable';
            }
            $this->store->add($parentId, $childId);
            $this->recordLink($parentId, $childId, $accountId, TaskHistoryOperation::SubtaskLinked);

            return ['id' => $childId];
        });
    }

    public function detach(int $parentId, int $childId, int $accountId, ?int $projectId, ?int $sectionId): array|string
    {
        return $this->connection->transactional(function () use ($parentId, $childId, $accountId, $projectId, $sectionId): array|string {
            $this->store->lockStructure();
            $this->store->lockTasks([$parentId, $childId]);
            $task = $this->store->editableTask($childId, $accountId);
            if (null === $this->store->editableTask($parentId, $accountId) || null === $task
                || !$this->store->isLinked($parentId, $childId)) {
                return 'task_not_found';
            }
            if ([] === TaskVisibility::placementAccess($this->connection, $childId, $accountId)) {
                if (null === $projectId || null === $sectionId) {
                    return 'subtask_placement_required';
                }
                $placement = $this->boards->addPlacement($task, $projectId, $sectionId, $accountId);
                if (is_string($placement)) {
                    return $placement;
                }
            } elseif (null !== $projectId) {
                return 'subtask_unavailable';
            }

            $this->store->remove($parentId, $childId);
            $this->recordLink($parentId, $childId, $accountId, TaskHistoryOperation::SubtaskUnlinked);

            return ['id' => $childId];
        });
    }

    public function place(int $childId, int $accountId, int $projectId, int $sectionId): array|string
    {
        return $this->connection->transactional(function () use ($childId, $accountId, $projectId, $sectionId): array|string {
            $this->store->lockStructure();
            $this->store->lockTasks([$childId]);
            $task = $this->store->editableTask($childId, $accountId);
            if (null === $task) {
                return 'task_not_found';
            }
            if ([] !== TaskVisibility::placementAccess($this->connection, $childId, $accountId) || !$this->store->hasParent($childId)) {
                return 'subtask_unavailable';
            }

            return $this->boards->addPlacement($task, $projectId, $sectionId, $accountId);
        });
    }

    public function edit(int $taskId, int $accountId, ?string $name, ?string $description): array|string
    {
        return $this->connection->transactional(function () use ($taskId, $accountId, $name, $description): array|string {
            $this->store->lockStructure();
            if (!$this->store->lockEditableTasks([$taskId], $accountId)) {
                return 'task_not_found';
            }
            $task = $this->store->editableTask($taskId, $accountId);

            return null === $task ? 'task_not_found' : $this->boards->saveTask($task, $name, $description, $accountId);
        });
    }

    public function candidates(int $parentId, int $accountId, string $query): ?array
    {
        if (null === $this->store->editableTask($parentId, $accountId)) {
            return null;
        }
        if ('' === $query) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => $row['name'],
            'placement' => TaskLookup::placement($row, (int) $row['id']),
        ], $this->store->candidates($parentId, $accountId, $query));
    }

    private function recordLink(int $parentId, int $childId, int $accountId, TaskHistoryOperation $operation): void
    {
        $this->history->record($parentId, $accountId, $operation, null, null, null, $childId);
    }
}
