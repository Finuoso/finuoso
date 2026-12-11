<?php

namespace Tests\Unit;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRegistry;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\RuleOutcome;
use App\Guidance\RuleState;
use App\Models\User;
use App\Models\UserNudge;
use App\Services\GuidanceEvaluator;
use App\Support\ViewPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * The evaluator against rules invented here rather than the five real ones, so a
 * seed rule changing its priority or its cadence cannot quietly rewrite what this
 * file claims to prove. GuidanceTest covers the real five end to end.
 */
class GuidanceEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_nudges_come_back_in_priority_order(): void
    {
        $evaluator = $this->evaluator([
            $this->rule('late', priority: 90),
            $this->rule('early', priority: 10),
            $this->rule('middle', priority: 50),
        ]);

        $this->assertSame(
            ['early', 'middle', 'late'],
            $evaluator->for($this->user)->pluck('key')->all(),
        );
    }

    public function test_a_rule_that_does_not_apply_is_left_out(): void
    {
        $evaluator = $this->evaluator([
            $this->rule('applies'),
            $this->rule('silent', applies: false),
        ]);

        $this->assertSame(['applies'], $evaluator->for($this->user)->pluck('key')->all());
    }

    public function test_a_dismissed_nudge_is_suppressed(): void
    {
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);

        $evaluator = $this->evaluator([$this->rule('a'), $this->rule('b')]);

        $this->assertSame(['b'], $evaluator->for($this->user)->pluck('key')->all());
    }

    public function test_a_done_nudge_is_suppressed_too(): void
    {
        UserNudge::factory()->for($this->user)->done()->create(['key' => 'a']);

        $this->assertTrue($this->evaluator([$this->rule('a')])->for($this->user)->isEmpty());
    }

    public function test_a_monthly_cadence_releases_a_dismissal_in_the_next_month(): void
    {
        $rule = $this->rule('a', cadence: Cadence::Monthly);

        $nudge = UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);
        // The answer's age is read off updated_at, which is why this is set
        // directly rather than by traveling: it is the invariant under test.
        $nudge->forceFill(['updated_at' => now()->subMonthNoOverflow()->startOfMonth()])->saveQuietly();

        $this->assertSame(['a'], $this->evaluator([$rule])->for($this->user)->pluck('key')->all());
    }

    public function test_a_monthly_cadence_holds_a_dismissal_within_the_same_month(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(20));

        $rule = $this->rule('a', cadence: Cadence::Monthly);
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);

        $this->assertTrue($this->evaluator([$rule])->for($this->user)->isEmpty());
    }

    public function test_an_annual_cadence_outlasts_a_month(): void
    {
        $rule = $this->rule('a', cadence: Cadence::Annually);

        $nudge = UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);
        $nudge->forceFill(['updated_at' => now()->startOfYear()])->saveQuietly();

        $this->assertTrue($this->evaluator([$rule])->for($this->user)->isEmpty());
    }

    public function test_a_once_cadence_never_releases(): void
    {
        $rule = $this->rule('a', cadence: Cadence::Once);

        $nudge = UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);
        $nudge->forceFill(['updated_at' => now()->subYears(5)])->saveQuietly();

        $this->assertTrue($this->evaluator([$rule])->for($this->user)->isEmpty());
    }

    // ------------------------------------------------------- suppression preview

    public function test_dismiss_until_is_the_start_of_the_next_period(): void
    {
        $this->travelTo(now()->setDate(2026, 8, 29));

        $evaluator = $this->evaluator([$this->rule('a', cadence: Cadence::Monthly)]);

        $this->assertTrue($evaluator->dismissUntil('a')->isSameDay(now()->startOfMonth()->addMonth()));
    }

    public function test_dismiss_until_is_null_for_a_once_cadence(): void
    {
        $evaluator = $this->evaluator([$this->rule('a', cadence: Cadence::Once)]);

        $this->assertNull($evaluator->dismissUntil('a'));
    }

    public function test_only_not_now_is_dated_and_got_it_names_its_cycle_for_a_monthly_cadence(): void
    {
        $this->travelTo(now()->setDate(2026, 8, 29));

        $evaluator = $this->evaluator([$this->rule('a', cadence: Cadence::Monthly)]);
        $choices = $evaluator->suppressionChoices('a');

        // Monthly snoozes a week: Sep 5, while the answer is checked fresh on the
        // 1st. Dating both titles read as one choice with two dates, the later
        // one on the snooze, so only the snooze's title carries one.
        $this->assertSame('Not now — remind me Sep 5', $choices['later']['title']);
        $this->assertStringContainsString('hidden until Sep 5', $choices['later']['text']);
        $this->assertStringContainsString('if it still applies', $choices['later']['text']);
        $this->assertSame('Got it — hide it for this month', $choices['dismiss']['title']);
        $this->assertStringContainsString('checked fresh from Sep 1', $choices['dismiss']['text']);
        $this->assertStringContainsString('only shows again if it applies then', $choices['dismiss']['text']);
    }

    public function test_got_it_never_claims_the_thing_is_done(): void
    {
        foreach (Cadence::cases() as $cadence) {
            $evaluator = $this->evaluator([$this->rule('a', cadence: $cadence)]);
            $choices = $evaluator->suppressionChoices('a');

            // The guidance rule in docs/enactment-rules.md: nothing sends `done`,
            // so the copy must not read as if it had.
            $this->assertStringNotContainsStringIgnoringCase('done', $choices['dismiss']['title'].' '.$choices['dismiss']['text'], $cadence->value);
            $this->assertStringStartsWith('Got it — ', $choices['dismiss']['title'], $cadence->value);
        }
    }

    public function test_a_date_in_another_year_says_its_year(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 10));

        $evaluator = $this->evaluator([$this->rule('a', cadence: Cadence::Annually)]);
        $choices = $evaluator->suppressionChoices('a');

        $this->assertSame('Got it — hide it for this year', $choices['dismiss']['title']);
        $this->assertStringContainsString('checked fresh from Jan 1, 2027', $choices['dismiss']['text']);
        $this->assertSame('Not now — remind me Jan 9, 2027', $choices['later']['title']);
    }

    public function test_an_always_answer_is_checked_fresh_tomorrow(): void
    {
        $evaluator = $this->evaluator([$this->rule('a', cadence: Cadence::Always)]);
        $choices = $evaluator->suppressionChoices('a');

        $this->assertSame('Got it — hide it for today', $choices['dismiss']['title']);
        $this->assertStringContainsString('checked fresh tomorrow', $choices['dismiss']['text']);
    }

    public function test_a_rule_that_re_arms_says_it_may_come_back_sooner(): void
    {
        $rearming = new class extends GuidanceRule
        {
            public function key(): string
            {
                return 'rearming';
            }

            public function label(): string
            {
                return 'Rearming';
            }

            public function evaluate(User $user): ?Nudge
            {
                return null;
            }

            public function cadence(): Cadence
            {
                return Cadence::Annually;
            }

            public function rearms(Nudge $nudge, array $answered): bool
            {
                return true;
            }
        };

        $this->assertTrue($rearming->rearmsEarly());
        $this->assertFalse($this->rule('a', cadence: Cadence::Annually)->rearmsEarly());

        $this->assertStringContainsString('comes back sooner', $this->evaluator([$rearming])->suppressionChoices('rearming')['dismiss']['text']);
        $this->assertStringNotContainsString('sooner', $this->evaluator([$this->rule('a', cadence: Cadence::Annually)])->suppressionChoices('a')['dismiss']['text']);
        // A snooze is never re-armed, so Later never says so.
        $this->assertStringNotContainsString('sooner', $this->evaluator([$rearming])->suppressionChoices('rearming')['later']['text']);
    }

    public function test_a_once_dismissal_has_no_date_and_says_how_to_undo_it(): void
    {
        $evaluator = $this->evaluator([$this->rule('a', cadence: Cadence::Once)]);
        $choices = $evaluator->suppressionChoices('a');

        $this->assertSame("Got it — don't show this again", $choices['dismiss']['title']);
        $this->assertStringContainsString('Suggestions can bring it back', $choices['dismiss']['text']);
        // Not now still snoozes to a real date even when the answer has none.
        $this->assertStringStartsWith('Not now — remind me ', $choices['later']['title']);
    }

    public function test_a_snooze_holds_until_its_date_and_then_lets_go(): void
    {
        UserNudge::factory()->for($this->user)->create([
            'key' => 'a',
            'snoozed_until' => today()->addDays(3),
        ]);

        $this->assertTrue($this->evaluator([$this->rule('a')])->for($this->user)->isEmpty());

        // On the date itself, not the day after: "remind me in three days" means
        // the third day.
        $this->travelTo(today()->addDays(3));

        $this->assertSame(['a'], $this->evaluator([$this->rule('a')])->for($this->user)->pluck('key')->all());
    }

    /**
     * Showing a nudge again is what spends the old answer. Without this the write
     * that records the showing would move updated_at forward while the row still
     * read `dismissed`, and the rule would re-suppress itself for another whole
     * period — visible only on the one day a period turns over.
     */
    public function test_showing_a_released_nudge_reopens_its_row(): void
    {
        $rule = $this->rule('a', cadence: Cadence::Monthly);

        $nudge = UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);
        $nudge->forceFill(['updated_at' => now()->subMonthNoOverflow()->startOfMonth()])->saveQuietly();

        $this->evaluator([$rule])->for($this->user);

        $this->assertSame(UserNudge::STATE_OPEN, $nudge->fresh()->state);
        // And it keeps coming back on the next request, rather than only on the
        // first day of the month.
        $this->assertSame(['a'], $this->evaluator([$rule])->for($this->user)->pluck('key')->all());
    }

    public function test_requires_accounts_rules_are_filtered_when_accounts_are_off(): void
    {
        $rules = [$this->rule('everyone'), $this->rule('ledger-only', requiresAccounts: true)];

        $this->assertSame(
            ['everyone', 'ledger-only'],
            $this->evaluator($rules)->for($this->user)->pluck('key')->all(),
        );

        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');

        $this->assertSame(['everyone'], $this->evaluator($rules)->for($this->user)->pluck('key')->all());
    }

    public function test_a_rule_that_does_not_speak_in_app_is_filtered(): void
    {
        $evaluator = $this->evaluator([
            $this->rule('shown'),
            $this->rule('email-only', channels: [Channel::Email]),
        ]);

        $this->assertSame(['shown'], $evaluator->for($this->user)->pluck('key')->all());
    }

    // ---------------------------------------------------------------- snapshot

    public function test_the_snapshot_places_every_rule_in_a_state(): void
    {
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'answered']);

        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');

        $snapshot = $this->evaluator([
            $this->rule('speaking'),
            // Still true, but the user has already answered it. This is the state
            // the two nudge surfaces cannot express and the whole reason the
            // guidance page reads a snapshot rather than a list of nudges.
            $this->rule('answered'),
            $this->rule('silent', applies: false),
            // Applies to nobody yet: its prerequisites are unmet, which is a
            // different thing from having nothing to report and used to be told
            // to the user as "All clear".
            $this->rule('too-early', dormantReason: 'once you have categories'),
            $this->rule('ledger-only', requiresAccounts: true),
        ])->snapshot($this->user);

        $this->assertSame(RuleState::Showing, $snapshot->outcome('speaking')->state);
        $this->assertSame(RuleState::Dismissed, $snapshot->outcome('answered')->state);
        $this->assertSame(RuleState::Quiet, $snapshot->outcome('silent')->state);
        $this->assertSame(RuleState::Waiting, $snapshot->outcome('too-early')->state);
        $this->assertSame(RuleState::Unavailable, $snapshot->outcome('ledger-only')->state);

        // Only the free one reaches the surfaces.
        $this->assertSame(['speaking'], $snapshot->showing()->pluck('key')->all());

        // A rule that did not apply produced nothing to say; a withheld one kept
        // its nudge, which is what lets the page show what it is holding back.
        $this->assertNull($snapshot->outcome('silent')->nudge);
        $this->assertNotNull($snapshot->outcome('answered')->nudge);
        $this->assertSame(RuleOutcome::ANSWER_DISMISSED, $snapshot->outcome('answered')->answer);
        // Cadence::Once never expires, so there is no date to promise.
        $this->assertNull($snapshot->outcome('answered')->until);
    }

    // --------------------------------------------------------------- dormancy

    public function test_a_dormant_rule_reports_why_it_is_waiting(): void
    {
        $outcome = $this->evaluator([$this->rule('a', dormantReason: 'once you have categories')])
            ->snapshot($this->user)
            ->outcome('a');

        $this->assertSame(RuleState::Waiting, $outcome->state);
        $this->assertSame('once you have categories', $outcome->reason);

        // The mirror of `answer`: the app has not asked, so the user has said
        // nothing back, and there is no nudge held in reserve either.
        $this->assertNull($outcome->answer);
        $this->assertNull($outcome->nudge);
    }

    /**
     * The pre-gate guarantee, and the reason dormancy is its own method rather
     * than another null out of evaluate(): a rule backed by a projector must not
     * run one to discover it had nothing to say. The volume
     * rule in docs/guidance-framework.md asks it of every projector-backed rule.
     */
    public function test_a_dormant_rule_is_never_evaluated(): void
    {
        $snapshot = $this->evaluator([$this->explodingRule('a')])->snapshot($this->user);

        $this->assertSame(RuleState::Waiting, $snapshot->outcome('a')->state);
        $this->assertTrue($snapshot->showing()->isEmpty());
    }

    /**
     * Dormancy outranks a stored answer, and the row survives it: a rule the user
     * dismissed which later loses a prerequisite has nothing to say, but that
     * answer must still stand when the rule wakes back up.
     */
    public function test_dormancy_outranks_a_stored_answer_without_spending_it(): void
    {
        $row = UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);

        $outcome = $this->evaluator([$this->rule('a', dormantReason: 'once you have categories')])
            ->snapshot($this->user)
            ->outcome('a');

        $this->assertSame(RuleState::Waiting, $outcome->state);
        $this->assertNull($outcome->answer);

        $this->assertSame(UserNudge::STATE_DISMISSED, $row->fresh()->state);
    }

    public function test_a_snoozed_rule_reports_its_snooze_date(): void
    {
        UserNudge::factory()->for($this->user)->create([
            'key' => 'a',
            'snoozed_until' => today()->addDays(7),
        ]);

        $outcome = $this->evaluator([$this->rule('a', cadence: Cadence::Monthly)])
            ->snapshot($this->user)
            ->outcome('a');

        // The snooze wins over the cadence, matching the order speaks() rejects
        // in — a snoozed row is still `open`, so reading state alone says nothing.
        $this->assertSame(RuleOutcome::ANSWER_SNOOZED, $outcome->answer);
        $this->assertSame(today()->addDays(7)->toDateString(), $outcome->until->toDateString());
    }

    public function test_a_dismissed_monthly_rule_reports_when_it_returns(): void
    {
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'a']);

        $outcome = $this->evaluator([$this->rule('a', cadence: Cadence::Monthly)])
            ->snapshot($this->user)
            ->outcome('a');

        $this->assertSame(RuleOutcome::ANSWER_DISMISSED, $outcome->answer);
        $this->assertSame(
            now()->startOfMonth()->addMonth()->toDateString(),
            $outcome->until->toDateString(),
        );
    }

    public function test_the_result_is_memoized_for_the_request(): void
    {
        $rule = $this->countingRule('a');
        $evaluator = $this->evaluator([$rule]);

        $evaluator->for($this->user);
        $evaluator->for($this->user);
        $evaluator->for($this->user);

        $this->assertSame(1, $rule::$evaluations, 'The rules ran more than once on one request.');

        // And forget() is what a write uses to drop it.
        $evaluator->forget($this->user);
        $evaluator->for($this->user);

        $this->assertSame(2, $rule::$evaluations);
    }

    public function test_the_off_switch_silences_everything(): void
    {
        $this->user->settings()->create(['view_preferences' => ['guidance.enabled' => false]]);
        $this->user->unsetRelation('settings');

        $this->assertFalse(ViewPreference::get('guidance.enabled'));
        $this->assertTrue($this->evaluator([$this->rule('a')])->for($this->user)->isEmpty());
    }

    public function test_showing_a_nudge_records_it(): void
    {
        $evaluator = $this->evaluator([$this->rule('a')]);
        $evaluator->for($this->user);

        $row = UserNudge::query()->where('key', 'a')->sole();
        $this->assertSame(1, $row->shown_count);
        $this->assertNotNull($row->last_shown_at);
        $this->assertSame(['seen' => true], $row->context);

        $evaluator->forget($this->user);
        $evaluator->for($this->user);

        $this->assertSame(2, $row->fresh()->shown_count);
    }

    /**
     * A stored row whose rule is hidden must resolve rather than fatal — the
     * unguarded-lookup bug the accounts-off rule warns about.
     */
    public function test_a_stored_row_for_a_hidden_rule_does_not_fatal(): void
    {
        UserNudge::factory()->for($this->user)->dismissed()->create(['key' => 'ledger-only']);

        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');

        $evaluator = $this->evaluator([
            $this->rule('everyone'),
            $this->rule('ledger-only', requiresAccounts: true),
        ]);

        $this->assertSame(['everyone'], $evaluator->for($this->user)->pluck('key')->all());
    }

    /** @param  list<GuidanceRule>  $rules */
    private function evaluator(array $rules): GuidanceEvaluator
    {
        $keyed = [];
        foreach ($rules as $rule) {
            $keyed[$rule->key()] = $rule;
        }

        return new GuidanceEvaluator($this->registry($keyed));
    }

    /**
     * A registry over invented rules. all() is overridden and available() is not,
     * so the real requiresAccounts filtering is what these tests exercise.
     *
     * @param  array<string, GuidanceRule>  $rules
     */
    private function registry(array $rules): GuidanceRegistry
    {
        return new class($rules) extends GuidanceRegistry
        {
            /** @param array<string, GuidanceRule> $rules */
            public function __construct(private array $rules)
            {
                // Deliberately not calling parent::__construct: nothing here
                // resolves out of the container.
            }

            public function keys(): array
            {
                return array_keys($this->rules);
            }

            public function has(string $key): bool
            {
                return isset($this->rules[$key]);
            }

            public function get(string $key): GuidanceRule
            {
                return $this->rules[$key];
            }

            public function all(): array
            {
                return $this->rules;
            }
        };
    }

    /** @param list<Channel>|null $channels */
    private function rule(
        string $key,
        int $priority = 100,
        bool $applies = true,
        Cadence $cadence = Cadence::Once,
        bool $requiresAccounts = false,
        ?array $channels = null,
        ?string $dormantReason = null,
    ): GuidanceRule {
        return new class($key, $priority, $applies, $cadence, $requiresAccounts, $channels ?? [Channel::InApp], $dormantReason) extends GuidanceRule
        {
            public function __construct(
                private string $ruleKey,
                private int $rulePriority,
                private bool $applies,
                private Cadence $ruleCadence,
                private bool $needsAccounts,
                private array $ruleChannels,
                private ?string $reason,
            ) {}

            public function dormantReason(User $user): ?string
            {
                return $this->reason;
            }

            public function key(): string
            {
                return $this->ruleKey;
            }

            public function label(): string
            {
                return $this->ruleKey;
            }

            public function priority(): int
            {
                return $this->rulePriority;
            }

            public function cadence(): Cadence
            {
                return $this->ruleCadence;
            }

            public function requiresAccounts(): bool
            {
                return $this->needsAccounts;
            }

            public function channels(): array
            {
                return $this->ruleChannels;
            }

            public function evaluate(User $user): ?Nudge
            {
                return $this->applies
                    ? new Nudge($this->ruleKey, 'T', 'B', 'Go', '/', context: ['seen' => true])
                    : null;
            }
        };
    }

    /**
     * A dormant rule whose evaluate() cannot be called without failing the test.
     * Throwing rather than counting, because the claim is that the expensive half
     * never runs at all and a count would let a future refactor loosen that to
     * "runs, but its answer is discarded".
     */
    private function explodingRule(string $key): GuidanceRule
    {
        return new class($key) extends GuidanceRule
        {
            public function __construct(private string $ruleKey) {}

            public function key(): string
            {
                return $this->ruleKey;
            }

            public function label(): string
            {
                return $this->ruleKey;
            }

            public function dormantReason(User $user): ?string
            {
                return 'once you have categories';
            }

            public function evaluate(User $user): ?Nudge
            {
                throw new RuntimeException('evaluate() ran on a dormant rule.');
            }
        };
    }

    /** A rule that counts how many times it was asked — for the memoization test. */
    private function countingRule(string $key): GuidanceRule
    {
        return new class($key) extends GuidanceRule
        {
            public static int $evaluations = 0;

            public function __construct(private string $ruleKey)
            {
                self::$evaluations = 0;
            }

            public function key(): string
            {
                return $this->ruleKey;
            }

            public function label(): string
            {
                return $this->ruleKey;
            }

            public function evaluate(User $user): ?Nudge
            {
                self::$evaluations++;

                return new Nudge($this->ruleKey, 'T', 'B', 'Go', '/');
            }
        };
    }
}
