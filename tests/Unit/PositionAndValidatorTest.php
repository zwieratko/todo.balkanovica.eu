<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\HttpException;
use App\InputValidator;
use App\PositionHelper;
use Tests\TestCase;

final class PositionAndValidatorTest extends TestCase
{
    public function testFractionalPositionMovesAndRenumberTrigger(): void
    {
        $items = [
            ['id' => 1, 'position' => 1000.0],
            ['id' => 2, 'position' => 2000.0],
            ['id' => 3, 'position' => 3000.0],
        ];

        // Move 3 between 1 and 2 -> 1500.0
        $mid = PositionHelper::calculateMove($items, 3, 2, null);
        $this->assertFalse($mid['needsRenumber']);
        $this->assertSame(1500.0, $mid['position']);
        $this->assertSame([1, 3, 2], $mid['newOrder']);

        // Move 3 before 1 -> 0.0
        $first = PositionHelper::calculateMove($items, 3, 1, null);
        $this->assertFalse($first['needsRenumber']);
        $this->assertSame(0.0, $first['position']);
        $this->assertSame([3, 1, 2], $first['newOrder']);

        // Move 1 after 3 -> 4000.0
        $last = PositionHelper::calculateMove($items, 1, null, 3);
        $this->assertFalse($last['needsRenumber']);
        $this->assertSame(4000.0, $last['position']);
        $this->assertSame([2, 3, 1], $last['newOrder']);

        // Tight gap triggers renumbering
        $tight = [
            ['id' => 1, 'position' => 1.0],
            ['id' => 2, 'position' => 1.0 + 1e-7],
            ['id' => 3, 'position' => 5.0],
        ];
        $renum = PositionHelper::calculateMove($tight, 3, 2, null);
        $this->assertTrue($renum['needsRenumber']);
        $this->assertSame([1, 3, 2], $renum['newOrder']);
        $this->assertSame(2000.0, $renum['position']);

        // Invalid references throw HttpException
        $this->assertThrows(HttpException::class, static fn () => PositionHelper::calculateMove($items, 1, 1, null));
        $this->assertThrows(HttpException::class, static fn () => PositionHelper::calculateMove($items, 1, 2, 3));
        $this->assertThrows(HttpException::class, static fn () => PositionHelper::calculateMove($items, 1, 999, null));
    }

    public function testInputValidationForIdsDatesAndStrings(): void
    {
        $this->assertSame(42, InputValidator::positiveIntId('42'));
        $this->assertSame(7, InputValidator::positiveIntId(7));
        $this->assertThrows(HttpException::class, static fn () => InputValidator::positiveIntId('0'));
        $this->assertThrows(HttpException::class, static fn () => InputValidator::positiveIntId('-5'));
        $this->assertThrows(HttpException::class, static fn () => InputValidator::positiveIntId('abc'));

        $this->assertSame('2026-12-31', InputValidator::optionalDueDate('2026-12-31'));
        $this->assertSame(null, InputValidator::optionalDueDate(''));
        $this->assertSame(null, InputValidator::optionalDueDate(null));
        $this->assertThrows(HttpException::class, static fn () => InputValidator::optionalDueDate('2026-02-30'));
        $this->assertThrows(HttpException::class, static fn () => InputValidator::optionalDueDate('31.12.2026'));

        $this->assertSame('Kúpiť chlieb', InputValidator::requiredSingleLineText("  Kúpiť\nchlieb  ", 50, 'invalid_task_title', 'error.invalid_task_title'));
        $this->assertThrows(
            HttpException::class,
            static fn () => InputValidator::requiredSingleLineText('   ', 50, 'invalid_task_title', 'error.invalid_task_title')
        );
    }
}
