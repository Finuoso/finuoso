<?php

namespace Tests\Unit;

use App\Enums\BudgetTone;
use App\Support\BudgetProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BudgetProgressTest extends TestCase
{
    #[DataProvider('readings')]
    public function test_the_percentage_decides_the_tone(float $actual, float $expected, int $percent, BudgetTone $tone, int $bar): void
    {
        $progress = BudgetProgress::of($actual, $expected);

        $this->assertSame($percent, $progress->percent);
        $this->assertSame($tone, $progress->tone);
        $this->assertSame($bar, $progress->barPercent());
    }

    public static function readings(): array
    {
        return [
            'under' => [500, 1000, 50, BudgetTone::Good, 50],
            'exactly on budget' => [1000, 1000, 100, BudgetTone::Good, 100],
            'over by less than the label shows' => [1000.01, 1000, 100, BudgetTone::Good, 100],
            'a little over' => [1010, 1000, 101, BudgetTone::Warning, 100],
            'the last of a little over' => [1100, 1000, 110, BudgetTone::Warning, 100],
            'over' => [1110, 1000, 111, BudgetTone::Danger, 100],
            'a net credit' => [-50, 1000, -5, BudgetTone::Good, 0],
            'nothing budgeted' => [50, 0, 0, BudgetTone::Good, 0],
        ];
    }
}
