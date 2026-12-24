<?php

namespace App\Modules;

/**
 * The investment performance tool — docs/investment-performance-rules.md. It
 * reads nothing in the core and nothing in the core reads it, so linkedRecords()
 * stays empty and turning it off releases nothing.
 */
class InvestmentPerformanceModule extends Module
{
    public const KEY = 'investment-performance';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Investment Performance';
    }

    public function description(): string
    {
        return 'Record each investment account\'s balance and the money you moved each month, and see how each one has performed against a benchmark, year by year.';
    }

    public function helpKey(): string
    {
        return 'investment-performance';
    }

    public function homeRoute(): string
    {
        return 'investment-performance.index';
    }

    public function routePatterns(): array
    {
        return ['investment-performance.*'];
    }
}
