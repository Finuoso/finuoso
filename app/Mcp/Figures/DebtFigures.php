<?php

namespace App\Mcp\Figures;

use App\Enums\PaymentTier;
use App\Enums\RolloverScope;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Services\DebtPlanProjector;
use App\Services\PaymentCapacityService;
use App\Services\PromoOutlook;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\PaymentCapacity;
use App\Support\PromoGoals;
use App\Support\UserClock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
 *
 * **What pays for a monthly amount is PaymentCapacityService's answer**, asked
 * of the whole portfolio as every page asks it (the payment-capacity rule in
 * docs/debt-rules.md), and restated tier by tier. A savings tier is described
 * and never called affordable: only the two income tiers are funded(), the line
 * the offer analyzer's best move is drawn on.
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

        $today = UserClock::today();
        $strategies = $this->projector->strategies(null, $debts, $settings, $today);

        return [
            'debts' => $debts->map(fn (DebtAccount $debt) => [
                'name' => $debt->name,
                'balance' => Money::plain($debt->balance),
                'apr_pct' => (float) $debt->apr_pct,
                'current_apr_pct' => round($debt->currentApr($today), 2),
                'promo_ends_on' => $debt->promo_ends_on?->toDateString(),
                'minimum_payment' => Money::plain($debt->minimum_payment),
                'regular_payment_only' => (bool) $debt->regular_payment_only,
                'pay_by_date' => $debt->pay_by_date?->toDateString(),
            ])->values()->all(),
            'course' => $this->course($course = $this->projector->project(null, $debts, $settings, $today)),
            'high_interest_apr_pct' => $settings->highInterestApr(),
            'promotional_rates' => array_map(fn (array $promo) => [
                'name' => $promo['debt']->name,
                'ends_on' => $promo['ends_on']->toDateString(),
                'interest_is_deferred' => (bool) $promo['debt']->deferred_interest,
                'status' => $promo['status']->value,
                'savings_goal' => $promo['goal']?->name,
                'left_at_deadline' => Money::plain($promo['left']),
                'charged_at_once' => Money::plain($promo['charged']),
                'payment_to_clear' => Money::plain($promo['pay']),
                'monthly_saving_to_clear' => Money::plain($promo['save']),
            ], app(PromoOutlook::class)->of($debts, $course, $today)),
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
        $whatIf = $this->projector->project(null, $debts, $moved);

        return [
            'current' => $this->course($this->projector->project(null, $debts, $settings)),
            'what_if' => $this->course($whatIf),
            'funding' => self::funding(
                app(PaymentCapacityService::class)->for($debts),
                (float) $whatIf['monthly_total'],
                $whatIf['never_pays_off'] ? null : (int) $whatIf['months'],
            ),
        ];
    }

    /** @return array<string, mixed>|null null when the user has no open debts */
    public function capacity(?float $monthlyAmount): ?array
    {
        [$debts, $settings] = $this->load();

        if ($debts->isEmpty()) {
            return null;
        }

        $capacity = app(PaymentCapacityService::class)->for($debts);
        $course = null;

        if ($monthlyAmount !== null) {
            $moved = clone $settings;
            $moved->monthly_pool = $monthlyAmount;
            $course = $this->projector->project(null, $debts, $moved);
        }

        return [
            'capacity' => self::capacityFigures($capacity),
            'at' => $course === null ? null : [
                'monthly_amount' => Money::plain($course['monthly_total']),
                'pays_off' => ! $course['never_pays_off'],
                'funding' => self::funding($capacity, (float) $course['monthly_total'],
                    $course['never_pays_off'] ? null : (int) $course['months']),
            ],
        ];
    }

    /** @return array<string, mixed> PaymentCapacity, field by field */
    public static function capacityFigures(PaymentCapacity $capacity): array
    {
        $money = fn (?float $value) => $value === null ? null : Money::plain($value);

        return [
            'budget_year' => $capacity->year,
            'minimums' => Money::plain($capacity->committed),
            'debt_budget_headroom' => $money($capacity->debtBudget),
            'unallocated_income' => $money($capacity->unallocated),
            'debt_lines_short_by' => Money::plain($capacity->shortfall),
            'budget_ceiling' => Money::plain($capacity->budgetCeiling()),
            'income_ceiling' => Money::plain($capacity->fundedCeiling()),
            'savings' => $money($capacity->savings),
            'savings_past_target' => $money($capacity->savingsPastTarget),
            'savings_in_goals' => $money($capacity->savingsInGoals()),
            'budget_can_tell' => ! $capacity->blind(),
            'missing' => collect($capacity->missing)->map(fn (string $reason, string $tier) => [
                'tier' => PaymentTier::from($tier)->label(),
                'reason' => $reason,
            ])->values()->all(),
        ];
    }

    /**
     * Which pool pays for a monthly amount kept up for $months (null: the
     * debts never clear, so no stock lasts), or null when the budget has
     * nothing to say — PaymentAffordability's blind case, which no tier may
     * stand in for.
     *
     * @return array<string, mixed>|null
     */
    public static function funding(PaymentCapacity $capacity, float $payment, ?int $months): ?array
    {
        if ($capacity->blind()) {
            return null;
        }

        $tier = $capacity->tierAt($payment, $months);

        return [
            'tier' => $tier->value,
            'tier_label' => $tier->label(),
            'paid_from_income' => $tier->funded(),
            'from_savings_monthly' => Money::plain($capacity->drawAt($payment)),
            'savings_last_months' => $capacity->runwayMonths($payment),
            'months_before_goal_money' => $capacity->goalFreeMonths($payment),
        ];
    }

    /** @return array{0: Collection<int, DebtAccount>, 1: DebtPlanSetting} */
    private function load(): array
    {
        return [
            PromoGoals::onto(DebtAccount::forUser()->open()->with(['category', 'account'])->orderByDesc('apr_pct')->get()),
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
            'on_regular_payments' => array_map(fn (array $loan) => [
                'name' => $loan['name'],
                'monthly_payment' => Money::plain($loan['monthly_payment']),
                'paid_off' => $loan['date'],
                'total_interest' => $money($loan['total_interest']),
            ], $projection['kept']),
            'finished_payments_go_to' => $projection['scope']->value,
            'left_to_save_monthly' => Money::plain($projection['idle_now']),
            'high_interest_clear' => $projection['high_cleared_date'],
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

    /** @return array<string, mixed> */
    public static function capacitySchema(JsonSchema $schema): array
    {
        return [
            'budget_year' => $schema->integer(),
            'minimums' => $schema->string()->description('What the open debts already require each month.'),
            'debt_budget_headroom' => $schema->string()->nullable()->description('Budgeted to the debt categories beyond the minimums; null when no debt is linked to a budgeted category.'),
            'unallocated_income' => $schema->string()->nullable()->description('Monthly income the budget assigns to nothing, after any minimums the debt lines do not cover; can be negative. Null with no budget.'),
            'debt_lines_short_by' => $schema->string()->description('How far the debt categories fall below the minimums.'),
            'budget_ceiling' => $schema->string()->description('The most payable from what the budget gives the debts.'),
            'income_ceiling' => $schema->string()->description('The most payable out of income at all; above it, savings are drawn down.'),
            'savings' => $schema->string()->nullable()->description('Everything saved in savings goals; null with no goals.'),
            'savings_past_target' => $schema->string()->nullable()->description('The part saved beyond every goal\'s target.'),
            'savings_in_goals' => $schema->string()->nullable()->description('The part a goal is still counting on.'),
            'budget_can_tell' => $schema->boolean()->description('False when there is no budget to judge any amount against.'),
            'missing' => $schema->array()->items($schema->object([
                'tier' => $schema->string(),
                'reason' => $schema->string(),
            ])),
        ];
    }

    /** @return array<string, mixed> */
    public static function fundingSchema(JsonSchema $schema): array
    {
        return [
            'tier' => $schema->string()->enum(array_column(PaymentTier::cases(), 'value')),
            'tier_label' => $schema->string(),
            'paid_from_income' => $schema->boolean()->description('True for the two income tiers; a savings tier draws a balance down.'),
            'from_savings_monthly' => $schema->string(),
            'savings_last_months' => $schema->integer()->nullable()->description('Months all savings would cover the draw; null when nothing is drawn.'),
            'months_before_goal_money' => $schema->integer()->nullable()->description('Months before the draw reaches money a goal is counting on.'),
        ];
    }

    /** @return array<string, mixed> one course, shared by both tools' output schemas */
    public static function courseSchema(JsonSchema $schema): array
    {
        return [
            'monthly_amount' => $schema->string(),
            'minimum_monthly' => $schema->string()->description('Every debt\'s own minimum or pay-by requirement; a lower monthly amount is raised to this.'),
            'on_regular_payments' => $schema->array()->items($schema->object([
                'name' => $schema->string(),
                'monthly_payment' => $schema->string(),
                'paid_off' => $schema->string()->nullable(),
                'total_interest' => $schema->string()->nullable(),
            ]))->description('Loans the user keeps to their regular payment, paid on top of monthly_amount. The course\'s dates and interest leave them out, unless every debt is one.'),
            'finished_payments_go_to' => $schema->string()->enum(array_column(RolloverScope::cases(), 'value'))
                ->description('Where a finished debt\'s payment goes: "all" debts, only "high" interest ones, or "none" of them, which leaves it to save.'),
            'left_to_save_monthly' => $schema->string()->description('The part of the monthly amount no debt is sent this month.'),
            'high_interest_clear' => $schema->string()->nullable()->description('When the last debt at or above the user\'s high-interest rate is paid off.'),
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
