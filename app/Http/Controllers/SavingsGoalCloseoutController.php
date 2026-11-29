<?php

namespace App\Http\Controllers;

use App\Guidance\FollowThrough;
use App\Http\Controllers\Concerns\ClosesOutRecords;
use App\Models\SavingsGoal;
use App\Services\CloseoutService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Finishing a savings goal — on its own, or by paying off the debt it was being
 * saved toward.
 *
 * The joint flow lives on **this** side rather than on the Debts tab, and that
 * is the debt–savings contact rule's own asymmetry: a savings surface reading
 * debt is the shape App\Support\SavingsVersusDebt already established, while a
 * debt page reading SavingsGoal is the thing the rule forbids. Both sides ask
 * App\Support\CloseoutPartners, so neither reaches into the other's model.
 *
 * Writes redirect back to the savings page, never to the dashboard — the same
 * rule the debt and retirement tabs follow for their own writes.
 */
class SavingsGoalCloseoutController extends Controller
{
    use ClosesOutRecords;

    public function __construct(private CloseoutService $closeout) {}

    /**
     * What finishing this goal would change, as the modal is filled in.
     *
     * Read-only and **deliberately lenient**, the `POST /debts/requirement`
     * shape: a half-filled form gets an answer or a quiet null, never a 422. The
     * reader is mid-decision, and rejecting a form they have not finished typing
     * would be the modal arguing with them.
     */
    public function preview(Request $request, SavingsGoal $goal): JsonResponse
    {
        $this->authorizeOpen($goal);

        return response()->json(
            $this->closeout->preview(
                $this->closeoutRequest($request, $goal, $this->partnerDebt($request)),
            )->toArray(),
        );
    }

    public function store(Request $request, SavingsGoal $goal, FollowThrough $followThrough): RedirectResponse
    {
        $this->authorizeOpen($goal);

        $request->validate($this->closeoutRules('goal'));

        $this->closeout->apply($this->closeoutRequest($request, $goal, $this->partnerDebt($request)));

        return redirect()
            ->route('savings-goals.index')
            ->with('status', $followThrough->status($request, "{$goal->name} is finished."));
    }

    /** The mis-click escape hatch. See CloseoutService::reopen(). */
    public function destroy(SavingsGoal $goal): RedirectResponse
    {
        abort_unless($goal->user_id === CurrentUser::id(), 404);
        abort_unless($goal->isClosed(), 404);

        $this->closeout->reopen($goal);

        return redirect()
            ->route('savings-goals.index')
            ->with('status', "{$goal->name} is back in your goals. Its account links are not — you would re-add those yourself.");
    }

    /**
     * A closed goal cannot be closed again, and 404 rather than 403 is the same
     * answer EnsureAccountsEnabled gives: from here the record is simply not a
     * thing you can do this to.
     */
    private function authorizeOpen(SavingsGoal $goal): void
    {
        abort_unless($goal->user_id === CurrentUser::id(), 404);
        abort_if($goal->isClosed(), 404);

        $goal->loadMissing('accounts');
    }
}
