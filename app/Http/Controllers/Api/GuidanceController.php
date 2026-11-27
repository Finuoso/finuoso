<?php

namespace App\Http\Controllers\Api;

use App\Guidance\GuidanceRegistry;
use App\Guidance\Nudge;
use App\Http\Controllers\Controller;
use App\Services\GuidanceEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The nudges showing for this user — the same list the dashboard's Next Steps
 * card and the banner read, uncapped, since the phone's list scrolls.
 *
 * `cta_url` is a web URL: what a nudge asks for is done on a page the phone
 * does not have, so the app opens it in the browser. A nudge's `context` (the
 * figures its sentence was built from) is left out — the sentence is the
 * contract, the context is the rule's working. Answering one — dismiss,
 * snooze, done — is the web GuidanceController's own endpoint, routed here.
 */
class GuidanceController extends Controller
{
    public function index(Request $request, GuidanceEvaluator $guidance, GuidanceRegistry $registry): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => $guidance->isEnabled(),
            'nudges' => $guidance->for($request->user())->map(fn (Nudge $nudge) => [
                'key' => $nudge->key,
                'title' => $nudge->title,
                'body' => $nudge->body,
                'severity' => $nudge->severity->value,
                'cta_label' => $nudge->ctaLabel,
                'cta_url' => $nudge->ctaUrl,
                'dismissible' => $registry->get($nudge->key)->dismissible(),
            ])->values(),
        ]]);
    }
}
