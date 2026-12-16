<?php

namespace App\DebtPlanning;

use App\Enums\OfferKind;
use App\Models\DebtAccount;
use App\Wizards\Carry;
use App\Wizards\WizardSequence;
use Illuminate\Support\Collection;

/**
 * The offer analyzer's walk-through: an intro that asks which kind of offer,
 * one screen per OfferStep, and the analysis itself as the review.
 *
 * It writes nothing, and it does not judge either. Every screen reads the
 * posted state **leniently** and carries it on as the strings that were typed:
 * an unknown kind falls back to a transfer, a balance that is not the reader's
 * own is dropped, and a figure is never parsed here. The strict reading is
 * TransferAnalyzerController::analyze(), the same one the single form has
 * always posted to, so the two ways in cannot disagree about what is valid.
 * The mechanics are App\Wizards (docs/wizard-rules.md); this says what the
 * steps are and what each carries.
 */
final class OfferWizard
{
    /** Every scalar field the analyzer takes, with the value a fresh offer starts at. */
    public const DEFAULTS = [
        'offer_kind' => 'balance_transfer',
        'name' => '',
        'lump_sum' => '',
        'fee_pct' => '3',
        'fee_min' => '',
        'fee_max' => '',
        'credit_limit' => '',
        'promo_months' => '12',
        'promo_apr_pct' => '0',
        'term_months' => '36',
        'goto_apr_pct' => '',
        'deferred_interest' => '0',
    ];

    /** Fields only one kind posts, as the single form's disabled fieldsets decide. */
    private const ONLY = [
        'credit_limit' => OfferKind::BalanceTransfer,
        'promo_months' => OfferKind::BalanceTransfer,
        'promo_apr_pct' => OfferKind::BalanceTransfer,
        'deferred_interest' => OfferKind::BalanceTransfer,
        'term_months' => OfferKind::ConsolidationLoan,
    ];

    public static function sequence(OfferKind $kind): WizardSequence
    {
        return WizardSequence::of(array_map(fn (OfferStep $step) => [
            'payload' => $step,
            'label' => $step->label($kind),
        ], OfferStep::cases()));
    }

    /** Where a step sits in the sequence: the intro is 0, so the first step is 1. */
    public static function index(OfferStep $step): int
    {
        return array_search($step, OfferStep::cases(), true) + 1;
    }

    public static function kind(array $state): OfferKind
    {
        return OfferKind::tryFrom((string) ($state['offer_kind'] ?? '')) ?? OfferKind::BalanceTransfer;
    }

    /**
     * Posted fields as the walk-through's state.
     *
     * Sources come back keyed by the debt's place in `$debts`, the index the
     * single form gives each checkbox row, so a row reads the same in both.
     * Absent scalars take their default, since every screen carries every field
     * and only a fresh start posts none.
     *
     * @param  array<string, mixed>  $posted
     * @param  Collection<int, DebtAccount>  $debts
     * @return array<string, mixed>
     */
    public static function read(array $posted, Collection $debts): array
    {
        $state = [];

        foreach (self::DEFAULTS as $field => $default) {
            $value = $posted[$field] ?? null;
            $state[$field] = is_scalar($value) ? mb_substr(trim((string) $value), 0, 60) : $default;
        }

        $state['offer_kind'] = self::kind($state)->value;
        $state['deferred_interest'] = in_array($state['deferred_interest'], ['1', 'on', 'true'], true) ? '1' : '0';

        $index = $debts->values()->mapWithKeys(fn (DebtAccount $d, int $i) => [$d->id => $i]);
        $sources = [];

        foreach ((array) ($posted['sources'] ?? []) as $row) {
            $id = is_array($row) && is_scalar($row['debt_id'] ?? null) ? (int) $row['debt_id'] : 0;

            if (! $index->has($id)) {
                continue;
            }

            $amount = $row['amount'] ?? '';
            $sources[$index[$id]] = [
                'debt_id' => $id,
                'amount' => is_scalar($amount) ? mb_substr(trim((string) $amount), 0, 20) : '',
            ];
        }

        ksort($sources);
        $state['sources'] = $sources;

        return $state;
    }

    /**
     * The hidden fields a screen carries: everything except what it renders.
     *
     * `$final` is the last screen, which posts to the analysis itself, so it
     * leaves out the other kind's fields as the single form's disabled
     * fieldsets do. Every earlier screen keeps them, so switching the kind back
     * on the intro finds what was typed.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $rendered
     * @return array<string, string>
     */
    public static function carry(array $state, array $rendered, bool $final = false): array
    {
        $kind = self::kind($state);
        $fields = [];

        foreach ($state as $field => $value) {
            if (in_array($field, $rendered, true)) {
                continue;
            }

            if ($final && isset(self::ONLY[$field]) && self::ONLY[$field] !== $kind) {
                continue;
            }

            $fields += is_array($value) ? Carry::fields($field, $value) : [$field => (string) $value];
        }

        return $fields;
    }
}
