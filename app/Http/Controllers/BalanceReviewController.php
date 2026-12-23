<?php

namespace App\Http\Controllers;

use App\Enums\BalanceReadingKind;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\SavingsGoal;
use App\Services\GuidanceEvaluator;
use App\Services\StaleFigureReview;
use App\Support\DebtFigureRules;
use App\Support\NumericInput;
use App\Support\UserClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Confirming the figures Finuoso holds but cannot watch.
 *
 * A debt's balance and minimum payment, a manual goal's saved-so-far, and what
 * a home or car is worth (`assets.value`, vouched for by `valued_on`), are
 * typed once and then quietly outlive the month they described. This is the one
 * screen that asks about all of them at once, because the alternative — opening
 * four edit modals — is the friction that makes them go stale in the first
 * place.
 *
 * **Not a preview-and-confirm.** `DebtPlanApplier` and `CloseoutService` are
 * each gated behind a modal because they write records the reader never named —
 * cascades, spill, follow-ups — and cannot be undone from the page that
 * launched them. This writes exactly the rows on screen, to exactly the values
 * on screen, and any of them can be typed again tomorrow. A modal here would be
 * theatre.
 *
 * **Only ticked rows are saved.** Each row carries a confirm checkbox, off by
 * default and ticked for the reader the moment they edit that row
 * (`resources/js/balances.js`). A ticked row is marked as checked today even
 * when its figures are unchanged, which is what makes the staleness signal mean
 * anything; an unticked row is not written, touched or validated. Until
 * 2026-11 saving wrote and touched every row on screen, so checking two debts
 * out of five silently "confirmed" the other three and recorded a reported
 * reading for each, corrupting both the nudge and the progress rule.
 *
 * Outside the `accounts-enabled` group on purpose: an unlinked debt and a manual
 * goal both exist perfectly well with the ledger switched off, and those users
 * are the ones with no other source of truth at all.
 */
class BalanceReviewController extends Controller
{
    public function __construct(private StaleFigureReview $review) {}

    public function index(): View
    {
        return view('balances.index', [
            'debts' => $this->review->debtRows(),
            'goals' => $this->review->goalRows(),
            'assets' => $this->review->assetRows(),
        ]);
    }

    public function update(Request $request, GuidanceEvaluator $evaluator): RedirectResponse
    {
        // Unticked rows are dropped before validation, not after: a row the
        // reader did not vouch for must not be able to fail the form either.
        $request->merge($this->sanitized($request));

        if (($request->input('debts') ?? []) === [] && ($request->input('goals') ?? []) === []
            && ($request->input('assets') ?? []) === []) {
            return redirect()->route('balances.index')
                ->with('status', 'Nothing was confirmed — tick the rows you checked.');
        }

        $data = $request->validate([
            'debts' => ['array'],
            'debts.*.balance' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'debts.*.minimum_payment' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'goals' => ['array'],
            'goals.*.current_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'assets' => ['array'],
            'assets.*.value' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);

        // Re-read the candidates rather than trusting the posted ids, and
        // intersect. A row that is no longer a candidate — closed in another
        // tab, paid off, or never this user's — is *dropped*, not refused: the
        // LedgerFilter precedent, where an id belonging to somebody else simply
        // fails to match instead of 404-ing the whole request. A stale tab
        // should save the rows that are still real, not nothing.
        $debts = $this->review->debtCandidates()->get()->keyBy('id');
        $goals = $this->review->goalCandidates()->get()->keyBy('id');
        $assets = $this->review->assetCandidates()->get()->keyBy('id');

        $touched = DB::transaction(function () use ($data, $debts, $goals, $assets) {
            $count = 0;

            foreach ($data['debts'] ?? [] as $id => $row) {
                $debt = $debts->get((int) $id);

                if ($debt !== null) {
                    $this->writeDebt($debt, $row, (int) $id);
                    $count++;
                }
            }

            foreach ($data['goals'] ?? [] as $id => $row) {
                $goal = $goals->get((int) $id);

                if ($goal !== null) {
                    $this->writeGoal($goal, (float) $row['current_amount']);
                    $count++;
                }
            }

            foreach ($data['assets'] ?? [] as $id => $row) {
                $asset = $assets->get((int) $id);

                if ($asset !== null) {
                    // A ticked asset is vouched for today whether or not the
                    // figure moved — the debt's reasoning. Set explicitly, so
                    // Asset's own saving hook leaves it alone.
                    $asset->value = round((float) $row['value'], 2);
                    $asset->valued_on = UserClock::today()->toDateString();
                    $asset->save();
                    $count++;
                }
            }

            return $count;
        });

        // The third write-side cache exception, beside GuidanceController and
        // UserSetting::booted(). It meets the same bar the cache rule sets for
        // those two — it certainly changes the answer, and it is rare by
        // construction. Without it a reader follows the nudge's own link, does
        // the work, returns to the dashboard and is told for another five
        // minutes that their balances are four months old, which would
        // undermine the one screen built to answer that nudge.
        $evaluator->forget($request->user());

        return redirect()->route('balances.index')->with(
            'status',
            $touched === 1 ? '1 figure confirmed.' : "{$touched} figures confirmed.",
        );
    }

    /**
     * @param  array{balance: mixed, minimum_payment: mixed}  $row
     */
    private function writeDebt(DebtAccount $debt, array $row, int $id): void
    {
        // The same trust boundary DebtAccountController::validated() crosses: a
        // linked debt's balance is the ledger's to state, so whatever arrived
        // in the field is discarded. The page does not even render an input for
        // one, but a locked field is still a client-supplied value and the
        // server is what makes it authoritative.
        $balance = $debt->account !== null
            ? $debt->account->owedBalance()
            : round((float) $row['balance'], 2);

        $minimum = round((float) $row['minimum_payment'], 2);
        $target = $debt->balance_target === null ? null : (float) $debt->balance_target;

        DebtFigureRules::assertBalanceClearsTarget($balance, $target, "debts.{$id}.balance");
        DebtFigureRules::assertMinimumFitsBalance($balance, $minimum, "debts.{$id}.minimum_payment");

        $debt->update(['balance' => $balance, 'minimum_payment' => $minimum]);

        // The point of the screen. "I looked and it is still right" is an
        // answer, and it is the one an autosaving grid could never express —
        // an unchanged cell issues no request at all.
        if (! $debt->wasChanged()) {
            $debt->touch();
        }

        DebtBalanceReading::record($debt, BalanceReadingKind::Reported);
    }

    /**
     * A ticked **dated** goal is touched even when unchanged; an **ongoing**
     * one only when its figure moves. The split follows who reads the column.
     *
     * `GoalBalanceStaleRule` watches dated manual goals and asks *is this
     * balance still right*, so a ticked row is the answer and has to move
     * `updated_at`, exactly as a confirmed debt does. `RevisitSavingsGoalRule`
     * watches ongoing goals and reads the same column as *has the reader
     * revisited this target*, a different question; touching one because its
     * balance was confirmed would silence a nudge that was never asked. Nothing
     * else reads a goal's `updated_at`.
     */
    private function writeGoal(SavingsGoal $goal, float $amount): void
    {
        $goal->update(['current_amount' => round($amount, 2)]);

        if (! $goal->wasChanged() && ! $goal->isOngoing()) {
            $goal->touch();
        }
    }

    /**
     * The ticked rows only, with their money fields cleaned of whatever the
     * reader pasted. `NumericInput` takes flat keys, so the nested rows are
     * walked here. Every group is always present in the result, so an
     * all-unticked post replaces what arrived rather than leaving it in place.
     *
     * @return array<string, mixed>
     */
    private function sanitized(Request $request): array
    {
        $out = [];

        foreach (['debts' => ['balance', 'minimum_payment'], 'goals' => ['current_amount'], 'assets' => ['value']] as $group => $fields) {
            $rows = $request->input($group);

            $out[$group] = ! is_array($rows) ? [] : array_map(
                fn (array $row) => NumericInput::sanitizeFields($row, $fields),
                array_filter($rows, fn ($row) => is_array($row) && filter_var($row['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)),
            );
        }

        return $out;
    }
}
