<?php

namespace App\Http\Controllers;

use App\Guidance\GuidanceRegistry;
use App\Guidance\RuleOutcome;
use App\Guidance\RuleState;
use App\Services\GuidanceEvaluator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * The guidance deep dive: everything the app is watching, not just what it is
 * saying right now.
 *
 * Deliberately not part of GuidanceController, which is the JSON endpoint the
 * two nudge surfaces answer to. This one renders a page and takes a form post,
 * and the only thing the two share is the framework they read.
 *
 * It is reached from the account dropdown rather than the main nav, and from the
 * Next Steps widget's footer. Guidance's whole job is to be brief on the pages a
 * casual user actually looks at; this is where the rest goes, for someone who
 * has gone looking for it.
 */
class GuidancePageController extends Controller
{
    public function index(Request $request, GuidanceEvaluator $evaluator, GuidanceRegistry $registry): View
    {
        // Asked before the snapshot, which would answer with an empty one anyway:
        // four empty sections and a Refresh button is a worse account of "you
        // turned this off" than saying so.
        if (! $evaluator->isEnabled()) {
            return view('guidance.index', ['enabled' => false]);
        }

        $snapshot = $evaluator->snapshot($request->user());

        return view('guidance.index', [
            'enabled' => true,
            'computedAt' => $snapshot->computedAt,
            // Ordered as the enum declares them, which is the order a reader
            // wants: what is being said, and what is being held back.
            //
            // Waiting and All clear are dropped before the section list is even
            // built — not merely collapsed. Both grow with the registry (a
            // mature account clears most rules, a new one is not ready for
            // most), and neither names anything the reader can act on: Waiting
            // is a rule that has nothing to say yet, and All clear is one that
            // already checked out fine. A collapsed section still cost a click
            // to confirm it was exactly that, forty rows at a time, for no
            // payoff — so now they simply are not on the page.
            'sections' => collect(RuleState::cases())
                ->reject(fn (RuleState $state) => in_array($state, [RuleState::Waiting, RuleState::Quiet], true))
                ->map(fn (RuleState $state) => [
                    'state' => $state,
                    'rows' => $snapshot->inState($state)
                        ->map(function (RuleOutcome $outcome) use ($registry, $evaluator) {
                            // suppressionLabels() carries the same "Later · Sep
                            // 29" / "Dismiss · Sep 1" wording the banner uses —
                            // this page's cards are wide enough to afford it
                            // inline, unlike the dashboard widget's hover-only
                            // title.
                            $labels = $evaluator->suppressionLabels($outcome->key);

                            return [
                                'outcome' => $outcome,
                                // Safe despite being an unguarded lookup: a cached
                                // payload is filtered against the registry's keys on
                                // the way out of GuidanceSnapshot::fromArray(), so a
                                // rule deleted between releases never reaches here.
                                'label' => $registry->get($outcome->key)->label(),
                                'description' => $registry->get($outcome->key)->description(),
                                'dismissible' => $registry->get($outcome->key)->dismissible(),
                                'helpKey' => $registry->get($outcome->key)->helpKey(),
                                'laterLabel' => $labels['laterLabel'],
                                'dismissLabel' => $labels['dismissLabel'],
                            ];
                        }),
                ])
                ->reject(fn (array $section) => $section['rows']->isEmpty()),
            'refreshAvailableIn' => RateLimiter::availableIn($this->limiterKey($request->user()->id)),
        ]);
    }

    /**
     * Recompute on demand — the escape hatch from the cache TTL, for a user who
     * has just changed something and wants the answer now.
     *
     * Throttled because recomputing is the expensive path this feature exists to
     * avoid, and a button that runs every rule is one worth holding down. A plain
     * form post rather than JSON: there is exactly one page it can be pressed
     * from, and a redirect back to it is the honest response.
     */
    public function refresh(Request $request, GuidanceEvaluator $evaluator): RedirectResponse
    {
        $ran = RateLimiter::attempt(
            $this->limiterKey($request->user()->id),
            maxAttempts: 1,
            callback: function () use ($evaluator, $request) {
                $evaluator->refresh($request->user());

                return true;
            },
            decaySeconds: (int) config('finuoso.guidance.refresh_cooldown'),
        );

        return redirect()->route('guidance.index')->with(
            'status',
            $ran ? 'Suggestions rechecked.' : 'Just checked — give it a moment.',
        );
    }

    private function limiterKey(int $userId): string
    {
        return 'guidance-refresh:'.$userId;
    }
}
