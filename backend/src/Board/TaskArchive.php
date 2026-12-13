<?php

declare(strict_types=1);

namespace App\Board;

use App\Entity\User;
use Doctrine\DBAL\Connection;

final class TaskArchive
{
    public function __construct(
        private Connection $connection,
        private TaskArchiveStore $store,
        private TaskLookup $lookup,
        private TaskHistory $history,
    ) {
    }

    public function prepare(int $projectId, int $taskId, User $user, bool $unplace): array|string
    {
        $access = TaskVisibility::placementAccess($this->connection, $taskId, $user->getId());
        $task = $this->lookup->find($user, (string) $taskId);
        if (null === $task || isset($task['archivedAt']) || !($access[$projectId] ?? false)) {
            return 'task_not_found';
        }
        $visible = array_filter($access);
        if (array_keys($visible) !== array_column($task['placements'], 'projectId')) {
            return 'task_action_unavailable';
        }
        $action = $unplace ? TaskVisibility::removalAction($projectId, $access)
            : ($visible === $access ? 'archive' : 'task_action_unavailable');

        return match ($action) {
            'archive_required' => ['action' => 'archive-last', 'placements' => $task['placements']],
            'archive', 'unplace' => ['action' => $action, 'placements' => $task['placements']],
            default => $action,
        };
    }

    public function change(int $taskId, int $accountId, bool $archived, ?array $expectedProjectIds): array|string
    {
        return $this->connection->transactional(function () use ($taskId, $accountId, $archived, $expectedProjectIds): array|string {
            $previous = $this->store->lockArchiveState($taskId, $accountId);
            if (false === $previous) {
                return 'task_not_found';
            }
            $access = TaskVisibility::placementAccess($this->connection, $taskId, $accountId);
            $visible = array_filter($access);
            if ([] === $visible) {
                return 'task_not_found';
            }
            if ($access !== $visible || (null !== $expectedProjectIds && $expectedProjectIds !== array_keys($access))) {
                return 'task_action_unavailable';
            }
            if ($archived !== (null !== $previous)) {
                $this->store->lockPlacementBoards($taskId);
                // Membership can change while a concurrent board operation holds a lock.
                if ($access !== TaskVisibility::placementAccess($this->connection, $taskId, $accountId)) {
                    return 'task_action_unavailable';
                }
                $this->store->setArchived($taskId, $archived);
                $this->history->record($taskId, $accountId, $archived ? TaskHistoryOperation::Archived : TaskHistoryOperation::Restored,
                    null, null, null);
            }

            return ['id' => $taskId];
        });
    }
}
