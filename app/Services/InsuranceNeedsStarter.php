<?php

namespace App\Services;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\Situation;
use App\Support\StarterLineItem;
use App\Support\UserClock;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * What the guided needs-analysis setup opens each step with.
 *
 * The `RetirementSpendEstimator` / `GoalTargetEstimator` mould: derive a figure
 * from the user's own records, and where there is nothing to derive from, say so
 * rather than inventing one. That second half is the rule, and it is what stops
 * this being a form with plausible defaults — a national-average funeral cost is
 * not a fact about this household, and a number on the screen reads as one
 * whether or not a caption disclaims it. See docs/help-rules.md.
 *
 * Every derived row is a row the user can check against something they can see
 * elsewhere in the app. Two kinds get nothing:
 *
 * - **Costs at death** — there is no record anywhere in Finuoso that implies a
 *   funeral bill, so both rows here arrive blank with a prompt.
 * - **Alternate income** — a surviving partner's salary is not in the app
 *   either. The one exception is the retirement drawdown, which is a real link.
 *
 * Ledger accounts fall out for free when Accounts is off: Account::visible()
 * matches nothing, so those rows are simply absent rather than broken.
 */
class InsuranceNeedsStarter
{
    public function __construct(private readonly RetirementSpendEstimator $spend) {}

    /**
     * The rows offered for one kind, in the order they should be read.
     *
     * @return list<StarterLineItem>
     */
    public function forKind(InsuranceLineItemKind $kind, ?Carbon $today = null): array
    {
        return match ($kind) {
            InsuranceLineItemKind::CostAtDeath => $this->costsAtDeath(),
            InsuranceLineItemKind::Liability => $this->liabilities(),
            InsuranceLineItemKind::OngoingCost => $this->ongoingCosts($today ?? UserClock::today()),
            InsuranceLineItemKind::Asset => $this->assets(),
            InsuranceLineItemKind::AlternateIncome => $this->alternateIncome(),
        };
    }

    /**
     * Nothing in the app implies either of these figures, so both arrive blank.
     *
     * They are offered at all because the hardest part of a needs analysis is
     * knowing what belongs in it, and a named empty row answers that without
     * pretending to answer the other question.
     *
     * @return list<StarterLineItem>
     */
    private function costsAtDeath(): array
    {
        return [
            new StarterLineItem(
                name: 'Final expenses',
                kind: InsuranceLineItemKind::CostAtDeath,
                growthPct: 3.0,
                prompt: 'Funeral, burial or cremation, and final medical bills. Costs vary widely by '
                    .'region — a price list from a local funeral home beats any rule of thumb.',
                checked: false,
            ),
            new StarterLineItem(
                name: 'Estate settlement',
                kind: InsuranceLineItemKind::CostAtDeath,
                growthPct: 3.0,
                prompt: 'Legal and probate costs, and any estate tax that would apply. Leave this blank '
                    .'if you have no idea — you can add it later.',
                checked: false,
            ),
        ];
    }

    /**
     * Every debt the user has told the app about, from both halves of the app
     * that hold one.
     *
     * A debt-advisor debt links to its own payoff schedule, which is the
     * accurate answer and needs no maintenance; a ledger credit card links to
     * its balance carried flat, which is the best available answer for something
     * with no schedule to follow.
     *
     * With no debt in the advisor there is nothing to link, which is not the
     * same as owing nothing, so the two debts a payout most often has to clear
     * are named with no figure, as the costs at death are.
     *
     * @return list<StarterLineItem>
     */
    private function liabilities(): array
    {
        $rows = [];
        $debts = DebtAccount::forUser()->open()->orderBy('name')->get();

        if ($debts->isEmpty()) {
            $rows[] = new StarterLineItem(
                name: 'Mortgage',
                kind: InsuranceLineItemKind::Liability,
                prompt: 'What is still owed on your home. Add the interest rate and the monthly principal and '
                    .'interest, and the balance falls each year as you pay it down. Without them it stays the same.',
                checked: false,
            );
            $rows[] = new StarterLineItem(
                name: 'Other loan',
                kind: InsuranceLineItemKind::Liability,
                prompt: 'A car loan, a student loan or a personal loan the family would have to clear. Add a '
                    .'row for each one.',
                checked: false,
            );
        }

        foreach ($debts as $debt) {
            $rows[] = new StarterLineItem(
                name: mb_substr($debt->name, 0, 60),
                kind: InsuranceLineItemKind::Liability,
                amount: (float) $debt->balance,
                link: InsuranceLineItemLink::DebtAccount,
                linkId: $debt->id,
                source: 'Follows this debt’s payoff schedule.',
            );
        }

        // The open debt already represents this ledger and carries its payoff schedule.
        $linked = $debts->pluck('account_id')->filter()->flip();
        foreach (Account::visible()->ordered()->get() as $account) {
            if (! $account->type->canBeOwed() || $linked->has($account->id)) {
                continue;
            }

            $owed = $account->currentBalance();

            // A card sitting at or below zero owes nothing today. Offering it
            // unticked rather than dropping it is the honest move: the reader
            // may know they will carry a balance even though they do not now.
            $rows[] = new StarterLineItem(
                name: mb_substr($account->name, 0, 60),
                kind: InsuranceLineItemKind::Liability,
                amount: max(0.0, -$owed),
                link: InsuranceLineItemLink::Account,
                linkId: $account->id,
                source: 'Follows this account’s balance.',
                checked: $owed < 0,
            );
        }

        return $rows;
    }

    /**
     * The household's own annual expenses, plus the two prompts that catch what
     * a budget does not hold.
     *
     * The figure comes from RetirementSpendEstimator::groupSpend(), which is the
     * waterfall this question already has an answer for — what has actually been
     * tracked, else what is budgeted, else the bare category groups at zero —
     * and is shared rather than reimplemented so the two features cannot end up
     * quoting different totals for the same household. It answers monthly; this
     * question is annual.
     *
     * @return list<StarterLineItem>
     */
    private function ongoingCosts(Carbon $today): array
    {
        ['source' => $source, 'year' => $year, 'groups' => $groups] = $this->spend->groupSpend($today);

        // Childcare the household already pays for is its own need, with its
        // own last year, so it is taken out of the living-expenses figure and
        // put on the Childcare row instead. Left in both, it would be counted
        // twice; left only in living expenses, it would run to the end of the
        // scenario instead of stopping when the youngest no longer needs it.
        $childcare = round($this->spend->conceptSpend($today, 'childcare') * 12, 2);
        // Tax marked as coming out of a paycheck stops with that paycheck, so it
        // is not a cost the family carries on with.
        $tax = $this->spend->paycheckTax($today);
        $taxed = round(array_sum(array_column($tax, 'monthly')) * 12, 2);
        $annual = round(array_sum($groups) * 12 - $childcare - $taxed, 2);
        $childcareNote = $childcare > 0
            ? ' It leaves out your childcare spending, which has its own row below; if you untick that row, add it back here.'
            : '';
        $taxNote = $taxed > 0
            ? ' It leaves out '.Arr::join(array_merge(...array_values(array_column($tax, 'names'))), ', ', ' and ')
                .', since tax on your pay stops with it.'
            : '';

        $situation = Situation::current();
        $youngest = $situation->childrenUnder(18, $today->year);
        $youngest = $youngest === [] ? null : max($youngest);

        $rows = [
            new StarterLineItem(
                name: 'Household living expenses',
                kind: InsuranceLineItemKind::OngoingCost,
                amount: $annual > 0 ? $annual : null,
                growthPct: 3.0,
                source: $annual > 0 ? $this->spendSource($source, $year) : null,
                prompt: $annual > 0
                    // The adjustment is left to the reader rather than applied,
                    // because the right fraction is a household fact and any
                    // constant here would be this service inventing one.
                    ? 'This is what the whole household spends today. Adjust it down for the costs '
                        .'that go away — but not by one person’s full share, since rent and utilities do not halve.'
                        .$childcareNote.$taxNote
                    : 'What the surviving household would still spend each year. Your budget’s annual '
                        .'expense total is a good starting point.',
                checked: $annual > 0,
            ),
            new StarterLineItem(
                name: 'Childcare',
                kind: InsuranceLineItemKind::OngoingCost,
                amount: $childcare > 0 ? $childcare : null,
                growthPct: 3.0,
                source: $childcare > 0 ? $this->spendSource($source, $year) : null,
                // The wizard has no year fields; the row's year window is set
                // afterwards, in the needs grid's line-item editor.
                prompt: 'Care the surviving parent would have to pay for. Once it is added, edit the row '
                    .'on the Needs Analysis tab and give it a last year, so it stops when the youngest '
                    .'no longer needs it.'
                    // The years, not a last year chosen for them: when care stops
                    // being needed is the household's call.
                    .($youngest === null ? '' : ' Your youngest, born in '.$youngest.', turns 13 in '
                        .($youngest + 13).' and 18 in '.($youngest + 18).'.'),
                checked: $childcare > 0,
            ),
            new StarterLineItem(
                name: 'Health insurance',
                kind: InsuranceLineItemKind::OngoingCost,
                growthPct: 5.0,
                prompt: 'Premiums the family would take on if an employer plan ended. Medical costs '
                    .'usually inflate faster than everything else, hence the higher growth rate.',
                checked: false,
            ),
        ];

        // Someone who has said they have no child under 18 is not asked about
        // childcare, unless they are paying for some. Never said keeps the row.
        if ($situation->child_birth_years !== null && $youngest === null && $childcare <= 0) {
            $rows = array_values(array_filter($rows, fn (StarterLineItem $row) => $row->name !== 'Childcare'));
        }

        return $rows;
    }

    /**
     * Money already on hand: the retirement pot, and every ledger account that
     * can hold a positive balance.
     *
     * @return list<StarterLineItem>
     */
    private function assets(): array
    {
        $rows = [];

        if (RetirementAccount::forUser()->exists()) {
            $rows[] = new StarterLineItem(
                name: 'Retirement savings',
                kind: InsuranceLineItemKind::Asset,
                amount: (float) RetirementAccount::forUser()->sum('balance'),
                link: InsuranceLineItemLink::RetirementTotal,
                source: 'Follows the projected value of every retirement account.',
            );
        }

        // A ledger linked to a retirement account is already inside the row above,
        // so a row of its own would count the money twice and understate the need.
        // See the ledger link rule in docs/retirement-rules.md.
        foreach (Account::visible()->doesntHave('retirementAccount')->ordered()->get() as $account) {
            if (! $account->type->canBeAsset()) {
                continue;
            }

            $balance = $account->currentBalance();

            $rows[] = new StarterLineItem(
                name: mb_substr($account->name, 0, 60),
                kind: InsuranceLineItemKind::Asset,
                amount: max(0.0, $balance),
                link: InsuranceLineItemLink::Account,
                linkId: $account->id,
                source: 'Follows this account’s balance.',
                checked: $balance > 0,
            );
        }

        $rows[] = new StarterLineItem(
            name: 'Sale of home',
            kind: InsuranceLineItemKind::Asset,
            prompt: 'If the family would move somewhere smaller, the money that frees up. Enter what '
                .'would be left over, not the sale price.',
            checked: false,
        );

        return $rows;
    }

    /**
     * A surviving salary is nowhere in this app, so the only derived row here is
     * the retirement drawdown — and that one needs a plan to know when it starts.
     *
     * @return list<StarterLineItem>
     */
    private function alternateIncome(): array
    {
        $rows = [
            new StarterLineItem(
                name: 'Surviving partner’s income',
                kind: InsuranceLineItemKind::AlternateIncome,
                growthPct: 2.0,
                prompt: 'What they earn now, or what they would earn if they returned to work. This row '
                    .'usually cancels most of the household living expenses above, so it is worth '
                    .'getting roughly right.',
                checked: false,
            ),
            new StarterLineItem(
                name: 'Survivor benefits',
                kind: InsuranceLineItemKind::AlternateIncome,
                growthPct: 2.0,
                prompt: 'Social Security survivor benefits or a pension that continues. If it does not '
                    .'begin straight away, edit the row on the Needs Analysis tab once it is added and '
                    .'give it a first year.',
                checked: false,
            ),
        ];

        // No partner, no partner's income. Survivor benefits stay: children draw them.
        if (Situation::current()->hasPartner() === false) {
            array_shift($rows);
        }

        // Needs both a plan and accounts: without the plan there is no retirement
        // year, and the projector reads this as a broken link rather than a zero.
        if (RetirementPlan::forUser()->exists() && RetirementAccount::forUser()->exists()) {
            $rows[] = new StarterLineItem(
                name: 'Retirement drawdown',
                kind: InsuranceLineItemKind::AlternateIncome,
                amount: 0.0,
                link: InsuranceLineItemLink::RetirementIncome,
                source: 'Nothing until you retire, then a share of the projected balance each year.',
                checked: false,
            );
        }

        return $rows;
    }

    /** Names the waterfall tier the household figure came from, in the reader's terms. */
    private function spendSource(string $source, ?int $year): string
    {
        return match (true) {
            $year !== null && $source === 'tracked' => "From what you tracked in {$year}.",
            $year !== null => "From your {$year} budget.",
            default => 'From your own categories.',
        };
    }
}
