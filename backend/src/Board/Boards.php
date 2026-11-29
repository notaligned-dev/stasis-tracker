<?php

namespace App\Board;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class Boards
{
    private const DEFAULT_SECTIONS = ['К работе', 'В работе', 'Готово'];

    public function __construct(private Connection $connection)
    {
    }

    public function initialize(int $projectId): void
    {
        foreach (self::DEFAULT_SECTIONS as $position => $name) {
            $this->connection->insert('board_section', ['project_id' => $projectId, 'name' => $name, 'position' => $position]);
        }
    }

    public function read(int $projectId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT section.id AS section_id, section.name AS section_name, task.id, task.name, task.description, placement.position
             FROM board_section AS section
             LEFT JOIN task_placement AS placement ON placement.project_id = section.project_id AND placement.section_id = section.id
             LEFT JOIN task ON task.id = placement.task_id
             WHERE section.project_id = ?
             ORDER BY section.position, placement.position',
            [$projectId],
        );
        $sections = [];
        foreach ($rows as $row) {
            $sectionId = (int) $row['section_id'];
            $sections[$sectionId] ??= ['id' => $sectionId, 'name' => $row['section_name'], 'tasks' => []];
            if (null !== $row['id']) {
                $sections[$sectionId]['tasks'][] = $this->taskData($row);
            }
        }

        return ['projectId' => $projectId, 'sections' => array_values($sections)];
    }

    public function createSection(int $projectId, string $name): array
    {
        return $this->connection->transactional(function () use ($projectId, $name): array {
            // Serialize appends to the same board before allocating the next position.
            $this->connection->fetchOne('SELECT id FROM project WHERE id = ? FOR NO KEY UPDATE', [$projectId]);
            $id = $this->connection->fetchOne(
                'INSERT INTO board_section (project_id, name, position)
                 SELECT ?, ?, COALESCE(MAX(position) + 1, 0) FROM board_section WHERE project_id = ?
                 RETURNING id',
                [$projectId, $name, $projectId],
            );

            return ['id' => (int) $id, 'name' => $name];
        });
    }

    public function renameSection(int $projectId, int $sectionId, string $name): ?array
    {
        $updated = $this->connection->update('board_section', ['name' => $name], ['project_id' => $projectId, 'id' => $sectionId]);

        return $updated ? ['id' => $sectionId, 'name' => $name] : null;
    }

    public function createTask(int $projectId, int $sectionId, string $name, string $description): ?array
    {
        return $this->connection->transactional(function () use ($projectId, $sectionId, $name, $description): ?array {
            if (!$this->lockSection($projectId, $sectionId)) {
                return null;
            }

            $id = (int) $this->connection->fetchOne(
                'INSERT INTO task (name, description) VALUES (?, ?) RETURNING id',
                [$name, $description],
            );
            $position = $this->appendTask($projectId, $sectionId, $id);

            return ['id' => $id, 'name' => $name, 'description' => $description, 'sectionId' => $sectionId, 'position' => $position];
        });
    }

    /** @return array|'task_not_found'|'section_not_found'|'placement_exists' */
    public function placeTask(int $projectId, int $taskId, int $targetProjectId, int $sectionId): array|string
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $targetProjectId, $sectionId): array|string {
            $task = $this->lockTask($projectId, $taskId);
            if (null === $task) {
                return 'task_not_found';
            }
            if (!$this->lockSection($targetProjectId, $sectionId)) {
                return 'section_not_found';
            }
            if (null !== $this->findTask($targetProjectId, $taskId)) {
                return 'placement_exists';
            }

            $task['sectionId'] = $sectionId;
            $task['position'] = $this->appendTask($targetProjectId, $sectionId, $taskId);

            return $task;
        });
    }

    /**
     * @param list<int> $visibleProjectIds
     * @return array{id: int}|'task_not_found'|'last_accessible_placement'
     */
    public function removePlacement(int $projectId, int $taskId, array $visibleProjectIds): array|string
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $visibleProjectIds): array|string {
            if (null === $this->lockTask($projectId, $taskId)) {
                return 'task_not_found';
            }
            $remaining = $this->connection->fetchOne(
                'SELECT 1 FROM task_placement WHERE task_id = ? AND project_id <> ? AND project_id IN (?) LIMIT 1',
                [$taskId, $projectId, $visibleProjectIds],
                [ParameterType::INTEGER, ParameterType::INTEGER, ArrayParameterType::INTEGER],
            );
            if (false === $remaining) {
                return 'last_accessible_placement';
            }
            $this->connection->delete('task_placement', ['project_id' => $projectId, 'task_id' => $taskId]);

            return ['id' => $taskId];
        });
    }

    public function findTask(int $projectId, int $taskId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT task.id, task.name, task.description, placement.section_id, placement.position
             FROM task_placement AS placement JOIN task ON task.id = placement.task_id
             WHERE placement.project_id = ? AND placement.task_id = ?',
            [$projectId, $taskId],
        );

        return false === $row ? null : $this->taskData($row);
    }

    public function updateTask(int $projectId, int $taskId, ?string $name, ?string $description): ?array
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $name, $description): ?array {
            $task = $this->lockTask($projectId, $taskId);
            if (null === $task) {
                return null;
            }
            $task['name'] = $name ?? $task['name'];
            $task['description'] = $description ?? $task['description'];
            $this->connection->update('task', ['name' => $task['name'], 'description' => $task['description']], ['id' => $taskId]);

            return $task;
        });
    }

    private function lockTask(int $projectId, int $taskId): ?array
    {
        if (false === $this->connection->fetchOne(
            'SELECT task.id FROM task JOIN task_placement AS placement ON placement.task_id = task.id
             WHERE placement.project_id = ? AND task.id = ? FOR NO KEY UPDATE OF task',
            [$projectId, $taskId],
        )) {
            return null;
        }

        // Recheck the placement after waiting for concurrent writes to this task.
        return $this->findTask($projectId, $taskId);
    }

    private function lockSection(int $projectId, int $sectionId): bool
    {
        // Serialize appends to this column across task creation and placement.
        return false !== $this->connection->fetchOne(
            'SELECT id FROM board_section WHERE project_id = ? AND id = ? FOR NO KEY UPDATE',
            [$projectId, $sectionId],
        );
    }

    private function appendTask(int $projectId, int $sectionId, int $taskId): int
    {
        return (int) $this->connection->fetchOne(
            'INSERT INTO task_placement (project_id, task_id, section_id, position)
             SELECT ?, ?, ?, COALESCE(MAX(position) + 1, 0) FROM task_placement WHERE section_id = ?
             RETURNING position',
            [$projectId, $taskId, $sectionId, $sectionId],
        );
    }

    private function taskData(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'description' => $row['description'],
            'sectionId' => (int) $row['section_id'],
            'position' => (int) $row['position'],
        ];
    }
}
