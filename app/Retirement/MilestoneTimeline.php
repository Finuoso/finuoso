<?php

namespace App\Retirement;

use App\Models\RetirementMilestone;
use Illuminate\Support\Collection;

/**
 * One course's milestones, resolved to months and put in the order they fire.
 *
 * A timeline is built **per series**, not per user, and that is the point: a
 * strategy that retires at 62 resolves "at retirement" to a different month
 * than one that retires at 67, so the same stored row lands in a different
 * place on each curve. Building it once for the page and reusing it would
 * quietly pin every course to the situation's own date.
 *
 * Two rules the debt registry also follows, for the same reasons:
 *
 * - An **unknown type is skipped**, never fataled. A key removed from
 *   MilestoneRegistry::TYPES would otherwise take down every page that projects
 *   — which is why keys are append-only and available() is the picker's filter.
 * - A milestone landing **past the horizon is dropped**. A change after the
 *   last year on the chart cannot change anything on it, and carrying it would
 *   only make the walk longer.
 *
 * Ordering within one month is by `sort_order`, then id: "sell the house" and
 * "move the proceeds into bonds" are two milestones on one date and doing them
 * the other way round moves nothing.
 */
final class MilestoneTimeline
{
    /** @var array<int, list<array{milestone: RetirementMilestone, handler: Milestone, context: MilestoneContext}>> */
    private array $byMonth = [];

    private int $count = 0;

    private function __construct() {}

    public static function empty(): self
    {
        return new self;
    }

    /**
     * @param  Collection<int, RetirementMilestone>  $milestones
     */
    public static function build(
        Collection $milestones,
        MilestoneRegistry $registry,
        MilestoneContext $context,
    ): self {
        $timeline = new self;
        $horizon = $context->assumptions->horizonMonths;

        $resolved = [];

        foreach ($milestones as $milestone) {
            if (! $registry->has((string) $milestone->type)) {
                continue;
            }

            $month = $context->resolveMonth($milestone->anchor, (int) $milestone->anchor_offset);

            if ($month > $horizon) {
                continue;
            }

            $resolved[] = [
                'month' => $month,
                'sort' => (int) $milestone->sort_order,
                'id' => (int) ($milestone->id ?? 0),
                'milestone' => $milestone,
                'handler' => $registry->get((string) $milestone->type),
            ];
        }

        usort($resolved, fn (array $a, array $b) => [$a['month'], $a['sort'], $a['id']]
            <=> [$b['month'], $b['sort'], $b['id']]);

        foreach ($resolved as $row) {
            $timeline->byMonth[$row['month']][] = [
                'milestone' => $row['milestone'],
                'handler' => $row['handler'],
                'context' => $context->at($row['month']),
            ];
            $timeline->count++;
        }

        return $timeline;
    }

    public function isEmpty(): bool
    {
        return $this->count === 0;
    }

    /**
     * Fire every milestone due at this month against the running state.
     *
     * Called at the **top** of the month, before that month's growth, so a rate
     * set at 60 is the rate the sixtieth year earns rather than the one after.
     */
    public function applyAt(int $month, ProjectionState $state): void
    {
        foreach ($this->byMonth[$month] ?? [] as $due) {
            $due['handler']->apply($state, (array) ($due['milestone']->params ?? []), $due['context']);
        }
    }

    /** @return list<int> the months at which anything happens, in order */
    public function months(): array
    {
        $months = array_keys($this->byMonth);
        sort($months);

        return $months;
    }

    /**
     * A stable digest of what this timeline does, for a cache key.
     *
     * Deliberately built from the *resolved* month rather than the stored
     * anchor and offset: two courses retiring at different ages resolve the same
     * row to different months, and a cached simulation must not be shared
     * between them. It reads params rather than ids for the same reason a
     * fingerprint usually does — editing a milestone in place keeps its id and
     * must still miss the cache.
     *
     * @return list<array<string, mixed>>
     */
    public function fingerprint(): array
    {
        $rows = [];

        foreach ($this->entries() as $entry) {
            $rows[] = [
                'month' => $entry['month'],
                'type' => (string) $entry['milestone']->type,
                'params' => (array) ($entry['milestone']->params ?? []),
            ];
        }

        return $rows;
    }

    /**
     * Every milestone with the month it resolved to, for the chart's ticks.
     *
     * @return list<array{month: int, milestone: RetirementMilestone}>
     */
    public function entries(): array
    {
        $entries = [];

        foreach ($this->months() as $month) {
            foreach ($this->byMonth[$month] as $due) {
                $entries[] = ['month' => $month, 'milestone' => $due['milestone']];
            }
        }

        return $entries;
    }
}
