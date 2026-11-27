<?php

namespace App\Http\Controllers;

use App\Exceptions\CodedHttpException;
use App\Guidance\GuidanceRegistry;
use App\Models\UserNudge;
use App\Services\GuidanceEvaluator;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the user says back to a nudge. One endpoint for both surfaces, since the
 * banner and the Next Steps widget offer exactly the same three answers.
 *
 * JSON-only, for the reason SettingsController::updateViewPreference is: these
 * controls sit on whatever page the nudge appeared on, so there is nowhere
 * particular to redirect back to, and the surfaces just drop the element.
 */
class GuidanceController extends Controller
{
    public function update(Request $request, GuidanceRegistry $registry, GuidanceEvaluator $evaluator, string $key): JsonResponse
    {
        // Resolved through the complete map, never available(): a user who turned
        // Accounts off can still be holding a page rendered before they did, and
        // dismissing a nudge from it must work rather than 404.
        abort_unless($registry->has($key), 404);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'snooze', 'done', 'restore'])],
        ]);

        $rule = $registry->get($key);

        // The server half of dismissible(). Hiding the button is presentation;
        // this is the rule.
        if ($validated['action'] === 'dismiss' && ! $rule->dismissible()) {
            throw new CodedHttpException(403, 'not_dismissible', 'This suggestion cannot be dismissed.');
        }

        $nudge = UserNudge::query()->firstOrNew(['user_id' => CurrentUser::id(), 'key' => $key]);

        if ($validated['action'] === 'snooze') {
            // Still open — a snooze is a delay, not an answer, which is why the
            // date lives in its own column instead of in `state`.
            $nudge->state = UserNudge::STATE_OPEN;
            $nudge->snoozed_until = $evaluator->snoozeUntil($key);
        } elseif ($validated['action'] === 'restore') {
            // Taking an answer back, from the guidance page. It clears both axes
            // at once because either could be the one holding the rule down, and
            // it is deliberately *not* gated on dismissible(): that guard exists
            // to stop guidance being waved away, and this is the opposite move.
            //
            // Cadence::Once is what makes this worth an action of its own — such
            // an answer never expires, so without this a nudge dismissed once is
            // gone for good even after the user changes their mind.
            $nudge->state = UserNudge::STATE_OPEN;
            $nudge->snoozed_until = null;
        } else {
            $nudge->state = $validated['action'] === 'done'
                ? UserNudge::STATE_DONE
                : UserNudge::STATE_DISMISSED;
            // Cleared so the two axes cannot both be holding it down; from here
            // the rule's cadence alone decides when it may speak again.
            $nudge->snoozed_until = null;
        }

        $nudge->save();

        // Anything rendering guidance later in this request must not read the
        // memo taken before this write — the setRelation() reason, one layer up.
        $evaluator->forget($request->user());

        $answer = [
            'key' => $key,
            'state' => $nudge->state,
            'snoozed_until' => $nudge->snoozed_until?->toDateString(),
        ];

        // The client API reaches this same method (routes/api.php) and wraps
        // every answer in `data`, as everything under /api/v1 does.
        return response()->json($request->is('api/*') ? ['data' => $answer] : $answer);
    }
}
