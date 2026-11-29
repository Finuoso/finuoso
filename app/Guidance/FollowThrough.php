<?php

namespace App\Guidance;

use App\Services\GuidanceEvaluator;
use Illuminate\Http\Request;

/**
 * Closes the loop on an arrival: after the save, says whether the suggestion
 * that sent the reader here is taken care of.
 *
 * The opened modal carries two hidden fields, put there by guidance-arrival.js
 * (see Arrival). A writer that can be reached that way passes its ordinary
 * status message through status(), which re-asks that one rule and only then
 * adds a sentence — it never claims a suggestion is done without checking, so
 * a save that left the thing unaddressed (an edit that set no charges) says
 * nothing extra rather than something false.
 *
 * It also drops the cached snapshot, the BalanceReviewController precedent: the
 * one sanctioned write-side forget is a save made in answer to a nudge, so that
 * /guidance agrees with the sentence the reader was just shown.
 */
final class FollowThrough
{
    public const KEY = 'from_guidance';

    public const TARGET = 'from_guidance_target';

    public function __construct(
        private GuidanceRegistry $registry,
        private GuidanceEvaluator $evaluator,
    ) {}

    public function status(Request $request, string $status): string
    {
        $key = $request->input(self::KEY);
        $user = $request->user();

        if (! is_string($key) || $user === null || ! $this->registry->has($key) || ! $this->evaluator->isEnabled()) {
            return $status;
        }

        $this->evaluator->forget($user);

        $nudge = $this->registry->get($key)->evaluate($user);

        if ($nudge === null) {
            return $status.' That suggestion is taken care of.';
        }

        $target = $request->input(self::TARGET);
        $target = is_scalar($target) && $target !== '' ? (string) $target : null;
        $still = Arrival::parse($nudge->ctaUrl)[Arrival::TARGET] ?? null;

        // Still about the record that was just saved: the save did not answer
        // it, and saying anything would be the false claim this class exists
        // to avoid. A rule whose CTA names no record, or an arrival that named
        // none (the plural strip), falls here too.
        if ($still === null || $target === null || $still === $target) {
            return $status;
        }

        return $status.' That one is done. Another is waiting in your suggestions: '.$nudge->title.'.';
    }
}
