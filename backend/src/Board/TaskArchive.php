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
        private TaskSubtaskStore $subtasks,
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
        $active = TaskVisibility::placementAccess($this->connection, $taskId, $user->getId(), activeOnly: true);
        $action = !($active[$projectId] ?? false) ? 'task_not_found'
            : ($unplace ? TaskVisibility::removalAction($projectId, $access)
                : ($active === $access && $visible === $access ? 'archive' : 'task_action_unavailable'));

        return match ($action) {
            'archive_required' => ['action' => 'archive-last', 'placements' => $task['placements']],
            'archive', 'unplace' => ['action' => $action, 'placements' => $task['placements']],
            default => $action,
        };
    }

    public function change(int $taskId, int $accountId, bool $archived, ?array $expectedProjectIds): array|string
    {
        return $this->connection->transactional(function () use ($taskId, $accountId, $archived, $expectedProjectIds): array|string {
            $this->subtasks->lockStructure();
            $previous = $this->store->lockArchiveState($taskId, $accountId);
            if (false === $previous) {
                return 'task_not_found';
            }
            $access = TaskVisibility::placementAccess($this->connection, $taskId, $accountId);
            if ([] === $access) {
                return 'task_action_unavailable';
            }
            $visible = array_filter($access);
            if ([] === $visible) {
                return 'task_not_found';
            }
            if ($access !== $visible || (null !== $expectedProjectIds && $expectedProjectIds !== array_keys($access))) {
                return 'task_action_unavailable';
            }
            $children = array_map('intval', array_column($this->subtasks->internalChildren($taskId), 'id'));
            $this->subtasks->lockTasks($children);
            $this->store->lockPlacementBoards($taskId);
            if ($access !== TaskVisibility::placementAccess($this->connection, $taskId, $accountId, activeOnly: true)) {
                return 'task_action_unavailable';
            }
            if ($archived !== (null !== $previous)) {
                foreach ([$taskId, ...$children] as $id) {
                    $this->store->setArchived($id, $archived);
                    $this->history->record($id, $accountId, $archived ? TaskHistoryOperation::Archived : TaskHistoryOperation::Restored,
                        null, null, null);
                }
            }

            return ['id' => $taskId];
        });
    }
}
