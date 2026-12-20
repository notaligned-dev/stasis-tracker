<?php

declare(strict_types=1);

namespace App\Project;

use App\Board\TaskFieldValue;
use App\Board\TaskVisibility;
use App\Database\Sql;
use Doctrine\DBAL\Connection;

final class ProjectTaskFields
{
    public function __construct(private Connection $connection)
    {
    }

    public function list(int $projectId): array
    {
        return array_map(self::definition(...), $this->connection->fetchAllAssociative(
            'SELECT id, name, type, options FROM project_task_field WHERE project_id = ? ORDER BY id',
            [$projectId],
        ));
    }

    public function memberOptions(int $projectId, int $accountId): array
    {
        $rows = $this->connection->fetchAllAssociative(TaskVisibility::PROJECTS.<<<'SQL'
            SELECT account.id, account.login
            FROM visible_projects visible
            JOIN project ON project.id = visible.id
            JOIN app_user account ON account.id = project.owner_id OR EXISTS (
                SELECT 1 FROM project_member membership WHERE membership.project_id = project.id AND membership.user_id = account.id
            )
            WHERE project.id = :project_id
            ORDER BY lower(account.login), account.id
            SQL, ['project_id' => $projectId, 'owner_id' => $accountId, 'member_id' => $accountId]);

        return array_map(static fn (array $row): array => ['id' => (string) $row['id'], 'label' => $row['login']], $rows);
    }

    public function create(int $projectId, mixed $name, mixed $type, mixed $options = null): ?array
    {
        if (!in_array($type, TaskFieldValue::TYPES, true) || ('choice' !== $type && null !== $options)) {
            throw new \InvalidArgumentException('invalid_task_field');
        }
        $options = 'choice' === $type ? self::options($options, []) : [];

        $field = ['name' => self::name($name), 'type' => $type, 'options' => json_encode($options, JSON_THROW_ON_ERROR)];
        return $this->connection->transactional(function () use ($projectId, $field): ?array {
            if (!ProjectWriteLock::active($this->connection, $projectId)) {
                return null;
            }
            $id = Sql::insertId($this->connection,
                'INSERT INTO project_task_field (project_id, name, type, options) VALUES (?, ?, ?, ?)',
                [$projectId, $field['name'], $field['type'], $field['options']],
            );

            return self::definition($field + ['id' => $id]);
        });
    }

    public function rename(int $projectId, string $key, mixed $name, mixed $options = null): ?array
    {
        $id = self::fieldId($key);
        if (null === $id) {
            return null;
        }
        $name = self::name($name);

        return $this->connection->transactional(function () use ($projectId, $id, $name, $options): ?array {
            if (!ProjectWriteLock::active($this->connection, $projectId)) {
                return null;
            }
            $stored = $this->connection->fetchAssociative(
                'SELECT id, type, options FROM project_task_field WHERE project_id = ? AND id = ?'.Sql::writeLock($this->connection),
                [$projectId, $id],
            );
            if (false === $stored) {
                return null;
            }
            if (null !== $options && 'choice' !== $stored['type']) {
                throw new \InvalidArgumentException('invalid_task_field');
            }
            $stored['name'] = $name;
            if (null !== $options) {
                $stored['options'] = json_encode(self::options($options, self::definition($stored)['options']), JSON_THROW_ON_ERROR);
            }
            $this->connection->update('project_task_field', ['name' => $name, 'options' => $stored['options']], ['id' => $id]);

            return self::definition($stored);
        });
    }

    public static function fieldId(string $key): ?int
    {
        $id = str_starts_with($key, 'field_') ? TaskFieldValue::memberId(substr($key, 6)) : null;

        return null === $id ? null : (int) $id;
    }

    public static function definition(array $row): array
    {
        $definition = ['key' => 'field_'.$row['id'], 'name' => $row['name'], 'type' => $row['type']];
        if ('choice' === $row['type']) {
            $definition['options'] = json_decode($row['options'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $definition;
    }

    private static function options(mixed $input, array $previous): array
    {
        if (!is_array($input) || !array_is_list($input) || !$input || count($input) > 40) {
            throw new \InvalidArgumentException('invalid_task_field');
        }
        $stored = array_column($previous, null, 'id');
        $active = [];
        $labels = [];
        foreach ($input as $option) {
            if (!is_array($option) || !array_key_exists('label', $option) || array_diff(array_keys($option), ['id', 'label'])) {
                throw new \InvalidArgumentException('invalid_task_field');
            }
            $label = self::name($option['label']);
            $comparison = mb_strtolower($label, 'UTF-8');
            $id = $option['id'] ?? bin2hex(random_bytes(8));
            if (!is_string($id) || (isset($option['id']) && !isset($stored[$id])) || isset($active[$id]) || isset($labels[$comparison])) {
                throw new \InvalidArgumentException('invalid_task_field');
            }
            $labels[$comparison] = true;
            $active[$id] = ['id' => $id, 'label' => $label];
            unset($stored[$id]);
        }
        foreach ($stored as $option) {
            $active[$option['id']] = $option + ['retired' => true];
        }

        return array_values($active);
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
