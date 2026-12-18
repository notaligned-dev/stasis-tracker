<?php

declare(strict_types=1);

namespace App\Board;

final class TaskHistoryCursor
{
    public static function encode(int $taskId, int $accountId, string $createdAt, int $rank): string
    {
        $time = (new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis.u');

        return $taskId.'-'.$accountId.'-'.$time.'-'.$rank;
    }

    /** @return array{createdAt: string, rank: int}|null */
    public static function decode(string $cursor, int $taskId, int $accountId): ?array
    {
        if (1 !== preg_match('/\A([1-9][0-9]{0,9})-([1-9][0-9]{0,9})-([0-9]{14}\.[0-9]{6})-([1-9][0-9]{0,9})\z/', $cursor, $parts)
            || (string) $taskId !== $parts[1] || (string) $accountId !== $parts[2]
            || (int) $parts[4] > 2147483647) {
            return null;
        }

        $time = \DateTimeImmutable::createFromFormat('!YmdHis.u', $parts[3], new \DateTimeZone('UTC'));
        if (false === $time || $time->format('YmdHis.u') !== $parts[3]) {
            return null;
        }

        return ['createdAt' => $time->format('Y-m-d\TH:i:s.uP'), 'rank' => (int) $parts[4]];
    }
}
