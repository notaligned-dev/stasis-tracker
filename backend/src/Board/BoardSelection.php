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
        $types = array_column($definitions, 'type', 'key');
        if (array_diff_key($input, $defaults)
            || !in_array($layout, ['board', 'list'], true) || !in_array($sort, self::SORTS, true)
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
            $valid = match (in_array($field, ['section', 'completion'], true) ? $field : ($types[$field] ?? null)) {
                'completion' => 'is' === $op && in_array($value, ['open', 'completed'], true),
                'section' => 'is' === $op && in_array($value, $sectionIds, true),
                'date' => in_array($op, ['is', 'on-or-before', 'on-or-after'], true) && $this->validDate($value),
                'text' => in_array($op, ['is', 'contains'], true) && is_string($value)
                    && !str_contains($value, "\0") && '' !== trim($value) && mb_strlen($value, 'UTF-8') <= 255,
                default => false,
            };
            if (!$valid) {
                return null;
            }
            $normalized[] = ['field' => $field, 'op' => $op, 'value' => is_string($value) ? trim($value) : $value];
        }

        return ['layout' => $layout, 'query' => trim($query), 'sort' => $sort, 'filters' => $normalized, 'fieldKeys' => $keys];
    }

    public function apply(array $board, array $config, array $fields): array
    {
        $query = $config['query'];
        $words = preg_split('/[\s\p{Z}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $numeric = 1 === preg_match('/\A[0-9]+\z/', $query);
        $keyPattern = '/\A[A-Z][A-Z0-9]{0,'.(Project::CODE_MAX_LENGTH - 1).'}-[1-9][0-9]*\z/i';
        $key = 1 === preg_match($keyPattern, $query) ? strtoupper($query) : null;
        $values = array_map(fn (array $items): array => array_column($items, 'value', 'key'), $fields);
        $sort = $config['sort'];
        $compare = fn (array $a, array $b): int => $this->compare($sort, $a, $b, $values);
        foreach ($board['sections'] as &$section) {
            $tasks = array_filter($section['tasks'], function (array $task) use ($config, $values, $words, $query, $key, $numeric): bool {
                $matches = match (true) {
                    $numeric => (string) $task['id'] === ltrim($query, '0'),
                    null !== $key => ($task['key'] ?? null) === $key,
                    default => $this->matchesWords($task, $words),
                };
                if (!$matches) {
                    return false;
                }
                foreach ($config['filters'] as $filter) {
                    if (!$this->matchesFilter($task, $filter, $values[$task['id']] ?? [])) {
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

    private function validDate(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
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

    private function matchesFilter(array $task, array $filter, array $values): bool
    {
        $field = $filter['field'];
        $actual = match ($field) {
            'section' => $task['sectionId'],
            'completion' => empty($task['completed']) ? 'open' : 'completed',
            default => $values[$field] ?? null,
        };
        if (null === $actual) {
            return false;
        }
        $expected = $filter['value'];

        return match ($filter['op']) {
            'is' => is_string($actual) ? mb_strtolower($actual, 'UTF-8') === mb_strtolower($expected, 'UTF-8') : $actual === $expected,
            'contains' => false !== mb_stripos($actual, $expected, 0, 'UTF-8'),
            'on-or-before' => $actual <= $expected,
            'on-or-after' => $actual >= $expected,
        };
    }

    private function compare(string $sort, array $a, array $b, array $values): int
    {
        $aDue = $values[$a['id']]['deadline'] ?? null;
        $bDue = $values[$b['id']]['deadline'] ?? null;
        $order = match ($sort) {
            'name-asc' => strcmp(mb_strtolower($a['name'], 'UTF-8'), mb_strtolower($b['name'], 'UTF-8')),
            'deadline-asc', 'deadline-desc' => (null === $aDue || null === $bDue)
                ? (null === $aDue) <=> (null === $bDue)
                : ('deadline-asc' === $sort ? $aDue <=> $bDue : $bDue <=> $aDue),
            default => 0,
        };

        return $order ?: $a['id'] <=> $b['id'];
    }
}
