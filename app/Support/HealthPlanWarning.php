<?php

namespace App\Support;

/**
 * Something about a plan worth a second look — an HSA over its limit, an HDHP
 * whose deductible would not qualify it. Advisory only: nothing here blocks a
 * save or changes a figure, which is the footing that lets the copy be direct.
 */
final readonly class HealthPlanWarning
{
    private function __construct(
        public string $code,
        public string $message,
    ) {}

    public static function make(string $code, string $message): self
    {
        return new self($code, $message);
    }
}
