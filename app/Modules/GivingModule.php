<?php

namespace App\Modules;

/**
 * The giving planner — docs/giving-rules.md. The first tool built on the module
 * contract from the start rather than moved onto it, and it needed nothing the
 * contract did not already have: it reads the core (a budget line, the
 * worksheet) and nothing in the core reads it, so linkedRecords() stays empty.
 */
class GivingModule extends Module
{
    public const KEY = 'giving';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Giving';
    }

    public function description(): string
    {
        return 'Decide how much to give in a year, then split it across the causes you support.';
    }

    public function helpKey(): string
    {
        return 'giving';
    }

    public function homeRoute(): string
    {
        return 'giving.index';
    }

    public function routePatterns(): array
    {
        return ['giving.*'];
    }
}
