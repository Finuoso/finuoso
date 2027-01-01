<?php

namespace App\Support;

use App\Enums\AssetClass;
use App\Enums\SavingsVersusDebtVerdict;
use App\Models\DebtAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Whether saving cash *beside* a set of debts is the cheaper move or the
 * costlier one, asked at the moment the reader is choosing to do it.
 *
 * `GoalTargetSource::DebtBalances` invites exactly the thing
 * `HighAprVersusSavingsRule` warns about: money held in a savings goal while an
 * expensive balance runs. Left ungated the app argues with itself — it suggests
 * a target sized to a 22% card, and then nudges the reader that funding it was
 * the wrong call. This is the gate that makes the two agree, and it is what
 * keeps the source honest enough to ship.
 *
 * **The arithmetic is not close.** A dollar held as cash against a debt costing
 * `d` earns `s` and pays `d`, so it loses `d − s` a year, every year, until the
 * balance is cleared. There is exactly one arrangement where the sign flips: a
 * promotional rate below what cash earns. That is a real product and a real
 * strategy — most sharply a **deferred-interest** card, where a balance left on
 * the end date is charged interest back to the start, and having the whole sum
 * ready on the day is worth more than the few dollars of carry. So the source
 * stays and states its condition, rather than being withheld or being left to
 * bury the caveat in picker help text.
 *
 * **The threshold is `AssetClass::Cash`, and it is deliberately not the
 * reader's high-interest rate that `HighAprVersusSavingsRule` uses.** The two answer different questions. That
 * rule interrupts a reader who did not ask, so its bar is "is this worth a
 * nudge at all", set high enough that a genuinely arguable case stays quiet.
 * This one answers a reader mid-decision who has already pointed at a debt, and
 * there the bar is simply "does this lose money" — which is the cash rate, the
 * app's own bundled figure, so nothing new is assumed. Anyone tempted to
 * collapse them into one constant should read this paragraph first.
 *
 * **A promotion is only favorable if nothing else here costs more.** The
 * selection is judged against the reader's *other* open debts too: a 0% card
 * that steps up to 19.99% is no reason to hold cash while a 27.99% card runs,
 * because that card would be paid first even with no promotion at all. So a
 * favorable verdict turns adverse when another debt is charging more today
 * than the selection will charge once its promotion ends. Two neighbouring
 * cases are left favorable on purpose, because neither has a confident
 * answer: a **deferred-interest** selection, where having the sum ready on the
 * day avoids a charge-back that can outweigh the other card's interest, and a
 * promotion that reverts *above* the other debt's rate, which turns on how
 * soon each could be cleared.
 *
 * Copy lives here for the reason GoalTargetNotice's does: the modal and the goal
 * card read the same verdict, and a second phrasing is how two surfaces begin
 * disagreeing.
 */
final readonly class SavingsVersusDebt
{
    private function __construct(
        public SavingsVersusDebtVerdict $verdict,
        public string $text,
        public ?Carbon $promoEndsOn,
    ) {}

    /**
     * Null when there is nothing worth saying.
     *
     * Three outcomes, not two, and the third is an absence rather than a case:
     * a low fixed-rate loan with no promotion is neither losing the reader money
     * nor giving them a date to beat, so the honest response is silence. Making
     * that a verdict would put a paragraph on screen whose content is "carry on".
     *
     * `$others` is the reader's open debts *outside* the selection, read only
     * to overrule a favorable verdict — see the class docblock.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  Collection<int, DebtAccount>|null  $others
     */
    public static function forDebts(Collection $debts, ?Carbon $today = null, ?Collection $others = null): ?self
    {
        if ($debts->isEmpty()) {
            return null;
        }

        $today ??= UserClock::today();
        $cash = AssetClass::Cash->expectedReturn();

        // Read once: currentApr() consults the promo window, and the whole
        // verdict has to be taken at a single instant or a debt could read as
        // promotional in one test and expired in the next.
        $rates = $debts->mapWithKeys(fn (DebtAccount $debt) => [
            $debt->id => $debt->currentApr($today),
        ]);

        $costly = $debts->filter(fn (DebtAccount $debt) => $rates[$debt->id] > $cash);

        if ($costly->isNotEmpty()) {
            return self::adverse($costly, $rates, $cash);
        }

        // Everything left is at or under the cash rate. That is only worth
        // saying when a *promotion* is what put it there, because then there is
        // a date the goal has to beat — which is the entire reason this case is
        // allowed at all.
        $promotional = $debts->filter(
            fn (DebtAccount $debt) => $debt->hasPromo() && ! $debt->promoExpired($today)
        );

        if ($promotional->count() !== $debts->count()) {
            return null;
        }

        $costlier = self::costlierElsewhere($promotional, $others ?? collect(), $cash, $today);

        return $costlier ?? self::favorable($promotional, $today);
    }

    /**
     * Another debt charging more today than the promotion will charge once it
     * ends: the one case where the rest of the portfolio overrules a favorable
     * verdict. Null when there is none, or when the selection defers interest.
     *
     * @param  Collection<int, DebtAccount>  $promotional
     * @param  Collection<int, DebtAccount>  $others
     */
    private static function costlierElsewhere(
        Collection $promotional, Collection $others, float $cash, Carbon $today,
    ): ?self {
        if ($promotional->contains(fn (DebtAccount $debt) => $debt->defersInterest($today))) {
            return null;
        }

        $ceiling = max($cash, (float) $promotional->max(fn (DebtAccount $debt) => (float) $debt->apr_pct));

        $worst = $others
            // A loan kept to its regular payment is not one this cash would go to.
            ->filter(fn (DebtAccount $debt) => (float) $debt->balance > 0 && ! $debt->regular_payment_only && $debt->currentApr($today) > $ceiling)
            ->sortByDesc(fn (DebtAccount $debt) => $debt->currentApr($today))
            ->first();

        if ($worst === null) {
            return null;
        }

        $one = $promotional->count() === 1;
        $selected = $one ? $promotional->first()->name : 'these debts';

        return new self(
            SavingsVersusDebtVerdict::Adverse,
            $worst->name.' charges '.self::rate($worst->currentApr($today)).' — more than '.$selected
                .' will charge even once '.($one ? 'its promotional rate ends' : 'their promotional rates end')
                .'. Money saved here would usually do more paying '.$worst->name.' down first.',
            null,
        );
    }

    /**
     * What holding the money as cash costs a year, summed across the debts that
     * cost more than it earns.
     *
     * Clamped per debt rather than netted: a 0% card in the same selection does
     * not *offset* the 22% one, it simply contributes nothing, and letting a
     * negative spread subtract would understate a real loss.
     *
     * @param  Collection<int, DebtAccount>  $costly
     * @param  Collection<int, float>  $rates
     */
    private static function adverse(Collection $costly, Collection $rates, float $cash): self
    {
        $annualCost = round($costly->sum(
            fn (DebtAccount $debt) => (float) $debt->balance * ($rates[$debt->id] - $cash) / 100
        ), 2);

        $worst = $costly->sortByDesc(fn (DebtAccount $debt) => $rates[$debt->id])->first();
        $rate = $rates[$worst->id];

        // One pronoun, resolved once and used throughout: the sentence reads
        // "beside them … paying them down", never a mix of the two.
        $one = $costly->count() === 1;
        $it = $one ? 'it' : 'them';

        $lead = $one
            ? $worst->name.' charges '.self::rate($rate).', and cash saved against it earns about '
                .self::rate($cash).'.'
            : $worst->name.' charges '.self::rate($rate).' and it is not the only one here, while '
                .'cash saved against them earns about '.self::rate($cash).'.';

        return new self(
            SavingsVersusDebtVerdict::Adverse,
            $lead.' Holding the money beside '.$it.' rather than paying '.$it.' down costs about '
                .Number::currency($annualCost).' a year. Saving beside a debt only comes out ahead '
                .'while the debt costs less than the savings earn — in practice, a promotional rate '
                .'that has not expired.',
            null,
        );
    }

    /**
     * The one arrangement that works, and the date that makes it work.
     *
     * The earliest end date is the operative one: the goal has to be funded
     * before the *first* rate steps up, not the last.
     *
     * @param  Collection<int, DebtAccount>  $promotional
     */
    private static function favorable(Collection $promotional, Carbon $today): self
    {
        $endsOn = $promotional->min(fn (DebtAccount $debt) => $debt->promo_ends_on);
        $defers = $promotional->contains(fn (DebtAccount $debt) => $debt->defersInterest($today));

        $text = 'This is the case where saving beside a debt is the cheaper move: '
            .($promotional->count() === 1 ? 'the promotional rate runs' : 'the promotional rates run')
            .' to '.self::date($endsOn).', and while it does the debt costs less than '
            .'the money earns sitting here. Aim to have the goal funded before that date, so the '
            .'balance is cleared before the rate steps up.';

        if ($defers) {
            $text .= ' This debt defers interest rather than waiving it: if any balance is left on '
                .'that date, the interest is charged back to the start.';
        }

        return new self(SavingsVersusDebtVerdict::Favorable, $text, $endsOn);
    }

    /**
     * The end date as the sentence renders it.
     *
     * Exists so the button beside the sentence can carry the *same* rendering:
     * a control reading 2027-03-15 under a sentence reading Mar 15, 2027 makes
     * the reader stop and check whether they are the same date. The ISO string
     * still travels separately, because that is what a date input takes.
     */
    public function promoEndsOnLabel(): ?string
    {
        return $this->promoEndsOn === null ? null : self::date($this->promoEndsOn);
    }

    private static function date(Carbon $day): string
    {
        return $day->isoFormat('MMM D, YYYY');
    }

    private static function rate(float $pct): string
    {
        return rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.').'%';
    }
}
