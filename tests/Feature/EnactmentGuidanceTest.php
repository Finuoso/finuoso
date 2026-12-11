<?php

namespace Tests\Feature;

use App\Enactment\EnactmentKind;
use App\Guidance\RuleState;
use App\Models\EnactmentItem;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The nudge that notices a plan sitting in the records with the world not
 * caught up to it yet.
 *
 * The last test here is the important one: this rule must offer **no `done`
 * control**. See EnactmentStaleRule's docblock — a rule-level "done" over a
 * list of demonstrably-not-done items is the exact confident wrong answer the
 * feature exists to remove, and the per-item tick already makes completion
 * readable straight out of the data.
 */
class EnactmentGuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function item(array $attributes = []): EnactmentItem
    {
        return EnactmentItem::create($attributes + [
            'user_id' => $this->user->id,
            'source_type' => EnactmentItem::SOURCE_DEBT_PLAN,
            'source_id' => 1,
            'source_label' => 'Snowball 2027',
            'kind' => EnactmentKind::RequestRate,
            'subject' => 'Chase',
            'title' => 'Get Chase onto 4.9%.',
            'sort_order' => 0,
            'applied_at' => now()->subDays(30),
        ]);
    }

    private function outcome(): ?object
    {
        return app(GuidanceEvaluator::class)
            ->snapshot($this->user)
            ->outcomes['enactment-stale'] ?? null;
    }

    public function test_it_is_dormant_until_something_has_been_applied(): void
    {
        $outcome = $this->outcome();

        $this->assertSame(RuleState::Waiting, $outcome->state);
        $this->assertStringContainsString('once you apply a plan', $outcome->reason);
    }

    /**
     * Somebody who applied a plan this morning is quite possibly on the phone
     * about it. A nudge then would be the app talking over them.
     */
    public function test_it_stays_quiet_inside_the_freshness_window(): void
    {
        $this->item(['applied_at' => now()->subDay()]);

        $this->assertNull($this->outcome()->nudge);
    }

    public function test_it_speaks_once_the_oldest_item_has_been_sitting(): void
    {
        $this->item();

        $nudge = $this->outcome()->nudge;

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Snowball 2027', $nudge->title);
        $this->assertStringContainsString('one of its changes is', $nudge->title);
        $this->assertSame(route('enactment.index'), $nudge->ctaUrl);
    }

    public function test_it_counts_every_open_item_not_just_the_oldest(): void
    {
        $this->item();
        $this->item(['title' => 'Move a balance', 'applied_at' => now()->subDays(20)]);

        $this->assertStringContainsString('2 of its changes are', $this->outcome()->nudge->title);
    }

    /**
     * The point of the per-item tick: completion is readable straight out of
     * the data, so the rule retires itself without any stored answer.
     */
    public function test_ticking_the_last_item_makes_it_go_quiet_on_its_own(): void
    {
        $item = $this->item();

        $this->putJson("/follow-ups/{$item->id}", ['done' => true])->assertOk();

        $this->assertSame(RuleState::Waiting, $this->outcome()->state);
    }

    /**
     * The finding this rule exists to record. `done` is fully built and wholly
     * unreachable, and this is not the rule that changes that — a rule marked
     * done over open items would have the two contradicting each other.
     */
    public function test_the_nudge_offers_later_and_dismiss_but_never_done(): void
    {
        $this->item();

        $html = $this->get('/guidance')->assertOk()->getContent();

        // The page draws the rule's label and the nudge's body, not its title.
        $this->assertStringContainsString('Changes you have not made yet', $html);
        $this->assertStringContainsString('See what is left', $html);
        // Later and dismiss are the two rows of the one Dismiss button's chooser.
        $this->assertStringContainsString('data-bs-target="#guidanceDismissModal"', $html);
        $this->assertStringContainsString('data-guidance-choice="snooze"', $html);
        $this->assertStringContainsString('data-guidance-choice="dismiss"', $html);

        // The finding: `done` stays unreachable, here as everywhere else.
        $this->assertStringNotContainsString('data-guidance-action="done"', $html);
        $this->assertStringNotContainsString('data-guidance-choice="done"', $html);
    }
}
