<?php

namespace App\Board;

use Doctrine\DBAL\Connection;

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
            // Check the project boundary and serialize appends to this column.
            if (false === $this->connection->fetchOne(
                'SELECT id FROM board_section WHERE project_id = ? AND id = ? FOR NO KEY UPDATE',
                [$projectId, $sectionId],
            )) {
                return null;
            }

            $id = (int) $this->connection->fetchOne(
                'INSERT INTO task (name, description) VALUES (?, ?) RETURNING id',
                [$name, $description],
            );
            $position = (int) $this->connection->fetchOne(
                'INSERT INTO task_placement (project_id, task_id, section_id, position)
                 SELECT ?, ?, ?, COALESCE(MAX(position) + 1, 0) FROM task_placement WHERE section_id = ?
                 RETURNING position',
                [$projectId, $id, $sectionId, $sectionId],
            );

            return ['id' => $id, 'name' => $name, 'description' => $description, 'sectionId' => $sectionId, 'position' => $position];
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
        $row = $this->connection->fetchAssociative(
            'UPDATE task SET name = COALESCE(?, task.name), description = COALESCE(?, task.description)
             FROM task_placement AS placement
             WHERE task.id = placement.task_id AND placement.project_id = ? AND task.id = ?
             RETURNING task.id, task.name, task.description, placement.section_id, placement.position',
            [$name, $description, $projectId, $taskId],
        );

        return false === $row ? null : $this->taskData($row);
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
