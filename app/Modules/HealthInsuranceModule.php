<?php

namespace App\Modules;

/**
 * Nothing in the core reads a health comparison — the care tab's reality check
 * reads tracked spend, never the other way round — so there is nothing to release.
 */
class HealthInsuranceModule extends Module
{
    public const KEY = 'health-insurance';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Health Insurance';
    }

    public function description(): string
    {
        return 'Compare health plans by what each would really cost your household in a light, typical or heavy year of care.';
    }

    public function helpKey(): string
    {
        return 'health-insurance';
    }

    public function homeRoute(): string
    {
        return 'health-insurance.index';
    }

    public function routePatterns(): array
    {
        return ['health-insurance.*'];
    }
}
