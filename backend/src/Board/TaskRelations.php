<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;

final class TaskRelations
{
    public function __construct(private Connection $db, private TaskRelationStore $store, private TaskHistory $history)
    {
    }

    public function list(int $taskId, int $accountId): ?array
    {
        return $this->store->list($taskId, $accountId);
    }

    public function candidates(int $taskId, int $accountId, string $query): ?array
    {
        $numericReference = 1 === preg_match('/\A(?:ID\s+)?([0-9]+)\z/i', $query, $parts)
            ? ltrim($parts[1], '0')
            : '';

        return $this->store->candidates($taskId, $accountId, $query, $numericReference);
    }


    public function add(int $taskId, int $targetId, TaskRelationType $type, int $accountId): array|string
    {
        return $this->db->transactional(function () use ($taskId, $targetId, $type, $accountId): array|string {
            $this->store->lockStructure();
            if (!$this->store->lockEditablePair($taskId, $targetId, $accountId)) {
                return 'task_not_found';
            }
            if ($taskId === $targetId || match ($type) {
                TaskRelationType::Blocks => $this->store->wouldCycle($taskId, $targetId),
                TaskRelationType::WaitsFor => $this->store->wouldCycle($targetId, $taskId),
                TaskRelationType::Related => false,
            }) {
                return 'relation_unavailable';
            }
            $id = $this->store->add($taskId, $targetId, $type);
            if (null === $id) {
                return 'relation_unavailable';
            }
            $this->record($taskId, $targetId, $type, $accountId, TaskHistoryOperation::RelationAdded);

            foreach ($this->store->list($taskId, $accountId) ?? [] as $relation) {
                if ($relation['id'] === $id) {
                    return $relation;
                }
            }

            throw new \LogicException('New relationship is missing in its transaction.');
        });
    }

    public function remove(int $taskId, string $id, int $accountId): array|string
    {
        return $this->db->transactional(function () use ($taskId, $id, $accountId): array|string {
            $this->store->lockStructure();
            $end = $this->store->otherEnd($taskId, $id);
            if (null === $end || !$this->store->lockEditablePair($taskId, $end['taskId'], $accountId)) {
                return 'task_not_found';
            }
            $this->store->remove($id);
            $this->record($taskId, $end['taskId'], $end['type'], $accountId, TaskHistoryOperation::RelationRemoved);

            return ['id' => $id];
        });
    }

    private function record(int $taskId, int $targetId, TaskRelationType $type, int $accountId, TaskHistoryOperation $operation): void
    {
        $this->recordEnd($taskId, $targetId, $type, $accountId, $operation);
        $this->recordEnd($targetId, $taskId, $type->reverse(), $accountId, $operation);
    }

    private function recordEnd(int $taskId, int $targetId, TaskRelationType $type, int $accountId, TaskHistoryOperation $operation): void
    {
        $data = ['relationType' => $type->value];
        $added = TaskHistoryOperation::RelationAdded === $operation;
        $this->history->record($taskId, $accountId, $operation, null, $added ? null : $data, $added ? $data : null, $targetId);
    }
}
