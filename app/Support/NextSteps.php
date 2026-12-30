<?php

namespace App\Support;

use App\Guidance\GuidanceRegistry;
use App\Guidance\Nudge;
use App\Models\User;
use App\Services\GuidanceEvaluator;

/**
 * The nudges showing for a user, restated: the phone's `GET /api/v1/guidance`
 * (which adds the words for answering one) and the assistant's `next_steps`
 * tool, one field list for both (the GlanceSnapshot move). The same list the
 * dashboard's Next Steps card and the banner read, uncapped.
 *
 * `cta_url` is a web URL: what a nudge asks for is done on a page. A nudge's
 * `context` (the figures its sentence was built from) is left out — the
 * sentence is the contract, the context is the rule's working.
 */
class NextSteps
{
    public function __construct(private GuidanceEvaluator $guidance, private GuidanceRegistry $registry) {}

    /**
     * @return array{enabled: bool, nudges: list<array<string, mixed>>}
     */
    public function data(User $user): array
    {
        return [
            'enabled' => $this->guidance->isEnabled(),
            'nudges' => $this->guidance->for($user)->map(fn (Nudge $nudge) => [
                'key' => $nudge->key,
                'title' => $nudge->title,
                'body' => $nudge->body,
                'severity' => $nudge->severity->value,
                'cta_label' => $nudge->ctaLabel,
                'cta_url' => $nudge->ctaUrl,
                'dismissible' => $this->registry->get($nudge->key)->dismissible(),
            ])->values()->all(),
        ];
    }
}
