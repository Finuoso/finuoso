<?php

namespace App\Enums;

use App\Modules\LifeInsuranceModule;
use App\Support\CurrentUser;

/**
 * Where a savings goal's target amount is worked out from.
 *
 * A target amount has always been a number the user invents, and for the
 * commonest goals the app already holds the figure they would be inventing it
 * from: an emergency fund is N months of their own tracked expenses, a sinking
 * fund is the annual budget for the line it covers. This enum names those
 * recipes. The `DebtBudgetReconciler` move, applied to savings.
 *
 * **A source is a recipe, not a resolver.** `savings_goals.target_amount` stays
 * NOT NULL and stays authoritative; a source records how the stored figure was
 * arrived at so it can be *revised* rather than merely replaced, and so
 * something can notice when the world has moved away from it. See the
 * derived-target rule in docs/savings-goal-rules.md for why this is the
 * opposite call from retirement_plans.target_amount.
 *
 * `params()` declares the shape a source's parameters take and is the **only**
 * place that shape is written — the modal's controls, the estimator's reads and
 * the controller's validation all resolve through it. Ownership rules
 * (this user's category, this user's debts) are deliberately *not* here: they
 * need CurrentUser, which would make an enum method throw for a console command
 * or a guest, and the controller already composes exactly that kind of rule for
 * `account_ids`. Same division as InsuranceLineItemController and
 * InsuranceLineItemLink::forKind().
 */
enum GoalTargetSource: string
{
    /** N months of the user's own monthly expenses — the emergency fund. */
    case MonthsOfExpenses = 'months_of_expenses';

    /** One budget line's annual amount — the sinking fund (car insurance, property tax). */
    case AnnualBudget = 'annual_budget';

    /** A bill's next payment, and the day it is due. */
    case NextBill = 'next_bill';

    /**
     * What is still owed across the debts — saving up to clear them outright.
     *
     * Only the cheaper move while the debt costs less than the cash earns, which
     * in practice means an unexpired promotional rate; `App\Support\SavingsVersusDebt`
     * is the verdict that says so at the moment of choosing.
     */
    case DebtBalances = 'debt_balances';

    /** A scenario's current life-insurance coverage gap — the cover you decline, you hold. */
    case InsuranceGap = 'insurance_gap';

    /**
     * The optional tool a source reads from, or null for one built on the core.
     * A source whose tool is off is not offered, is refused on save, and freezes
     * on a goal that already carries it (GoalTargetEstimator::refresh()) — the
     * figure a hidden tool computes must not go on moving a visible target.
     */
    public function module(): ?string
    {
        return match ($this) {
            self::InsuranceGap => LifeInsuranceModule::KEY,
            default => null,
        };
    }

    public function isAvailable(): bool
    {
        return $this->module() === null || CurrentUser::moduleEnabled($this->module());
    }

    /** @return list<self> the sources this user may pick, in declaration order */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $source) => $source->isAvailable()));
    }

    public function label(): string
    {
        return match ($this) {
            self::MonthsOfExpenses => 'Months of expenses',
            self::AnnualBudget => 'A year of one budget line',
            self::NextBill => 'The next payment on a bill',
            self::DebtBalances => 'Clearing a debt outright',
            self::InsuranceGap => 'My life-insurance shortfall',
        };
    }

    /**
     * What this source *is*, in the user's terms.
     *
     * Drawn under the goal modal's source picker and swapped as the selection
     * changes, carried to the browser as a data attribute so no Blade or JS
     * holds a copy — the shape InsuranceLineItemLink::description() already has.
     */
    public function description(): string
    {
        return match ($this) {
            self::MonthsOfExpenses => 'Your emergency fund: how many months you could cover if the money stopped. Worked out from what you actually spend — your tracked months where you have them, your budget otherwise.',
            self::AnnualBudget => 'A sinking fund for something that arrives once a year: the target is what you have budgeted for that line over a whole year, so setting aside a twelfth of it each month arrives on time.',
            self::NextBill => 'For a bill that comes a few times a year or less, from your Bills page. The target is its next payment and the date is the day it is due. When the bill is paid or its price changes, the goal offers the new amount and date.',
            self::DebtBalances => 'For a debt on a promotional rate you need to clear before it expires: the target is the total still owed, so the goal is funded at the moment you could pay it off. On an ordinary rate, paying the balance down as you go costs less than saving the same money beside it — pick the debts and this will tell you which case you are in.',
            self::InsuranceGap => 'What your needs analysis says you are short of cover for this year. A large figure by nature — this is the cover you would otherwise buy, held instead.',
        };
    }

    /**
     * What this source's stored basis *is*, as the words that follow the figure.
     *
     * The goal card prints "$X <this> when you set it" for every unmultiplied
     * source, and for a while it printed the literal "a year" for all of them —
     * true of the sinking fund it was written for, and nonsense on the other two
     * ("$10,000.00 a year" for a card balance). Not a `basisNoun` from
     * GoalTargetRecommendation: that one describes a figure the estimator just
     * computed and names the debts it counted, while this describes the stored
     * basis with no live reading in hand.
     *
     * `MonthsOfExpenses` has no phrase because it is the multiplied case and the
     * card spells its working out in full instead.
     */
    public function basisSuffix(): ?string
    {
        return match ($this) {
            self::MonthsOfExpenses => null,
            self::AnnualBudget => 'a year',
            self::NextBill => 'a payment',
            self::DebtBalances => 'owed',
            self::InsuranceGap => 'of shortfall',
        };
    }

    /**
     * Whether the target is the basis multiplied by a count, or the basis itself.
     *
     * Only the emergency fund multiplies. A sinking fund's target *is* the
     * annual figure — asking for "two years of car insurance" is a different
     * goal, not a dial on this one.
     */
    public function multiplied(): bool
    {
        return $this === self::MonthsOfExpenses;
    }

    /**
     * Validation rules for this source's parameters, keyed by parameter name.
     *
     * Keys are bare (`months`, not `target_params.months`) so the caller owns
     * the prefix — the controller nests them under `target_params`, and the
     * modal names its inputs to match.
     *
     * @return array<string, list<string>>
     */
    public function params(): array
    {
        return match ($this) {
            self::MonthsOfExpenses => [
                'months' => ['required', 'integer', 'min:1', 'max:36'],
                // Absent means every expense group, which is the ordinary
                // answer. A list narrows the basis to the groups the user calls
                // essential, and is why groupSpend() is read per group rather
                // than as one total.
                'groups' => ['nullable', 'array'],
                'groups.*' => ['string', 'max:40'],
                // The emergency-fund ladder: the starter cushion kept while a
                // debt at 15% or more is paid down, and whether to hold a month
                // of these expenses instead. Both optional — blank is "not
                // decided", which the emergency-cushion nudge asks about.
                'cushion' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'hold_month' => ['nullable', 'boolean'],
                // Leave tax on income out of the month: it stops with the pay.
                'skip_income_tax' => ['nullable', 'boolean'],
            ],
            self::AnnualBudget => [
                // Exactly one of the two, enforced by the controller: a category
                // is one line, a group is every line under a heading.
                'category_id' => ['nullable', 'integer'],
                'group_name' => ['nullable', 'string', 'max:40'],
            ],
            self::NextBill => ['bill_id' => ['required', 'integer']],
            // Absent means every debt, which is the ordinary answer; a list
            // narrows it to the ones the reader means to clear.
            self::DebtBalances => [
                'debt_ids' => ['nullable', 'array'],
                'debt_ids.*' => ['integer'],
            ],
            self::InsuranceGap => [
                'scenario_id' => ['required', 'integer'],
            ],
        };
    }

    /**
     * Whether this source needs the ledger switched on.
     *
     * **None of them do**, and the two that touch account-shaped data are worth
     * stating rather than assuming. The budget sources read budgets and tracking
     * entries, which are not accounts at all. `DebtBalances` reads
     * debt_accounts.balance, a stored column on the debt advisor's own model,
     * never a ledger balance. And `InsuranceGap` runs a projection whose pools
     * include accounts — but they arrive through Account::visible(), which
     * already matches nothing when the ledger is off, so the projection degrades
     * to the zero-accounts path every insurance page already takes.
     */
    public function requiresAccounts(): bool
    {
        return false;
    }
}
