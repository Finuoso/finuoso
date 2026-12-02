<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\NextSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The nudges showing for this user, as App\Support\NextSteps restates them —
 * shared with the assistant's `next_steps` tool so the two cannot disagree.
 * Uncapped, since the phone's list scrolls. Answering one — dismiss, snooze,
 * done — is the web GuidanceController's own endpoint, routed here.
 */
class GuidanceController extends Controller
{
    public function index(Request $request, NextSteps $steps): JsonResponse
    {
        return response()->json(['data' => $steps->data($request->user())]);
    }
}
