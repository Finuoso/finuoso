<?php

namespace App\Http\Controllers;

use App\Explain\ExplainContext;
use App\Explain\Explainer;
use App\Explain\ExplainRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * How one figure was worked out, fetched when its modal opens.
 *
 * JSON-only, for the reason GuidanceController and
 * SettingsController::updateViewPreference are: the link sits on whatever page
 * carries the figure, so there is nowhere particular to redirect back to.
 *
 * **Fetched on open rather than rendered into the page**, and the reason is
 * sharper than page weight. The retirement Overview's two sliders recompose
 * their figures live, so an explanation baked in at load would contradict the
 * card beside it the moment a handle moved. A Bootstrap modal is modal: the
 * sliders sit behind the backdrop and cannot move while the dialog is open, so
 * fetching at that instant is exactly-fresh by construction. It is the only
 * arrangement with that property — a live re-render would mean a second copy of
 * the compose loop that RetirementAxis and retirement-chart.js already pay a
 * pinned test to keep in agreement.
 */
class ExplainController extends Controller
{
    public function show(Request $request, ExplainRegistry $registry, string $key): JsonResponse
    {
        // Resolved through available() rather than the complete map, unlike
        // GuidanceController: there is no stored answer here to keep resolvable,
        // so an explainer a user cannot reach is simply not there. The registry
        // still never drops the key — see ExplainRegistry::available().
        $explainers = $registry->available();

        abort_unless(isset($explainers[$key]), 404);

        $explainer = $explainers[$key];

        $explanation = $explainer->explain(
            new ExplainContext($request->user(), $request->validate($explainer->rules())),
        );

        // Nothing to explain: no plan yet, no scenario, or a figure the user has
        // not given the app enough to compute. A 404 rather than an empty
        // dialog, which the module turns into a toast.
        abort_if($explanation === null, 404);

        return response()->json($explanation->toArray() + [
            'related' => $this->related($explainer->related(), $explainers, $key),
        ]);
    }

    /**
     * Sibling explanations, resolved to something the modal can draw a link
     * from. An unknown or unavailable key is dropped rather than rendered as a
     * link that would 404 — the accounts-off rule's filter reaching the UI.
     *
     * @param  list<string>  $keys
     * @param  array<string, Explainer>  $explainers
     * @return list<array{key: string, title: string}>
     */
    private function related(array $keys, array $explainers, string $self): array
    {
        $related = [];

        foreach ($keys as $key) {
            if ($key === $self || ! isset($explainers[$key])) {
                continue;
            }

            $related[] = ['key' => $key, 'title' => $explainers[$key]->title()];
        }

        return $related;
    }
}
