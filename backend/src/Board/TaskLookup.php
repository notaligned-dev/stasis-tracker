<?php

namespace App\Board;

use App\Entity\Project;
use App\Entity\User;
use App\Project\Projects;

final class TaskLookup
{
    public function __construct(private Projects $projects, private Boards $boards)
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

        $projects = [];
        foreach ($this->projects->listFor($user) as $project) {
            $projects[$project->getId()] = $project;
        }
        $rows = [] === $projects ? [] : $this->boards->findTaskPlacements($taskId, array_keys($projects));
        if ([] === $rows) {
            return null;
        }

        $placements = [];
        $requestedCode = strtoupper($parts[1]);
        $matches = '' === $requestedCode;
        foreach ($rows as $row) {
            $project = $projects[(int) $row['project_id']];
            $placement = [
                'projectId' => $project->getId(),
                'projectName' => $project->getName(),
                'sectionId' => (int) $row['section_id'],
                'sectionName' => $row['section_name'],
                'position' => (int) $row['position'],
            ];
            if (null !== $key = $project->taskKey($taskId)) {
                $placement['key'] = $key;
                $matches = $matches || $requestedCode === $project->getCode();
            }
            $placements[] = $placement;
        }

        return $matches ? [
            'id' => $taskId,
            'name' => $rows[0]['name'],
            'description' => $rows[0]['description'],
            'placements' => $placements,
        ] : null;
    }
}
