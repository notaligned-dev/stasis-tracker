<?php

declare(strict_types=1);

namespace App\Tests;

use App\Board\TaskFieldValue;
use PHPUnit\Framework\TestCase;

final class TaskFieldValueTest extends TestCase
{
    public function testExactDecimalNormalizationAndOrdering(): void
    {
        self::assertSame('2.5', TaskFieldValue::normalize('number', '02,500'));
        self::assertSame('0', TaskFieldValue::normalize('number', '-0.00'));
        self::assertNull(TaskFieldValue::normalize('number', null));
        self::assertLessThan(0, TaskFieldValue::compareDecimals('999999999999999999.000000001', '999999999999999999.000000002'));
        self::assertGreaterThan(0, TaskFieldValue::compareDecimals('-2', '-10'));
        $this->expectException(\InvalidArgumentException::class);
        TaskFieldValue::normalize('number', 'два');
    }

    public function testMinutePrecisionAndUnambiguousUnits(): void
    {
        foreach (['1ч 30м', '90м', '1:30', '1,5', '1.5'] as $value) {
            self::assertSame('90', TaskFieldValue::normalize('duration', $value));
        }
        self::assertSame('5400', TaskFieldValue::normalize('duration', '90'));
        self::assertSame('1740', TaskFieldValue::normalize('duration', '29ч'));
        self::assertSame('0', TaskFieldValue::normalize('duration', '0'));
        self::assertNull(TaskFieldValue::normalize('duration', null));
        foreach (['', '1:60', '-1', '0.01', 'два', '60м 1ч'] as $value) {
            self::assertNull(TaskFieldValue::duration($value), $value);
        }
    }
}
