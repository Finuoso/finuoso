<?php

namespace Tests\Unit;

use App\Guidance\GuidanceSnapshot;
use App\Guidance\Nudge;
use App\Guidance\RuleOutcome;
use App\Guidance\RuleState;
use App\Guidance\Severity;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The cached shape, and specifically its behavior when the payload is not what
 * this release expects.
 *
 * That is not a hypothetical: the cache store is the database in every
 * environment, so an entry outlives the release that wrote it, and deploy.sh
 * flushes nothing. GuidanceEvaluator::CACHE_VERSION is the deliberate guard;
 * these tests pin the backstop for forgetting to bump it.
 */
class GuidanceSnapshotTest extends TestCase
{
    public function test_it_survives_a_round_trip(): void
    {
        $snapshot = new GuidanceSnapshot(
            Carbon::parse('2026-08-14 09:30:00'),
            [
                'a' => new RuleOutcome('a', RuleState::Showing, $this->nudge('a', Severity::Warning)),
                'b' => new RuleOutcome(
                    key: 'b',
                    state: RuleState::Dismissed,
                    nudge: $this->nudge('b'),
                    until: Carbon::parse('2026-09-01'),
                    answer: RuleOutcome::ANSWER_SNOOZED,
                ),
                'c' => new RuleOutcome('c', RuleState::Quiet),
                'd' => new RuleOutcome('d', RuleState::Waiting, reason: 'once you have categories'),
            ],
        );

        $rebuilt = GuidanceSnapshot::fromArray($snapshot->toArray(), ['a', 'b', 'c', 'd']);

        $this->assertNotNull($rebuilt);
        $this->assertTrue($rebuilt->computedAt->equalTo($snapshot->computedAt));
        $this->assertSame(['a', 'b', 'c', 'd'], array_keys($rebuilt->outcomes));
        $this->assertSame(['a'], $rebuilt->showing()->pluck('key')->all());

        $dismissed = $rebuilt->outcome('b');
        $this->assertSame(RuleState::Dismissed, $dismissed->state);
        $this->assertSame(RuleOutcome::ANSWER_SNOOZED, $dismissed->answer);
        $this->assertSame('2026-09-01', $dismissed->until->toDateString());
        $this->assertSame(Severity::Warning, $rebuilt->outcome('a')->nudge->severity);
        $this->assertNull($rebuilt->outcome('c')->nudge);

        // The dormancy reason is the one field v2 added; a payload that lost it
        // would send every waiting rule back to saying nothing about itself.
        $this->assertSame(RuleState::Waiting, $rebuilt->outcome('d')->state);
        $this->assertSame('once you have categories', $rebuilt->outcome('d')->reason);
    }

    public function test_a_key_the_registry_no_longer_knows_is_dropped(): void
    {
        // The failure this prevents: a rule deleted between releases leaves its
        // key in a warm payload, and the guidance page then asks the registry for
        // a rule that is not there — an unguarded lookup, fataling on a page load.
        $payload = (new GuidanceSnapshot(now(), [
            'kept' => new RuleOutcome('kept', RuleState::Quiet),
            'retired' => new RuleOutcome('retired', RuleState::Showing, $this->nudge('retired')),
        ]))->toArray();

        $rebuilt = GuidanceSnapshot::fromArray($payload, ['kept']);

        $this->assertSame(['kept'], array_keys($rebuilt->outcomes));
        $this->assertTrue($rebuilt->showing()->isEmpty());
    }

    public function test_a_retired_severity_falls_back_rather_than_throwing(): void
    {
        $payload = (new GuidanceSnapshot(now(), [
            'a' => new RuleOutcome('a', RuleState::Showing, $this->nudge('a')),
        ]))->toArray();

        $payload['outcomes'][0]['nudge']['severity'] = 'apocalyptic';

        $rebuilt = GuidanceSnapshot::fromArray($payload, ['a']);

        // Drawn quietly rather than not at all: losing a severity must not lose
        // the nudge, and info is the safe direction to be wrong in.
        $this->assertSame(Severity::Info, $rebuilt->outcome('a')->nudge->severity);
    }

    public function test_a_retired_state_drops_only_that_row(): void
    {
        $payload = (new GuidanceSnapshot(now(), [
            'a' => new RuleOutcome('a', RuleState::Quiet),
            'b' => new RuleOutcome('b', RuleState::Quiet),
        ]))->toArray();

        $payload['outcomes'][0]['state'] = 'contemplative';

        $rebuilt = GuidanceSnapshot::fromArray($payload, ['a', 'b']);

        $this->assertSame(['b'], array_keys($rebuilt->outcomes));
    }

    public function test_an_unusable_payload_reads_as_a_miss(): void
    {
        // Null rather than an exception, because the caller's answer to "I cannot
        // read this" is simply to run the rules again.
        $unusable = [
            'empty' => [],
            'no timestamp' => ['outcomes' => []],
            'no outcomes' => ['computed_at' => '2026-08-14T09:30:00+00:00'],
            'unparseable timestamp' => ['computed_at' => 'whenever', 'outcomes' => []],
        ];

        foreach ($unusable as $why => $payload) {
            $this->assertNull(GuidanceSnapshot::fromArray($payload, ['a']), $why);
        }
    }

    private function nudge(string $key, Severity $severity = Severity::Info): Nudge
    {
        return new Nudge(
            key: $key,
            title: "Title {$key}",
            body: "Body {$key}",
            ctaLabel: 'Go',
            ctaUrl: '/somewhere',
            severity: $severity,
            context: ['count' => 2],
        );
    }
}
