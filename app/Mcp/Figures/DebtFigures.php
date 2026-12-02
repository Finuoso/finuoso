<?php

namespace App\Mcp\Figures;

use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The debts and the current course, restated, and the course at a different
 * monthly amount.
 *
 * Inputs are loaded as BuildsDebtContext loads them — open debts only, the one
 * settings row or its defaults — and projected through DebtPlanProjector with
 * no plan, which is "Current course" on the Overview (docs/debt-rules.md).
 * A plan is a proposal until applied, so none is read here.
 *
 * **A what-if moves an unsaved copy of the settings row.** `monthly_pool` is
 * the course's monthly amount (extra_payment is retired); the engine floors a
 * figure under the committed minimums to them, and `minimum_monthly` says so.
 * One simulation each, the same cost as the page.
 */
class DebtFigures
{
    public function __construct(private DebtPlanProjector $projector) {}

    /** @return array<string, mixed>|null null when the user has no open debts */
    public function overview(): ?array
    {
        [$debts, $settings] = $this->load();

        if ($debts->isEmpty()) {
            return null;
        }

        $today = Carbon::today();
        $strategies = $this->projector->strategies(null, $debts, $settings, $today);

        return [
            'debts' => $debts->map(fn (DebtAccount $debt) => [
                'name' => $debt->name,
                'balance' => Money::plain($debt->balance),
                'apr_pct' => (float) $debt->apr_pct,
                'current_apr_pct' => round($debt->currentApr($today), 2),
                'promo_ends_on' => $debt->promo_ends_on?->toDateString(),
                'minimum_payment' => Money::plain($debt->minimum_payment),
                'pay_by_date' => $debt->pay_by_date?->toDateString(),
            ])->values()->all(),
            'course' => $this->course($this->projector->project(null, $debts, $settings, $today)),
            'avalanche_vs_snowball' => [
                // Null when either order never pays off: there is no saving to name.
                'interest_saved_by_avalanche' => $strategies['interest_saved_by_avalanche'] === null
                    ? null : Money::plain($strategies['interest_saved_by_avalanche']),
                'months_saved_by_avalanche' => $strategies['months_saved_by_avalanche'],
            ],
        ];
    }

    /** @return array{current: array<string, mixed>, what_if: array<string, mixed>}|null */
    public function at(float $monthlyAmount): ?array
    {
        [$debts, $settings] = $this->load();

        if ($debts->isEmpty()) {
            return null;
        }

        $moved = clone $settings;
        $moved->monthly_pool = $monthlyAmount;

        return [
            'current' => $this->course($this->projector->project(null, $debts, $settings)),
            'what_if' => $this->course($this->projector->project(null, $debts, $moved)),
        ];
    }

    /** @return array{0: Collection<int, DebtAccount>, 1: DebtPlanSetting} */
    private function load(): array
    {
        return [
            DebtAccount::forUser()->open()->with(['category', 'account'])->orderByDesc('apr_pct')->get(),
            DebtPlanSetting::forUser()->first() ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]),
        ];
    }

    /**
     * @param  array<string, mixed>  $projection
     * @return array<string, mixed>
     */
    private function course(array $projection): array
    {
        $money = fn ($value) => $value === null ? null : Money::plain($value);

        return [
            'monthly_amount' => Money::plain($projection['monthly_total']),
            'minimum_monthly' => Money::plain($projection['committed_total']),
            'pays_off' => ! $projection['never_pays_off'],
            'debt_free' => $projection['never_pays_off'] ? null : $projection['debt_free_date'],
            'months' => $projection['never_pays_off'] ? null : (int) $projection['months'],
            'total_interest' => $money($projection['total_interest']),
            'total_cost' => $money($projection['total_cost']),
            'new_charges_modeled' => $money($projection['total_charged']),
            'monthly_increase_needed' => $money($projection['monthly_increase_needed']),
            'charge_reduction_needed' => $money($projection['charge_reduction_needed']),
            'payoff_order' => collect($projection['payoffs'])->sortBy('month')->map(fn (array $p) => [
                'name' => $p['name'],
                'paid_off' => $p['date'],
                'month' => (int) $p['month'],
                'first_payment' => Money::plain($p['monthly_payment']),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> one course, shared by both tools' output schemas */
    public static function courseSchema(JsonSchema $schema): array
    {
        return [
            'monthly_amount' => $schema->string(),
            'minimum_monthly' => $schema->string()->description('Every debt\'s own minimum or pay-by requirement; a lower monthly amount is raised to this.'),
            'pays_off' => $schema->boolean(),
            'debt_free' => $schema->string()->nullable()->description('Month and year, e.g. "Mar 2029".'),
            'months' => $schema->integer()->nullable(),
            'total_interest' => $schema->string()->nullable(),
            'total_cost' => $schema->string()->nullable()->description('Interest plus fees; null when the debts never pay off.'),
            'new_charges_modeled' => $schema->string()->nullable(),
            'monthly_increase_needed' => $schema->string()->nullable(),
            'charge_reduction_needed' => $schema->string()->nullable(),
            'payoff_order' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'paid_off' => $schema->string(),
                'month' => $schema->integer(),
                'first_payment' => $schema->string(),
            ])),
        ];
    }
}
