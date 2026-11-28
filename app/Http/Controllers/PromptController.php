<?php

namespace App\Http\Controllers;

use App\Prompts\PromptRegistry;
use App\Services\PromptInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the user says back to a sign-in prompt: followed its link, dismissed it,
 * or asked to be reminded later. JSON-only, GuidanceController's reasoning —
 * the card sits on whatever page the sign-in landed on.
 */
class PromptController extends Controller
{
    public function update(Request $request, PromptRegistry $registry, PromptInbox $inbox, string $key): JsonResponse
    {
        abort_unless(PromptInbox::enabled() && $registry->has($key), 404);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['acted', 'dismiss', 'later'])],
        ]);

        $row = $inbox->answer($request->user(), $key, $validated['action']);

        return response()->json([
            'key' => $key,
            'occurrence' => $row?->occurrence,
            'answer' => $row?->answer,
            'remind_at' => $row?->remind_at?->toIso8601String(),
        ]);
    }
}
