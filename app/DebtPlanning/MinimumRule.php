<?php

namespace App\DebtPlanning;

use Illuminate\Support\Number;

/**
 * How much a hypothetical new card is paid each month.
 *
 * The field used to be called "minimum payment on the new card" and was
 * required, which asked for a figure nobody has: the card does not exist yet,
 * and the issuer's minimum is a formula rather than a number. So the required
 * field is now **what you plan to pay** — a figure people do know — and the
 * contractual minimum is optional and expressed the two ways it is actually
 * quoted: a fixed amount (the shape a deferred-interest store card takes) or a
 * percentage of the balance with a dollar floor ("1% or $25, whichever is
 * greater").
 *
 * The resolved payment is `max(planned, required)`: a plan that pays less than
 * the card demands is not a plan the issuer would allow, so it is raised
 * rather than modeled. With neither, the payment falls back to what the
 * sources already cost each month — which is the rule the offer analyzer has
 * always used for the new card ("the new card's minimum is the debt's own"),
 * so the two surfaces finally agree.
 *
 * The percentage is evaluated **once, at month 0**, against the opening
 * balance. DebtPayoffCalculator has no notion of a minimum that shrinks with
 * the balance and this is deliberately not the place to give it one; a
 * recomputed minimum would change every figure in the simulation and belongs
 * in the calculator's own hand-checked arithmetic or nowhere.
 */
class MinimumRule
{
    public const NONE = 'none';

    public const FIXED = 'fixed';

    public const PERCENT = 'percent';

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            // Nullable now: blank means "whatever the card requires", and with
            // no rule either, whatever the sources already cost.
            'minimum_payment' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'minimum_rule' => ['nullable', 'in:'.self::NONE.','.self::FIXED.','.self::PERCENT],
            'minimum_fixed' => ['nullable', 'required_if:params.minimum_rule,'.self::FIXED, 'numeric', 'gt:0', 'max:999999'],
            'minimum_pct' => ['nullable', 'required_if:params.minimum_rule,'.self::PERCENT, 'numeric', 'gt:0', 'max:100'],
            'minimum_floor' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ];
    }

    /**
     * What the card actually demands each month, or null when the user did not
     * say. Evaluated against the opening balance — see the class comment.
     */
    public static function required(array $params, float $balance): ?float
    {
        return match ($params['minimum_rule'] ?? self::NONE) {
            self::FIXED => ($params['minimum_fixed'] ?? null) === null
                ? null
                : round((float) $params['minimum_fixed'], 2),
            self::PERCENT => ($params['minimum_pct'] ?? null) === null
                ? null
                : round(max(
                    $balance * (float) $params['minimum_pct'] / 100,
                    (float) ($params['minimum_floor'] ?? 0),
                ), 2),
            default => null,
        };
    }

    /**
     * The payment the simulation commits: what you plan to pay, never less
     * than what the card requires, and with neither, $fallback.
     */
    public static function resolve(array $params, float $balance, float $fallback = 0.0): float
    {
        $planned = ($params['minimum_payment'] ?? null) === null
            ? null
            : (float) $params['minimum_payment'];
        $required = self::required($params, $balance);

        if ($planned !== null) {
            return round(max($planned, $required ?? 0.0), 2);
        }

        return round($required ?? $fallback, 2);
    }

    /**
     * Whether resolve() answers with $fallback: the reader named no payment
     * and no minimum the card asks for.
     */
    public static function fallsBack(array $params, float $balance): bool
    {
        return ($params['minimum_payment'] ?? null) === null
            && self::required($params, $balance) === null;
    }

    /**
     * One clause for the plan card, or null when there is nothing to add —
     * said only when the requirement actually bites, since a minimum below the
     * payment changes no figure and would be noise on every row.
     */
    public static function notice(array $params, float $balance): ?string
    {
        $required = self::required($params, $balance);
        $planned = ($params['minimum_payment'] ?? null) === null
            ? null
            : (float) $params['minimum_payment'];

        if ($required === null || $planned === null || $required <= $planned) {
            return null;
        }

        return sprintf(
            'The card requires %s a month, more than the %s planned — the plan pays the larger.',
            Number::currency($required),
            Number::currency($planned),
        );
    }
}
