<?php

namespace App\Guidance;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Everything the guidance framework had to say about one user, at one moment.
 *
 * This is the unit that gets cached, which is the whole reason it exists: the
 * evaluator used to hand back a list of nudges, and a list of nudges cannot
 * answer "what did you decide *not* to tell me, and why". Both surfaces now
 * filter this down to Showing, and the guidance page reads every state.
 *
 * Outcomes are keyed by rule key and held in priority order — PHP preserves
 * insertion order, and the evaluator inserts sorted — so a caller gets both
 * lookup and a sensible list without maintaining two structures.
 *
 * # Why toArray()/fromArray() rather than serialize()
 *
 * The cache store is the database (there is no Redis in any environment), so a
 * payload written by one release is read by the next one. Laravel would happily
 * `serialize()` these objects, and an enum case removed by a deploy then throws
 * on the way back out — in the cache read, on a page load, for every user
 * holding a warm entry. Plain arrays and scalars cannot do that: an unreadable
 * payload is answered with null here and the caller simply recomputes.
 *
 * The cache key carries a version (GuidanceEvaluator::CACHE_VERSION) for the
 * same hazard, and bumping it is the intended fix when this shape changes. The
 * defensive read is the backstop for forgetting to.
 */
final readonly class GuidanceSnapshot
{
    /** @param array<string, RuleOutcome> $outcomes */
    public function __construct(
        public CarbonInterface $computedAt,
        public array $outcomes,
    ) {}

    /**
     * The nudges the surfaces may draw, lowest priority number first.
     *
     * @return Collection<int, Nudge>
     */
    public function showing(): Collection
    {
        return collect($this->outcomes)
            ->filter(fn (RuleOutcome $outcome) => $outcome->is(RuleState::Showing))
            ->map(fn (RuleOutcome $outcome) => $outcome->nudge)
            ->filter()
            ->values();
    }

    /**
     * Outcomes in one state, still in priority order — the guidance page's sections.
     *
     * @return Collection<int, RuleOutcome>
     */
    public function inState(RuleState $state): Collection
    {
        return collect($this->outcomes)
            ->filter(fn (RuleOutcome $outcome) => $outcome->is($state))
            ->values();
    }

    public function outcome(string $key): ?RuleOutcome
    {
        return $this->outcomes[$key] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'computed_at' => $this->computedAt->toIso8601String(),
            'outcomes' => array_values(array_map(fn (RuleOutcome $outcome) => [
                'key' => $outcome->key,
                'state' => $outcome->state->value,
                'until' => $outcome->until?->toDateString(),
                'answer' => $outcome->answer,
                'reason' => $outcome->reason,
                // The nudge's own key is the outcome's key, so it is not stored twice.
                'nudge' => $outcome->nudge === null ? null : [
                    'title' => $outcome->nudge->title,
                    'body' => $outcome->nudge->body,
                    'cta_label' => $outcome->nudge->ctaLabel,
                    'cta_url' => $outcome->nudge->ctaUrl,
                    'severity' => $outcome->nudge->severity->value,
                    'context' => $outcome->nudge->context,
                    'action' => $outcome->nudge->action?->toArray(),
                ],
            ], $this->outcomes)),
        ];
    }

    /**
     * Rebuild from a cached payload, or null if it cannot be trusted.
     *
     * `$knownKeys` is passed in rather than read from GuidanceRegistry so this
     * stays a value object with no container behind it. It matters: a rule
     * deleted between releases leaves its key in a warm payload, and the page
     * would then ask the registry for a rule that no longer exists — the
     * unguarded-lookup bug the accounts-off rule warns about, arriving by a
     * different door.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $knownKeys
     */
    public static function fromArray(array $data, array $knownKeys): ?self
    {
        if (! is_string($data['computed_at'] ?? null) || ! is_array($data['outcomes'] ?? null)) {
            return null;
        }

        try {
            $computedAt = CarbonImmutable::parse($data['computed_at']);
        } catch (Throwable) {
            return null;
        }

        $outcomes = [];

        foreach ($data['outcomes'] as $row) {
            if (! is_array($row) || ! is_string($row['key'] ?? null)) {
                continue;
            }

            $state = RuleState::tryFrom((string) ($row['state'] ?? ''));

            if ($state === null || ! in_array($row['key'], $knownKeys, true)) {
                continue;
            }

            $outcomes[$row['key']] = new RuleOutcome(
                key: $row['key'],
                state: $state,
                nudge: self::nudgeFromArray($row['key'], $row['nudge'] ?? null),
                until: is_string($row['until'] ?? null) ? CarbonImmutable::parse($row['until']) : null,
                answer: is_string($row['answer'] ?? null) ? $row['answer'] : null,
                reason: is_string($row['reason'] ?? null) ? $row['reason'] : null,
            );
        }

        return new self($computedAt, $outcomes);
    }

    private static function nudgeFromArray(string $key, mixed $data): ?Nudge
    {
        if (! is_array($data)) {
            return null;
        }

        return new Nudge(
            key: $key,
            title: (string) ($data['title'] ?? ''),
            body: (string) ($data['body'] ?? ''),
            ctaLabel: (string) ($data['cta_label'] ?? ''),
            ctaUrl: (string) ($data['cta_url'] ?? ''),
            // A severity retired by a deploy falls back to the quiet one rather
            // than throwing; drawing a warning as info is the safe direction.
            severity: Severity::tryFrom((string) ($data['severity'] ?? '')) ?? Severity::Info,
            context: is_array($data['context'] ?? null) ? $data['context'] : [],
            action: NudgeAction::fromArray($data['action'] ?? null),
        );
    }
}
