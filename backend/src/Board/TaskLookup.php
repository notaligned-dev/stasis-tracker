<?php

namespace App\Board;

use App\Entity\Project;
use App\Entity\User;

final class TaskLookup
{
    public function __construct(private Boards $boards, private TaskSubtaskStore $subtasks)
    {
    }

    public function find(User $user, string $reference): ?array
    {
        $codeLength = Project::CODE_MAX_LENGTH - 1;
        if (1 !== preg_match('/\A(?:([A-Z][A-Z0-9]{0,'.$codeLength.'})-)?([1-9][0-9]*)\z/i', $reference, $parts)) {
            return null;
        }
        $taskId = filter_var($parts[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if (false === $taskId) {
            return null;
        }

        $rows = $this->boards->findTaskPlacements($taskId, $user->getId());
        if ([] === $rows) {
            return null;
        }

        $requestedCode = strtoupper($parts[1]);
        $matches = '' === $requestedCode;
        $placements = [];
        foreach ($rows as $row) {
            if (null === $row['project_id']) {
                continue;
            }
            $placements[] = self::placement($row, $taskId);
            $matches = $matches || $requestedCode === $row['code'];
        }

        if (!$matches) {
            return null;
        }
        $task = [
            'id' => $taskId,
            'name' => $rows[0]['name'],
            'description' => $rows[0]['description'],
            'placements' => $placements,
        ] + ($rows[0]['completed'] ? ['completed' => true] : []);
        if ($rows[0]['project_read_only']) {
            $task['readOnly'] = true;
        }
        if (null !== $rows[0]['archived_at']) {
            $task['archivedAt'] = TaskArchiveStore::archiveDate($rows[0]['archived_at']);
        }
        if (null !== $rows[0]['deletion_archive_event']) {
            $internal = array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name']],
                $this->subtasks->internalChildren($taskId));
            if ($internal) {
                $task['deleteSubtasks'] = $internal;
            }
            // The archive event changes even when restoration and re-archiving have the same timestamp.
            $task['deleteConfirmation'] = hash('sha256', json_encode([
                $user->getId(),
                $taskId,
                $task['archivedAt'],
                (string) $rows[0]['deletion_archive_event'],
                $internal,
                array_map(static fn (array $placement): array => [
                    $placement['projectId'], $placement['sectionId'], $placement['position'],
                ], $placements),
            ], JSON_THROW_ON_ERROR));
        }

        return $task + ($this->subtasks->visibleLinks([$taskId], $user->getId())[$taskId] ?? []);
    }

    public static function placement(array $row, int $taskId): array
    {
        return [
            'projectId' => (int) $row['project_id'],
            'projectName' => $row['project_name'],
            'sectionId' => (int) $row['section_id'],
            'sectionName' => $row['section_name'],
            'position' => (int) $row['position'],
        ] + (null === $row['code'] ? [] : ['key' => $row['code'].'-'.$taskId])
            + (null === ($row['project_archived_at'] ?? null) ? [] : ['projectArchived' => true]);
    }
}
