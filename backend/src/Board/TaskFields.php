<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;

final class TaskFields
{
    public function __construct(
        private Connection $connection,
        private TaskFieldStore $store,
        private TaskHistory $history,
    ) {
    }

    public function list(int $taskId, int $accountId): ?array
    {
        return $this->store->read([$taskId], $accountId)[$taskId] ?? null;
    }

    public function change(int $taskId, int $accountId, string $key, \stdClass $input): ?array
    {
        return $this->connection->transactional(function () use ($taskId, $accountId, $key, $input): ?array {
            if (!TaskVisibility::lockVisibleTaskForWrite($this->connection, $taskId, $accountId)) {
                return null;
            }
            $this->store->lockDefinition($key);
            if (null === $fields = $this->list($taskId, $accountId)) {
                return null;
            }
            $field = array_column($fields, null, 'key')[$key] ?? null;
            if (null === $field || ($field['unavailable'] ?? false)) {
                throw new \InvalidArgumentException('task_field_not_found');
            }
            if (['value'] !== array_keys(get_object_vars($input))) {
                throw new \InvalidArgumentException('invalid_field_value');
            }
            $projectId = $field['projectId'] ?? null;
            if (null !== $projectId && !$this->store->lockMember($projectId, $accountId)) {
                throw new \InvalidArgumentException('task_field_not_found');
            }
            $value = TaskFieldValue::normalize($field['type'], $input->value);
            if ($field['value'] === $value) {
                return $fields;
            }
            $option = null === $value ? null : (array_column($field['options'] ?? [], null, 'id')[$value] ?? null);
            if (null !== $value && (
                ('choice' === $field['type'] && (null === $option || ($option['retired'] ?? false)))
                || (null !== $projectId && !$this->store->lockMember($projectId, (int) $value))
            )) {
                throw new \InvalidArgumentException('invalid_field_value');
            }

            $this->store->write($taskId, $key, $value);
            $current = $this->list($taskId, $accountId);
            $updated = array_column($current, null, 'key')[$key];
            $snapshot = array_flip(['key', 'name', 'type', 'value', 'label']);
            $scope = null === $projectId ? [] : ['fieldProjectId' => $projectId];
            $this->history->record($taskId, $accountId, TaskHistoryOperation::Updated, null, [
                'field' => array_intersect_key($field, $snapshot),
            ] + $scope, [
                'field' => array_intersect_key($updated, $snapshot),
            ] + $scope);

            return $current;
        });
    }
}
