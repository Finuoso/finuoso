<?php

namespace App\Http\Controllers;

use App\Enums\RolloverScope;
use App\Guidance\FollowThrough;
use App\Http\Controllers\Concerns\ClosesOutRecords;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Services\CloseoutService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Number;

/**
 * Marking a debt paid off.
 *
 * DebtPlanApplier has always frozen a cleared debt at zero and refused to delete
 * it, because *"whether to remove a paid-off card is the user's call"* — and
 * then left Remove as the only call. This is the one that was missing. It writes
 * `closed_at`, which takes the row out of BuildsDebtContext and so out of every
 * projection, budget reconciliation and capacity tier at once, without losing a
 * thing.
 *
 * It may name the goal the money came from, which is the fifth debt–savings
 * contact — a moment rather than a link, since after it runs neither record
 * recomputes from the other. It learns about goals through
 * App\Support\CloseoutPartners, never by reading SavingsGoal here: the contact
 * rule's constraint is that no debt page may do that directly, and this is a
 * debt page.
 *
 * Writes redirect back to the Debts tab, never to the Overview.
 */
class DebtCloseoutController extends Controller
{
    use ClosesOutRecords;

    public function __construct(private CloseoutService $closeout) {}

    /** Lenient and read-only — see SavingsGoalCloseoutController::preview(). */
    public function preview(Request $request, DebtAccount $debt): JsonResponse
    {
        $this->authorizeOpen($debt);

        return response()->json(
            $this->closeout->preview(
                $this->closeoutRequest($request, $this->partnerGoal($request), $debt),
            )->toArray(),
        );
    }

    public function store(Request $request, DebtAccount $debt, FollowThrough $followThrough): RedirectResponse
    {
        $this->authorizeOpen($debt);

        $request->validate($this->closeoutRules('debt'));

        $this->closeout->apply($this->closeoutRequest($request, $this->partnerGoal($request), $debt));

        return redirect()
            ->route('debt-advisor.debts')
            ->with('status', $followThrough->status($request, trim("{$debt->name} is paid off. ".$this->freed($debt))));
    }

    public function destroy(DebtAccount $debt): RedirectResponse
    {
        abort_unless($debt->user_id === CurrentUser::id(), 404);
        abort_unless($debt->isClosed(), 404);

        $this->closeout->reopen($debt);

        return redirect()
            ->route('debt-advisor.debts')
            ->with('status', "{$debt->name} is back in your debts, at the balance it closed with.");
    }

    /**
     * A loan kept to its regular payment was never in the monthly amount, and
     * the projection has been counting on its payment joining once it ended.
     * Said rather than done: the amount is the reader's own figure.
     */
    private function freed(DebtAccount $debt): string
    {
        $settings = DebtPlanSetting::forUser()->first();

        return $debt->regular_payment_only
            && $settings?->pool() !== null
            && $settings->scope() !== RolloverScope::None
            && DebtAccount::forUser()->open()->payingDown()->exists()
                ? 'To put its '.Number::currency((float) $debt->minimum_payment)
                    .' payment toward your other debts, raise your monthly amount on the Overview.'
                : '';
    }

    private function authorizeOpen(DebtAccount $debt): void
    {
        abort_unless($debt->user_id === CurrentUser::id(), 404);
        abort_if($debt->isClosed(), 404);
    }
}
