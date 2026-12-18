<?php

declare(strict_types=1);

namespace App\Board;

use App\Entity\Project;

final class BoardSelection
{
    private const SORTS = ['manual', 'id-asc', 'name-asc', 'deadline-asc', 'deadline-desc'];

    public function normalize(array $input, array $sections, array $definitions, bool $saving = false): ?array
    {
        $layout = $input['layout'] ?? 'board';
        $defaults = ['layout' => $layout, 'query' => '', 'sort' => 'board' === $layout ? 'manual' : 'id-asc',
            'filters' => [], 'fieldKeys' => []];
        ['layout' => $layout, 'query' => $query, 'sort' => $sort, 'filters' => $filters, 'fieldKeys' => $keys] = $input + $defaults;
        $byKey = array_column($definitions, null, 'key');
        $types = array_column($definitions, 'type', 'key');
        if (array_diff_key($input, $defaults)
            || !in_array($layout, ['board', 'list'], true) || !$this->validSort($sort, $types)
            || ('list' === $layout && 'manual' === $sort)
            || !is_string($query) || !mb_check_encoding($query, 'UTF-8') || str_contains($query, "\0")
            || mb_strlen($query, 'UTF-8') > 255 || !is_array($filters) || !array_is_list($filters) || count($filters) > 20
            || ($saving && !array_key_exists('fieldKeys', $input))) {
            return null;
        }
        if (null === $keys ? 'list' !== $layout : !is_array($keys) || !array_is_list($keys)) {
            return null;
        }
        $seen = [];
        foreach ($keys ?? [] as $key) {
            if (!is_string($key) || !isset($types[$key]) || isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
        }
        $sectionIds = array_column($sections, 'id');
        $normalized = [];
        foreach ($filters as $filter) {
            $filter = $filter instanceof \stdClass ? get_object_vars($filter) : $filter;
            if (!is_array($filter) || count($filter) !== 3
                || !is_string($filter['field'] ?? null) || !is_string($filter['op'] ?? null) || !isset($filter['value'])) {
                return null;
            }
            ['field' => $field, 'op' => $op, 'value' => $value] = $filter;
            $type = in_array($field, ['section', 'completion'], true) ? $field : ($types[$field] ?? null);
            $minutes = 'duration' === $type ? TaskFieldValue::duration($value) : null;
            $normalizedValue = match ($type) {
                'number' => TaskFieldValue::decimal($value),
                'duration' => null === $minutes ? null : $minutes.'м',
                default => $value,
            };
            $valid = match ($type) {
                'number', 'duration' => in_array($op, ['is', 'lte', 'gte'], true) && null !== $normalizedValue,
                'member' => 'is' === $op && ('me' === $value || null !== TaskFieldValue::memberId($value)),
                'choice' => 'is' === $op && is_string($value) && isset(array_column($byKey[$field]['options'], null, 'id')[$value]),
                'completion' => 'is' === $op && in_array($value, ['open', 'completed'], true),
                'section' => 'is' === $op && in_array($value, $sectionIds, true),
                'date' => in_array($op, ['is', 'on-or-before', 'on-or-after'], true) && TaskFieldValue::date($value),
                'text' => in_array($op, ['is', 'contains'], true) && is_string($value)
                    && !str_contains($value, "\0") && '' !== trim($value) && mb_strlen($value, 'UTF-8') <= 255,
                default => false,
            };
            if (!$valid) {
                return null;
            }
            $normalized[] = ['field' => $field, 'op' => $op, 'value' => is_string($normalizedValue) ? trim($normalizedValue) : $normalizedValue];
        }

        return ['layout' => $layout, 'query' => trim($query), 'sort' => $sort, 'filters' => $normalized, 'fieldKeys' => $keys];
    }

    public function apply(array $board, array $config, array $fields, int $accountId, array $definitions): array
    {
        $query = $config['query'];
        $words = preg_split('/[\s\p{Z}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $numeric = 1 === preg_match('/\A[0-9]+\z/', $query);
        $keyPattern = '/\A[A-Z][A-Z0-9]{0,'.(Project::CODE_MAX_LENGTH - 1).'}-[1-9][0-9]*\z/i';
        $key = 1 === preg_match($keyPattern, $query) ? strtoupper($query) : null;
        $values = array_map(fn (array $items): array => array_column($items, null, 'key'), $fields);
        $sort = $config['sort'];
        $columns = array_column($definitions, null, 'key');
        $compare = fn (array $a, array $b): int => $this->compare($sort, $a, $b, $values, $columns);
        foreach ($board['sections'] as &$section) {
            $tasks = array_filter($section['tasks'], function (array $task) use ($config, $values, $words, $query, $key, $numeric, $accountId): bool {
                $matches = match (true) {
                    $numeric => (string) $task['id'] === ltrim($query, '0'),
                    null !== $key => ($task['key'] ?? null) === $key,
                    default => $this->matchesWords($task, $words),
                };
                if (!$matches) {
                    return false;
                }
                foreach ($config['filters'] as $filter) {
                    if (!$this->matchesFilter($task, $filter, $values[$task['id']] ?? [], $accountId)) {
                        return false;
                    }
                }

                return true;
            });
            $section['tasks'] = array_values($tasks);
            if ('manual' !== $sort) {
                usort($section['tasks'], $compare);
            }
        }
        unset($section);
        $ordered = array_merge(...array_column($board['sections'], 'tasks'));
        if ('list' === $config['layout']) {
            usort($ordered, $compare);
        }
        $board['taskOrder'] = array_column($ordered, 'id');
        $board['layout'] = $config['layout'];

        return $board;
    }

    private function validSort(mixed $sort, array $types): bool
    {
        return in_array($sort, self::SORTS, true) || (is_string($sort)
            && 1 === preg_match('/\A(field_[1-9][0-9]*)-(asc|desc)\z/', $sort, $parts)
            && in_array($types[$parts[1]] ?? null, ['number', 'member', 'choice', 'duration'], true));
    }

    private function matchesWords(array $task, array $words): bool
    {
        foreach ($words as $word) {
            if (false === mb_stripos($task['name'], $word, 0, 'UTF-8') && false === mb_stripos($task['description'], $word, 0, 'UTF-8')) {
                return false;
            }
        }

        return true;
    }

    private function matchesFilter(array $task, array $filter, array $values, int $accountId): bool
    {
        $field = $filter['field'];
        $actual = match ($field) {
            'section' => $task['sectionId'],
            'completion' => empty($task['completed']) ? 'open' : 'completed',
            default => $values[$field]['value'] ?? null,
        };
        if (null === $actual) {
            return false;
        }
        $expected = $filter['value'];
        $type = $values[$field]['type'] ?? null;
        if ('member' === $type) {
            return $actual === ('me' === $expected ? (string) $accountId : $expected);
        }
        if ('number' === $type || 'duration' === $type) {
            $order = 'number' === $type ? TaskFieldValue::compareDecimals($actual, $expected)
                : (int) $actual <=> (int) TaskFieldValue::duration($expected);

            return match ($filter['op']) {
                'lte' => $order <= 0,
                'gte' => $order >= 0,
                'is' => 0 === $order,
            };
        }

        return match ($filter['op']) {
            'is' => is_string($actual) ? mb_strtolower($actual, 'UTF-8') === mb_strtolower($expected, 'UTF-8') : $actual === $expected,
            'contains' => false !== mb_stripos($actual, $expected, 0, 'UTF-8'),
            'on-or-before' => $actual <= $expected,
            'on-or-after' => $actual >= $expected,
        };
    }

    private function compare(string $sort, array $a, array $b, array $values, array $columns): int
    {
        $left = $values[$a['id']] ?? [];
        $right = $values[$b['id']] ?? [];
        $aDue = $left['deadline']['value'] ?? null;
        $bDue = $right['deadline']['value'] ?? null;
        if (str_starts_with($sort, 'field_')) {
            [$key, $direction] = explode('-', $sort, 2);
            $order = $this->compareFields($left[$key] ?? [], $right[$key] ?? [], $columns[$key], $direction);

            return $order ?: $a['id'] <=> $b['id'];
        }
        $order = match ($sort) {
            'name-asc' => strcmp(mb_strtolower($a['name'], 'UTF-8'), mb_strtolower($b['name'], 'UTF-8')),
            'deadline-asc', 'deadline-desc' => (null === $aDue || null === $bDue)
                ? (null === $aDue) <=> (null === $bDue)
                : ('deadline-asc' === $sort ? $aDue <=> $bDue : $bDue <=> $aDue),
            default => 0,
        };

        return $order ?: $a['id'] <=> $b['id'];
    }

    private function compareFields(array $left, array $right, array $definition, string $direction): int
    {
        $a = $left['value'] ?? null;
        $b = $right['value'] ?? null;
        if (null === $a || null === $b) {
            return (null === $a) <=> (null === $b);
        }
        $order = match ($definition['type']) {
            'number' => TaskFieldValue::compareDecimals($a, $b),
            'duration' => (int) $a <=> (int) $b,
            'choice' => array_search($a, array_column($definition['options'], 'id'), true)
                <=> array_search($b, array_column($definition['options'], 'id'), true),
            'member' => strcmp(mb_strtolower($left['label'] ?? '', 'UTF-8'), mb_strtolower($right['label'] ?? '', 'UTF-8')),
            default => strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8')),
        };

        return 'asc' === $direction ? $order : -$order;
    }
}
