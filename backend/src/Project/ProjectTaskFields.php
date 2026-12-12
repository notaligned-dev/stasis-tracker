<?php

declare(strict_types=1);

namespace App\Project;

use Doctrine\DBAL\Connection;

final class ProjectTaskFields
{
    public function __construct(private Connection $connection)
    {
    }

    public function list(int $projectId): array
    {
        return array_map(self::definition(...), $this->connection->fetchAllAssociative(
            'SELECT id, name, type FROM project_task_field WHERE project_id = ? ORDER BY id',
            [$projectId],
        ));
    }

    public function create(int $projectId, mixed $name, mixed $type): array
    {
        if (!in_array($type, ['text', 'date'], true)) {
            throw new \InvalidArgumentException('invalid_task_field');
        }

        return self::definition($this->connection->fetchAssociative(
            'INSERT INTO project_task_field (project_id, name, type) VALUES (?, ?, ?) RETURNING id, name, type',
            [$projectId, self::name($name), $type],
        ));
    }

    public function rename(int $projectId, string $key, mixed $name): ?array
    {
        if (1 !== preg_match('/\Afield_([1-9][0-9]{0,9})\z/', $key, $matches)
            || (int) $matches[1] > 2147483647) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'UPDATE project_task_field SET name = ? WHERE project_id = ? AND id = ? RETURNING id, name, type',
            [self::name($name), $projectId, (int) $matches[1]],
        );

        return false === $row ? null : self::definition($row);
    }

    public static function definition(array $row): array
    {
        return ['key' => 'field_'.$row['id'], 'name' => $row['name'], 'type' => $row['type']];
    }

    private static function name(mixed $value): string
    {
        $name = is_string($value) ? trim($value) : '';
        if (1 !== preg_match('/\S/u', $name) || str_contains($name, "\0") || mb_strlen($name, 'UTF-8') > 255) {
            throw new \InvalidArgumentException('invalid_task_field');
        }

        return $name;
    }
}
