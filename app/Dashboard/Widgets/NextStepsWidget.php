<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Guidance\GuidanceRegistry;
use App\Models\DashboardWidget;
use App\Services\GuidanceEvaluator;
use App\Support\CurrentUser;

/**
 * The guidance framework's dashboard surface — every open nudge, not just the
 * highest-priority one the banner shows.
 *
 * The two surfaces exist together on purpose: this one is where a user goes
 * looking, and the banner is what reaches a first-time user who has not got a
 * dashboard laid out yet and would otherwise never see guidance at all.
 */
class NextStepsWidget extends WidgetType
{
    public function __construct(
        private GuidanceEvaluator $guidance,
        private GuidanceRegistry $registry,
    ) {}

    public function key(): string
    {
        return 'next-steps';
    }

    public function label(): string
    {
        return 'Next Steps';
    }

    public function description(): string
    {
        return 'Suggestions from Finuoso about what is worth doing next — setting up a budget, '
            .'tracking last month, or a category running well over.';
    }

    public function data(DashboardWidget $widget): array
    {
        $nudges = $this->guidance->for(CurrentUser::get());

        // Capped, because uncapped this card grows with the registry: it is a
        // dashboard tile, and a dozen paged suggestions is how a user learns to
        // stop reading it. The cap is only honest because the overflow has
        // somewhere to go — /guidance lists every one of them, and the partial's
        // footer always links there.
        $shown = $nudges->take((int) config('finuoso.guidance.widget_limit'));

        // Per-key, because dismissible() is a property of the rule and the
        // partial has only the nudge in hand. suppressionLabels() computes the
        // Dismiss/Later button text together so both read off one date pair.
        $labels = $shown->mapWithKeys(fn ($nudge) => [$nudge->key => $this->guidance->suppressionLabels($nudge->key)]);

        return [
            'nudges' => $shown,
            'dismissible' => $shown
                ->mapWithKeys(fn ($nudge) => [$nudge->key => $this->registry->get($nudge->key)->dismissible()])
                ->all(),
            'dismissLabel' => $labels->map(fn ($l) => $l['dismissLabel'])->all(),
            'laterLabel' => $labels->map(fn ($l) => $l['laterLabel'])->all(),
            'dismissTitle' => $labels->map(fn ($l) => $l['dismissTitle'])->all(),
            'laterTitle' => $labels->map(fn ($l) => $l['laterTitle'])->all(),
            // An empty list has two very different causes, and a widget that drew
            // them the same way would leave a user who turned guidance off staring
            // at a permanently blank card with no hint why.
            'enabled' => $this->guidance->isEnabled(),
        ];
    }
}
