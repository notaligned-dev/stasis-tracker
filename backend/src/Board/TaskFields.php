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
            if (!TaskVisibility::lockVisibleTaskForWrite($this->connection, $taskId, $accountId) || null === $fields = $this->list($taskId, $accountId)) {
                return null;
            }
            $field = array_column($fields, null, 'key')[$key] ?? null;
            if (null === $field) {
                throw new \InvalidArgumentException('task_field_not_found');
            }
            if (['value'] !== array_keys(get_object_vars($input))) {
                throw new \InvalidArgumentException('invalid_field_value');
            }
            $value = self::value($field['type'], $input->value);
            if ($field['value'] === $value) {
                return $fields;
            }
            $this->store->write($taskId, $key, $value);
            $this->history->record($taskId, $accountId, TaskHistoryOperation::Updated, null, ['field' => $field], [
                'field' => array_replace($field, ['value' => $value]),
            ]);

            return $this->list($taskId, $accountId);
        });
    }

    private static function value(string $type, mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!is_string($value) || str_contains($value, "\0")) {
            throw new \InvalidArgumentException('invalid_field_value');
        }
        if ('date' === $type && (1 !== preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
            throw new \InvalidArgumentException('invalid_field_value');
        }

        return '' === $value ? null : $value;
    }
}
