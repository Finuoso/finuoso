<?php

namespace App\Explain;

use App\Models\User;

/**
 * The user, and whatever the page told us about where its handles were standing.
 *
 * Deliberately a validated bag rather than a fat constructor of named fields.
 * The five explainers want between zero and three inputs each and no two want
 * the same set, so naming every one of them up front would give most explainers
 * a signature mostly made of nulls they ignore — and would need editing every
 * time a sixth explainer wants something new, which is exactly the cost the
 * registry pattern exists to avoid.
 *
 * What keeps that honest is that the bag is never raw request data: it holds the
 * output of the explainer's own rules(), so a key present here is a key that
 * explainer asked for and Laravel validated.
 */
final readonly class ExplainContext
{
    /** @param array<string, mixed> $input */
    public function __construct(
        public User $user,
        public array $input = [],
    ) {}

    public function float(string $key): ?float
    {
        $value = $this->input[$key] ?? null;

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    public function int(string $key): ?int
    {
        $value = $this->input[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    public function string(string $key): ?string
    {
        $value = $this->input[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
