<?php

namespace App\Board;

use App\Entity\Project;
use App\Entity\User;

final class TaskLookup
{
    public function __construct(private Boards $boards)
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

        $placements = [];
        $requestedCode = strtoupper($parts[1]);
        $matches = '' === $requestedCode;
        foreach ($rows as $row) {
            $placement = [
                'projectId' => (int) $row['project_id'],
                'projectName' => $row['project_name'],
                'sectionId' => (int) $row['section_id'],
                'sectionName' => $row['section_name'],
                'position' => (int) $row['position'],
            ];
            if (null !== $row['code']) {
                $placement['key'] = $row['code'].'-'.$taskId;
                $matches = $matches || $requestedCode === $row['code'];
            }
            $placements[] = $placement;
        }

        if (!$matches) {
            return null;
        }
        $task = [
            'id' => $taskId,
            'name' => $rows[0]['name'],
            'description' => $rows[0]['description'],
            'placements' => $placements,
        ];
        if (null !== $rows[0]['archived_at']) {
            $task['archivedAt'] = TaskArchiveStore::archiveDate($rows[0]['archived_at']);
        }
        if (null !== $rows[0]['deletion_archive_event']) {
            // The archive event changes even when restoration and re-archiving have the same timestamp.
            $task['deleteConfirmation'] = hash('sha256', json_encode([
                $user->getId(),
                $taskId,
                $task['archivedAt'],
                (string) $rows[0]['deletion_archive_event'],
                array_map(static fn (array $placement): array => [
                    $placement['projectId'], $placement['sectionId'], $placement['position'],
                ], $placements),
            ], JSON_THROW_ON_ERROR));
        }

        return $task;
    }
}
