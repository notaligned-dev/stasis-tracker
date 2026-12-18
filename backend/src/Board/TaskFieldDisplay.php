<?php

declare(strict_types=1);

namespace App\Board;

use App\Project\ProjectTaskFields;

final class TaskFieldDisplay
{
    public function __construct(private ProjectTaskFields $fields, private TaskFieldDisplayStore $store)
    {
    }

    public function read(int $projectId, int $accountId): array
    {
        $definitions = $this->definitions($projectId);
        if (in_array('member', array_column($definitions, 'type'), true)) {
            $members = $this->fields->memberOptions($projectId, $accountId);
            foreach ($definitions as &$definition) {
                if ('member' === $definition['type']) {
                    $definition['members'] = $members;
                }
            }
            unset($definition);
        }
        $available = array_column($definitions, 'key');
        $views = ['board' => null, 'list' => null];
        foreach ($this->store->read($projectId, $accountId) as $view => $keys) {
            $views[$view] = array_values(array_intersect($keys, $available));
        }

        return ['definitions' => $definitions, 'views' => $views];
    }

    public function replace(int $projectId, int $accountId, string $view, array $keys): bool
    {
        $available = array_fill_keys(array_column($this->definitions($projectId), 'key'), true);
        foreach ($keys as $key) {
            if (!is_string($key) || !isset($available[$key])) {
                return false;
            }
            unset($available[$key]);
        }
        $this->store->replace($projectId, $accountId, $view, $keys);

        return true;
    }

    private function definitions(int $projectId): array
    {
        return [TaskFieldStore::DEADLINE_DEFINITION, ...$this->fields->list($projectId)];
    }
}
