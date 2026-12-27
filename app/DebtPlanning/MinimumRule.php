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
 * rather than modeled. A blank *planned* payment is what the balances that
 * moved already cost each month, the rule the offer analyzer uses for the new
 * card too, and it is held to the requirement like a typed one: a card that
 * asks for $25 does not cut a $150 payment to $25.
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
            // Blank means what the balances that moved already cost.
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
     * The payment the simulation commits: what you plan to pay, or $fallback
     * where you did not say, never less than what the card requires.
     */
    public static function resolve(array $params, float $balance, float $fallback = 0.0): float
    {
        $planned = ($params['minimum_payment'] ?? null) === null
            ? $fallback
            : (float) $params['minimum_payment'];

        return round(max($planned, self::required($params, $balance) ?? 0.0), 2);
    }

    /**
     * One clause for the plan card, or null when there is nothing to add —
     * said only when the requirement actually bites, since a minimum below the
     * payment changes no figure and would be noise on every row.
     *
     * @param  float|null  $fallback  what a blank payment comes to, where the caller has one
     */
    public static function notice(array $params, float $balance, ?float $fallback = null): ?string
    {
        $required = self::required($params, $balance);
        $typed = ($params['minimum_payment'] ?? null) !== null;
        $planned = $typed ? (float) $params['minimum_payment'] : $fallback;

        if ($required === null || $planned === null || $required <= $planned) {
            return null;
        }

        return sprintf(
            'The card requires %s a month, more than the %s %s — the plan pays the larger.',
            Number::currency($required),
            Number::currency($planned),
            $typed ? 'planned' : 'that moves to it',
        );
    }
}
