<?php

namespace App\Http\Controllers;

use App\Exceptions\CodedHttpException;
use App\Guidance\GuidanceRegistry;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Carry out the answer a nudge offered (the act-in-place rule in
 * docs/guidance-framework.md). The one place guidance writes to the reader's own
 * records, which is why it is apart from GuidanceController: that one records
 * what the reader said, stays open to a read-only account and to the client API,
 * and must go on being neither of the things this is.
 */
class GuidanceActionController extends Controller
{
    public function store(Request $request, GuidanceRegistry $registry, GuidanceEvaluator $evaluator, string $key): JsonResponse
    {
        // available(), unlike the answers: with Accounts or a tool switched off
        // there is nothing left for its action to act on.
        abort_unless(isset($registry->available()[$key]), 404);

        $token = $request->validate(['token' => ['required', 'string', 'max:255']])['token'];
        $user = $request->user();
        $rule = $registry->get($key);

        $message = DB::transaction(function () use ($user, $rule, $token) {
            // Two tabs, or a double press, must not both find the rule firing.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            // Asked afresh, never read from the snapshot: the button is a promise
            // about a figure, and the cache may be five minutes behind it.
            $nudge = $rule->dormantReason($user) === null ? $rule->evaluate($user) : null;

            if ($nudge?->action === null || ! hash_equals($nudge->action->token, $token)) {
                throw new CodedHttpException(409, 'suggestion_changed', 'This suggestion has changed since the page was drawn. Reload the page to see where it stands now.');
            }

            return $rule->act($user, $nudge);
        });

        $evaluator->forget($user);

        // The page reloads to show what changed, and says so when it comes back.
        $request->session()->flash('status', $message);

        return response()->json(['key' => $key, 'message' => $message]);
    }
}
