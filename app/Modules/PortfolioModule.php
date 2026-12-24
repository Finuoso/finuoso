<?php

namespace App\Modules;

/**
 * The portfolio tool — docs/portfolio-rules.md. It reads nothing in the core
 * and nothing in the core reads it, so linkedRecords() stays empty and turning
 * it off releases nothing.
 */
class PortfolioModule extends Module
{
    public const KEY = 'portfolio';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Portfolio Management';
    }

    public function description(): string
    {
        return 'List what each investment account holds against the mix you are aiming for, and see which holdings have drifted far enough to buy or sell.';
    }

    public function helpKey(): string
    {
        return 'portfolio';
    }

    public function homeRoute(): string
    {
        return 'portfolio.index';
    }

    public function routePatterns(): array
    {
        return ['portfolio.*'];
    }
}
