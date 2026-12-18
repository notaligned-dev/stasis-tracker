<?php

declare(strict_types=1);

namespace App\Board;

final class TaskFieldValue
{
    public const TYPES = ['text', 'date', 'number', 'member', 'choice', 'duration'];
    public const MAX_MINUTES = 2147483647;

    public static function normalize(string $type, mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!is_string($value) || str_contains($value, "\0")) {
            throw new \InvalidArgumentException('invalid_field_value');
        }
        $normalized = match ($type) {
            'text' => $value,
            'date' => self::date($value) ? $value : null,
            'number' => self::decimal($value),
            'duration' => self::duration($value),
            'member' => self::memberId($value),
            'choice' => 1 === preg_match('/\A[a-f0-9]{16}\z/', $value) ? $value : null,
        };
        if (null === $normalized) {
            throw new \InvalidArgumentException('invalid_field_value');
        }

        return '' === $normalized ? null : $normalized;
    }

    public static function date(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    public static function memberId(mixed $value): ?string
    {
        return is_string($value) && 1 === preg_match('/\A[1-9][0-9]{0,9}\z/', $value) && (int) $value <= 2147483647
            ? $value : null;
    }

    public static function decimal(mixed $value): ?string
    {
        if (!is_string($value) || 1 !== preg_match('/\A([+-]?)([0-9]{1,18})(?:[,.]([0-9]{1,9}))?\z/', trim($value), $parts)) {
            return null;
        }
        $integer = ltrim($parts[2], '0') ?: '0';
        $fraction = rtrim($parts[3] ?? '', '0');
        $absolute = '' === $fraction ? $integer : $integer.'.'.$fraction;

        return '-' === $parts[1] && '0' !== $absolute ? '-'.$absolute : $absolute;
    }

    /** Compare canonical decimals without converting them to floating point. */
    public static function compareDecimals(string $left, string $right): int
    {
        $negative = str_starts_with($left, '-');
        if ($negative !== str_starts_with($right, '-')) {
            return $negative ? -1 : 1;
        }
        [$leftWhole, $leftFraction] = explode('.', ltrim($left, '-'), 2) + ['', ''];
        [$rightWhole, $rightFraction] = explode('.', ltrim($right, '-'), 2) + ['', ''];
        $order = (strlen($leftWhole) <=> strlen($rightWhole))
            ?: strcmp($leftWhole, $rightWhole)
            ?: strcmp(str_pad($leftFraction, 9, '0'), str_pad($rightFraction, 9, '0'));

        return $negative ? -$order : $order;
    }

    public static function duration(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 80) {
            return null;
        }
        $value = trim(mb_strtolower($value, 'UTF-8'));
        if (1 === preg_match('/\A([0-9]{1,9})(?:[,.]([0-9]{1,9}))?\z/', $value, $parts)) {
            $fraction = $parts[2] ?? '';
            $scale = 10 ** strlen($fraction);
            $fractionMinutes = (int) $fraction * 60;
            if (0 !== $fractionMinutes % $scale) {
                return null;
            }
            $minutes = (int) $parts[1] * 60 + intdiv($fractionMinutes, $scale);
        } elseif (1 === preg_match('/\A([0-9]{1,9}):([0-5][0-9])\z/', $value, $parts)) {
            $minutes = (int) $parts[1] * 60 + (int) $parts[2];
        } elseif (1 === preg_match('/\A(?:(?<hours>[0-9]{1,9})\s*(?:ч(?:ас(?:а|ов)?)?|h)\s*)?(?:(?<minutes>[0-9]{1,10})\s*(?:м(?:ин(?:ут(?:а|ы)?)?)?|m))?\z/u', $value, $parts)
            && '' !== $value) {
            $minutes = (int) ($parts['hours'] ?? 0) * 60 + (int) ($parts['minutes'] ?? 0);
        } else {
            return null;
        }

        return $minutes <= self::MAX_MINUTES ? (string) $minutes : null;
    }
}
