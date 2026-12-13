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

        return $matches ? [
            'id' => $taskId,
            'name' => $rows[0]['name'],
            'description' => $rows[0]['description'],
            'placements' => $placements,
        ] + (null === $rows[0]['archived_at'] ? [] : ['archivedAt' => TaskArchiveStore::archiveDate($rows[0]['archived_at'])]) : null;
    }
}
