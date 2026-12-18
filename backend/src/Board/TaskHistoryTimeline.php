<?php

declare(strict_types=1);

namespace App\Board;

use App\Entity\User;

final class TaskHistoryTimeline
{
    private const PAGE_SIZE = 20;

    public function __construct(private TaskHistoryReader $reader)
    {
    }

    public function list(User $user, string $reference, mixed $cursor): ?array
    {
        $taskId = filter_var($reference, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if (false === $taskId || (string) $taskId !== $reference) {
            return null;
        }
        $accountId = $user->getId();
        $before = is_string($cursor) ? TaskHistoryCursor::decode($cursor, $taskId, $accountId) : null;
        $invalidCursor = null !== $cursor && null === $before;
        $rows = $this->reader->list($taskId, $accountId, $invalidCursor ? 0 : self::PAGE_SIZE + 1, $before);
        if (null === $rows) {
            return null;
        }
        if ($invalidCursor) {
            throw new \InvalidArgumentException('invalid_cursor');
        }

        $next = null;
        if (count($rows) > self::PAGE_SIZE) {
            array_pop($rows);
            $last = $rows[array_key_last($rows)];
            $next = TaskHistoryCursor::encode($taskId, $accountId, $last['created_at'], (int) $last['cursor_rank']);
        }

        return ['events' => array_map($this->event(...), $rows), 'nextCursor' => $next];
    }

    private function event(array $row): array
    {
        $project = null === $row['project_id'] ? null : ['id' => (int) $row['project_id'], 'name' => $row['project_name']];

        return [
            'operation' => $row['operation'],
            'author' => ['id' => (int) $row['author_id'], 'login' => $row['login']],
            'createdAt' => (new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.uP'),
            'project' => $project,
            'oldValues' => $this->values($row['old_values'], $row['old_section_name'], null !== $project),
            'newValues' => $this->values($row['new_values'], $row['new_section_name'], null !== $project),
        ] + (null === $row['related_task_id'] ? [] : ['relatedTask' => [
            'id' => (int) $row['related_task_id'], 'name' => $row['related_task_name'],
        ]]);
    }

    private function values(?string $json, ?string $sectionName, bool $hasProject): ?array
    {
        if (null === $json) {
            return null;
        }

        $snapshot = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $values = array_intersect_key($snapshot, ['name' => true, 'description' => true, 'completed' => true]);
        if (isset($snapshot['field']) && !$hasProject) {
            $values['field'] = array_intersect_key($snapshot['field'], ['key' => true, 'name' => true, 'type' => true, 'value' => true, 'label' => true]);
        }
        if (is_string($snapshot['relationType'] ?? null) && TaskRelationType::tryFrom($snapshot['relationType'])) {
            $values['relationType'] = $snapshot['relationType'];
        }
        if ($hasProject) {
            $values += array_intersect_key($snapshot, ['sectionId' => true, 'position' => true, 'index' => true]);
            if (isset($values['sectionId'])) {
                $values['sectionName'] = $sectionName;
            }
        }

        return $values;
    }
}
