<?php

namespace App\Guidance\Rules;

use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\User;
use App\Support\CategoryMatcher;
use Illuminate\Support\Collection;

/**
 * A mortgage or car loan with nothing beside it: net worth counts the loan in
 * full and not the home or car it bought, so a $250,000 mortgage reads as
 * −$250,000 (docs/asset-rules.md). An adoption rule for assets
 * (docs/guidance-framework.md): the evidence is the loan's own name, or the
 * name of the budget line that pays it.
 *
 * Names only, matched inside the name rather than whole ("Chase Mortgage",
 * "Civic car loan"), because a debt is named by the reader and rarely just
 * "Mortgage". A debt whose name says neither is left alone: the rule never
 * guesses what a loan paid for.
 *
 * It speaks about a debt, as the debt family does, but about a question none of
 * them asks: they are about what is owed and when it is paid, this is about
 * what the loan bought. It is Info and annual, and late in the order, so it
 * never stands in front of one of them. The CTA opens that debt's own modal
 * with *What this loan pays for* shown (the arrival rule, focus `asset`).
 */
class DebtWithoutAssetRule extends GuidanceRule
{
    /** Fragments of a normalized name (CategoryMatcher::normalize) that mean a home or a vehicle. */
    public const SECURED_FRAGMENTS = [
        'mortgage', 'homeloan', 'homeequity', 'heloc',
        'autoloan', 'carloan', 'carpayment', 'vehicleloan', 'truckloan',
    ];

    public function key(): string
    {
        return 'debt-without-asset';
    }

    public function label(): string
    {
        return 'A home or car loan with no home or car in net worth';
    }

    public function description(): string
    {
        return 'Whether a mortgage or car loan has the home or car it paid for beside it, so net worth counts both.';
    }

    public function helpKey(): ?string
    {
        return 'debt-advisor';
    }

    public function priority(): int
    {
        return 85;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return DebtAccount::forUser()->open()->doesntExist()
            ? 'once you have debts'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $debts = $this->securedWithoutAsset();

        if ($debts->isEmpty()) {
            return null;
        }

        $one = $debts->count() === 1;
        $name = $debts->first()->name;

        return new Nudge(
            key: $this->key(),
            title: $one
                ? "Net worth counts {$name} but not what it paid for"
                : "Net worth counts {$debts->count()} home or car loans but not what they paid for",
            body: ($one ? 'This loan counts' : 'These loans count')
                .' against your net worth in full, and the home or car '
                .($one ? 'it' : 'they').' bought does not count at all. Say what '
                .($one ? 'it pays' : 'each pays').' for, with a rough value, and net worth counts both. '
                .'The home or car stays counted once the loan is paid off.',
            ctaLabel: $one ? 'Say what it pays for' : 'Open your debts',
            ctaUrl: $one
                ? Arrival::url(route('debt-advisor.debts'), $this->key(), $debts->first()->id, 'asset')
                : Arrival::url(route('debt-advisor.debts'), $this->key()),
            context: [
                'debt_ids' => $debts->pluck('id')->all(),
                'records' => $debts->map(fn (DebtAccount $debt) => 'debt:'.$debt->id)->all(),
            ],
        );
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if you add another home or car loan.';
    }

    /** Back for a debt the dismissed nudge did not name, debt-unplanned's test. */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['records'])) {
            return false;
        }

        return array_diff($nudge->context['records'], $answered['records']) !== [];
    }

    /** @return Collection<int, DebtAccount> */
    private function securedWithoutAsset(): Collection
    {
        return DebtAccount::forUser()->open()->whereNull('asset_id')->with('category')->orderBy('id')->get()
            ->filter(function (DebtAccount $debt) {
                $names = [CategoryMatcher::normalize($debt->name)];
                if ($debt->category !== null) {
                    $names[] = CategoryMatcher::normalize($debt->category->name);
                }

                foreach ($names as $name) {
                    foreach (self::SECURED_FRAGMENTS as $fragment) {
                        if (str_contains($name, $fragment)) {
                            return true;
                        }
                    }
                }

                return false;
            })
            ->values();
    }
}
