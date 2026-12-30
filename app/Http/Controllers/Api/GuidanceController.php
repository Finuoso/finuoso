<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GuidanceEvaluator;
use App\Support\NextSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The nudges showing for this user, as App\Support\NextSteps restates them —
 * shared with the assistant's `next_steps` tool so the two cannot disagree.
 * Uncapped, since the phone's list scrolls. Answering one — dismiss, snooze,
 * done — is the web GuidanceController's own endpoint, routed here.
 *
 * `choices` is this endpoint's alone, since an assistant cannot answer one: the
 * web chooser's words (the dismiss choice rule in docs/guidance-framework.md),
 * keyed by the action each sends. Null where the web draws no Dismiss.
 */
class GuidanceController extends Controller
{
    public function index(Request $request, NextSteps $steps, GuidanceEvaluator $guidance): JsonResponse
    {
        $data = $steps->data($request->user());

        $data['nudges'] = array_map(function (array $nudge) use ($guidance): array {
            $choices = $nudge['dismissible'] ? $guidance->suppressionChoices($nudge['key']) : null;

            return $nudge + ['choices' => $choices === null ? null : [
                'snooze' => ['title' => $choices['later']['title'], 'text' => $choices['later']['text']],
                'dismiss' => ['title' => $choices['dismiss']['title'], 'text' => $choices['dismiss']['text']],
            ]];
        }, $data['nudges']);

        return response()->json(['data' => $data]);
    }
}
