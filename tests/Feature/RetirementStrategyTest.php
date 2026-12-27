<?php

namespace Tests\Feature;

use App\Enums\RiskProfile;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use App\Services\RetirementStrategyApplier;
use App\Support\Glidepath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RetirementStrategyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        // A preset's mix is a point on the glide path, so every figure this file
        // asserts depends on how far the fixture is from retiring — and would
        // drift with the wall clock if "now" were left real. Pinned, the same
        // way DebtGuidanceTest pins its own date-sensitive fixtures.
        //
        // 1986-01-15 against 2026-01-01 is a shade over 25 years from retiring
        // at 65, which puts the fixture on the plateau where Moderate is
        // 90/10/0. A strategy overriding the age to 62 comes off it.
        Carbon::setTestNow(Carbon::create(2026, 1, 1));

        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Steady',
            'risk_profile' => 'moderate',
        ];
    }

    public function test_strategy_crud_returns_to_the_strategies_tab(): void
    {
        RetirementAccount::factory()->for($this->user)->create();

        $this->post('/retirement-strategies', $this->payload())
            ->assertRedirect('/retirement/strategies');

        $strategy = RetirementStrategy::firstOrFail();
        $this->assertSame($this->user->id, $strategy->user_id);
        $this->assertSame(RiskProfile::Moderate, $strategy->risk_profile);

        $this->put("/retirement-strategies/{$strategy->id}", $this->payload([
            'name' => 'Steadier', 'retirement_age' => 62,
        ]))->assertRedirect('/retirement/strategies');

        $this->assertSame('Steadier', $strategy->refresh()->name);
        $this->assertSame(62, $strategy->retirement_age);

        $this->delete("/retirement-strategies/{$strategy->id}")
            ->assertRedirect('/retirement/strategies');
        $this->assertSame(0, RetirementStrategy::count());
    }

    public function test_names_are_unique_per_user(): void
    {
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady']);

        $this->from('/retirement/strategies')
            ->post('/retirement-strategies', $this->payload(['name' => 'Steady']))
            ->assertSessionHasErrors('name');

        // Another user's identical name is not a collision.
        $other = User::factory()->create();
        RetirementStrategy::factory()->for($other)->create(['name' => 'Steady']);
        $this->assertSame(2, RetirementStrategy::count());
    }

    /**
     * A preset states its own numbers, so anything typed into the custom boxes
     * is discarded rather than stored where nothing would ever read it.
     *
     * **Both mixes are custom boxes.** A preset's own allocation lives in
     * RiskProfile::allocation(), and a stored one on the row would outrank that
     * preset's calibrated σ table — the branch RetirementMonteCarloTest can only
     * reach through forceFill().
     */
    public function test_a_preset_discards_custom_rates(): void
    {
        $this->post('/retirement-strategies', $this->payload([
            'risk_profile' => 'aggressive',
            'expected_return_pct' => 12,
            'post_retirement_return_pct' => 11,
            'allocation' => ['stocks' => 20, 'bonds' => 50, 'cash' => 30],
            'post_retirement_allocation' => ['stocks' => 10, 'bonds' => 60, 'cash' => 30],
        ]))->assertRedirect('/retirement/strategies');

        $strategy = RetirementStrategy::firstOrFail();
        $this->assertNull($strategy->expected_return_pct);
        $this->assertNull($strategy->post_retirement_return_pct);
        $this->assertNull($strategy->allocation);
        $this->assertNull($strategy->post_retirement_allocation);

        // And it answers from the glide path instead, read at this fixture's own
        // distance from retiring — 25 years, the plateau, where an aggressive
        // preset is all shares.
        $years = Glidepath::yearsToRetirement(RetirementPlan::first());

        $this->assertSame('100/0/0', RiskProfile::Aggressive->allocation($years)?->shorthand());
        $this->assertEqualsWithDelta(9.0, $strategy->expectedReturn($years), 0.001);
        $this->assertEqualsWithDelta(16.5, $strategy->volatility($years), 0.001);
        // The landing point, which is horizon-free: seven years past retirement
        // wherever that falls.
        $this->assertEqualsWithDelta(6.2, $strategy->postRetirementReturn($years), 0.001);
    }

    /**
     * Either answer will do — a mix, or a rate — which is `required_without` on
     * both, and stating neither is what would leave the strategy silently
     * falling back to the accounts' own rates while claiming to be a strategy.
     */
    public function test_a_custom_strategy_must_state_a_mix_or_a_return(): void
    {
        $this->from('/retirement/strategies')
            ->post('/retirement-strategies', $this->payload(['risk_profile' => 'custom']))
            ->assertSessionHasErrors('expected_return_pct');

        $this->post('/retirement-strategies', $this->payload([
            'risk_profile' => 'custom', 'expected_return_pct' => 7.25,
        ]))->assertRedirect('/retirement/strategies');

        $strategy = RetirementStrategy::firstOrFail();
        $this->assertSame(7.25, $strategy->expectedReturn(25));
        // A Custom strategy sits on no glide path, so with only a rate there is
        // no mix to read a σ off and it falls to the mix that *earns* 7.25% —
        // a 65/35 stock/bond blend — rather than to a zero claiming certainty.
        $this->assertEqualsWithDelta(11.4837, $strategy->volatility(25), 0.001);
        // With no separate drawdown figure it keeps the accumulation rate,
        // which assumes the allocation does not change at retirement.
        $this->assertSame(7.25, $strategy->postRetirementReturn(25));
    }

    /**
     * The ordinary shape now: state what it holds, and both the return and the
     * volatility follow from that one fact.
     */
    public function test_a_custom_strategy_may_state_a_mix_instead_of_a_rate(): void
    {
        $this->post('/retirement-strategies', $this->payload([
            'risk_profile' => 'custom',
            'allocation' => ['stocks' => 70, 'bonds' => 25, 'cash' => 5],
            'post_retirement_allocation' => ['stocks' => 30, 'bonds' => 60, 'cash' => 10],
        ]))->assertRedirect('/retirement/strategies');

        $strategy = RetirementStrategy::firstOrFail();

        $this->assertNull($strategy->expected_return_pct);
        $this->assertSame('70/25/5', $strategy->mix?->shorthand());
        // A stated mix ignores the horizon entirely — it is a fact rather than a
        // point on a path — so both horizons give the same answer.
        $this->assertEqualsWithDelta(7.45, $strategy->expectedReturn(25), 0.001);
        $this->assertEqualsWithDelta(7.45, $strategy->expectedReturn(0), 0.001);
        $this->assertEqualsWithDelta(12.014, $strategy->volatility(25), 0.001);

        // The drawdown mix answers both of its own halves too.
        $this->assertEqualsWithDelta(5.4, $strategy->postRetirementReturn(25), 0.001);
        $this->assertEqualsWithDelta(7.3946, $strategy->drawdownVolatility(25), 0.001);
    }

    /** The form enforces the sum; only a blob already on disk is normalized. */
    public function test_a_mix_that_does_not_add_up_is_refused(): void
    {
        $this->from('/retirement/strategies')
            ->post('/retirement-strategies', $this->payload([
                'risk_profile' => 'custom',
                'allocation' => ['stocks' => 60, 'bonds' => 30, 'cash' => 20],
            ]))
            ->assertSessionHasErrors('allocation');

        $this->from('/retirement/strategies')
            ->post('/retirement-strategies', $this->payload([
                'risk_profile' => 'custom',
                'expected_return_pct' => 7,
                'post_retirement_allocation' => ['stocks' => 10, 'bonds' => 10, 'cash' => 10],
            ]))
            ->assertSessionHasErrors('post_retirement_allocation');
    }

    /** Three blanks are what a form posts when nobody touched the fieldset. */
    public function test_an_untouched_mix_stores_null_rather_than_all_cash(): void
    {
        $this->post('/retirement-strategies', $this->payload([
            'risk_profile' => 'custom',
            'expected_return_pct' => 7,
            'allocation' => ['stocks' => '', 'bonds' => '', 'cash' => ''],
            'post_retirement_allocation' => ['stocks' => 0, 'bonds' => 0, 'cash' => 0],
        ]))->assertRedirect('/retirement/strategies');

        $strategy = RetirementStrategy::firstOrFail();

        $this->assertNull($strategy->allocation);
        $this->assertNull($strategy->post_retirement_allocation);
        $this->assertNull($strategy->mix);
    }

    /**
     * The behavior that could not be expressed before this change, driven
     * through the real page rather than through the model: the *same* saved
     * strategy shows a different portfolio when the reader's distance from
     * retiring changes, because a preset is a point on a glide path.
     *
     * Rendered end to end because that is where it could still be wrong after
     * the units pass — the card reads the horizon from `$plan`, and a partial
     * that quietly fell back to zero would show an at-retirement mix to a
     * thirty-year-old and no unit test would notice.
     */
    public function test_a_presets_mix_on_the_page_follows_the_retirement_age(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Steady', 'risk_profile' => 'moderate',
        ]);

        // Twenty-five years out: the plateau, where a moderate mix is nearly all
        // shares. The card has to say the figure is age-dependent, or "90/10/0"
        // beside the word Moderate reads as a fixed table.
        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertSee('90/10/0')
            ->assertSee('at your age today')
            ->assertSee('8.5%');

        // Bring retirement twenty years closer and the same strategy holds a
        // materially safer portfolio.
        RetirementPlan::first()->update(['target_retirement_age' => 45]);

        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertSee('58/42/0')
            ->assertSee('6.9%')
            ->assertDontSee('90/10/0');
    }

    /** The picker quotes each preset at the reader's own horizon too. */
    public function test_the_risk_picker_quotes_a_mix_at_the_readers_horizon(): void
    {
        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertSee('Moderate — 90/10/0, 8.5% a year')
            ->assertSee('The presets are shown for someone your distance from retiring.');
    }

    /**
     * The card read the glide path at the situation's retirement age and the
     * Overview at the strategy's own, so one strategy showed two rates.
     */
    public function test_the_card_and_the_overview_quote_one_rate_for_a_strategy_that_moves_the_date(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);
        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Early', 'risk_profile' => 'moderate', 'retirement_age' => 45,
        ]);

        $response = $this->get('/retirement')->assertOk();
        $series = collect($response->viewData('curve')['series'])->firstWhere('label', 'Early');
        $rate = rtrim(rtrim(number_format($series['return_pct'], 2), '0'), '.');

        $this->assertNotSame('8.5', $rate, 'the strategy\'s own date must move the mix');
        $this->get('/retirement/strategies')->assertOk()->assertSee('('.$rate.'%)');
    }

    public function test_keeping_the_current_mix_reads_the_accounts_and_changes_none_of_them(): void
    {
        RetirementPlan::first()->update(['post_retirement_allocation' => ['stocks' => 40, 'bonds' => 50, 'cash' => 10]]);
        $account = RetirementAccount::factory()->for($this->user)->create([
            'balance' => 50000, 'monthly_contribution' => 500, 'expected_return_pct' => null,
            'allocation' => ['stocks' => 60, 'bonds' => 35, 'cash' => 5],
        ]);

        $this->get('/retirement/strategies')->assertOk()
            ->assertSee('Keep my current mix — 60/35/5')
            ->assertSee('value="current" selected', false);

        $this->post('/retirement-strategies', $this->payload([
            'name' => 'Stop at 62', 'risk_profile' => 'current', 'retirement_age' => 62,
        ]))->assertSessionHasNoErrors();
        $strategy = RetirementStrategy::firstOrFail();

        $series = $this->get('/retirement')->assertOk()->viewData('curve')['series'];
        $this->assertSame($series[0]['return_pct'], $series[1]['return_pct']);
        $this->assertGreaterThan(0, $series[1]['return_pct']);
        $this->assertLessThan($series[0]['a_at_retirement'], $series[1]['a_at_retirement'], 'fewer years to grow');

        $this->get('/retirement/strategies')->assertOk()
            ->assertSee('60/35/5')
            ->assertSee('as your accounts are now');

        $this->post("/retirement-strategies/{$strategy->id}/apply")->assertSessionHasNoErrors();
        $this->assertSame(62, (int) RetirementPlan::first()->target_retirement_age);
        // Equal, not same: MySQL hands a JSON object back with its keys in its own order.
        $this->assertEquals(['stocks' => 60, 'bonds' => 35, 'cash' => 5], $account->fresh()->allocation);
        $this->assertNull($account->fresh()->expected_return_pct);
    }

    /** With no date of its own either, it is the current course exactly. */
    public function test_keeping_the_current_mix_alone_draws_the_current_course(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['balance' => 50000, 'monthly_contribution' => 500]);
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Same', 'risk_profile' => 'current']);

        $series = $this->get('/retirement')->assertOk()->viewData('curve')['series'];

        foreach (['a', 'b', 'd', 'return_pct', 'retirement_year'] as $key) {
            $this->assertEquals($series[0][$key], $series[1][$key], $key);
        }
    }

    public function test_applying_writes_the_strategy_onto_the_accounts(): void
    {
        $a = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'A', 'monthly_contribution' => 750, 'expected_return_pct' => 5,
        ]);
        $b = RetirementAccount::factory()->for($this->user)->create([
            'name' => 'B', 'monthly_contribution' => 250, 'expected_return_pct' => 3,
        ]);

        $strategy = RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Push', 'risk_profile' => 'moderate',
            'monthly_contribution' => 1600, 'retirement_age' => 62,
        ]);

        $this->post("/retirement-strategies/{$strategy->id}/apply")
            ->assertRedirect('/retirement/strategies');

        // Split 75/25, matching the weights the slider moves them by.
        $this->assertSame('1200.00', $a->refresh()->monthly_contribution);
        $this->assertSame('400.00', $b->refresh()->monthly_contribution);

        // A preset states a *mix*, so applying it writes that mix and clears the
        // typed rate; leaving the override in place would let it keep winning,
        // and the strategy would appear applied while changing nothing.
        //
        // 85/15/0 rather than the 50/50/0 this preset used to write for
        // everybody: the mix is read at the horizon *this strategy* implies,
        // which is 62 rather than the situation's 65, so it sits three years
        // further along the path than the page's own default would.
        foreach ([$a, $b] as $account) {
            $this->assertNull($account->expected_return_pct);
            $this->assertSame('85/15/0', $account->mix->shorthand());
            $this->assertEqualsWithDelta(8.25, $account->resolvedReturn(), 0.01);
        }

        $this->assertSame(62, RetirementPlan::first()->target_retirement_age);
        $this->assertNotNull($strategy->refresh()->applied_at);
    }

    /**
     * The bug this fixes: applying used to resolve a mix only through the
     * preset glide path, which is null by design for Custom, so a Custom
     * strategy's own stated mix was silently never written anywhere. It now
     * wins over the (nonexistent) preset mix, the same order expectedReturn()
     * and RetirementAxis::courses() already resolve it in.
     */
    public function test_applying_a_custom_mix_writes_it_onto_the_accounts(): void
    {
        $account = RetirementAccount::factory()->for($this->user)->create([
            'monthly_contribution' => 500, 'expected_return_pct' => 4,
        ]);

        $strategy = RetirementStrategy::factory()->for($this->user)
            ->mix(70, 25, 5)
            ->create(['name' => 'My own mix']);

        $this->post("/retirement-strategies/{$strategy->id}/apply")
            ->assertRedirect('/retirement/strategies');

        $account->refresh();
        $this->assertSame('70/25/5', $account->mix->shorthand());
        // The stale typed rate is cleared, the same as a preset clears it —
        // otherwise it would keep winning and the strategy would appear
        // applied while changing the account's resolved return not at all.
        $this->assertNull($account->expected_return_pct);
    }

    /**
     * A Custom strategy may state a bare rate instead of a mix — validation
     * allows either. Applying writes it as the account's override, the same
     * precedence RetirementAccount::resolvedReturn() already gives a typed
     * rate over a stated mix, and leaves the account's own mix untouched
     * since none was stated.
     */
    public function test_applying_a_custom_rate_writes_it_as_an_override(): void
    {
        $account = RetirementAccount::factory()->for($this->user)->create([
            'monthly_contribution' => 500,
            'expected_return_pct' => 4,
            'allocation' => ['stocks' => 60, 'bonds' => 30, 'cash' => 10],
        ]);

        $strategy = RetirementStrategy::factory()->for($this->user)
            ->custom(7.25)
            ->create(['name' => 'My own rate']);

        $this->post("/retirement-strategies/{$strategy->id}/apply")
            ->assertRedirect('/retirement/strategies');

        $account->refresh();
        $this->assertSame('7.2500', $account->expected_return_pct);
        $this->assertSame('60/30/10', $account->mix->shorthand());
    }

    /**
     * The badge tracks whether the strategy's own row still says what it said
     * when applied — not whether it matches the live accounts, which would
     * drift on its own as a preset's glide-path horizon moves. Editing what
     * was actually applied (here, the mix) flags it; a rename or a note edit,
     * neither of which the applier ever writes anywhere, does not.
     */
    public function test_editing_an_applied_strategy_flags_drift_only_for_what_was_applied(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $strategy = RetirementStrategy::factory()->for($this->user)
            ->mix(70, 25, 5)
            ->create(['name' => 'Steady']);

        $this->post("/retirement-strategies/{$strategy->id}/apply");
        $strategy->refresh();

        $this->assertFalse($strategy->driftedSinceApplied());

        $strategy->update(['name' => 'Steadier', 'note' => 'renamed only']);
        $this->assertFalse($strategy->refresh()->driftedSinceApplied());

        $strategy->update(['allocation' => ['stocks' => 50, 'bonds' => 40, 'cash' => 10]]);
        $this->assertTrue($strategy->refresh()->driftedSinceApplied());

        // Re-applying is the existing "Apply" button, already repeatable —
        // it overwrites applied_at and applied_snapshot together, so the
        // drifted state clears without any new endpoint.
        $this->post("/retirement-strategies/{$strategy->id}/apply");
        $this->assertFalse($strategy->refresh()->driftedSinceApplied());
    }

    /**
     * preview() has to agree with apply(): the confirm modal must show the
     * Custom mix change rather than silently claiming nothing would happen,
     * which was the other half of the same bug.
     */
    public function test_the_preview_shows_a_customs_own_mix_change(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'name' => '401(k)', 'monthly_contribution' => 500, 'expected_return_pct' => 4,
        ]);

        $strategy = RetirementStrategy::factory()->for($this->user)
            ->mix(70, 25, 5)
            ->create(['name' => 'My own mix']);

        $preview = app(RetirementStrategyApplier::class)->preview(
            $strategy,
            RetirementPlan::first(),
            RetirementAccount::forUser()->get(),
        );

        $this->assertFalse($preview['empty']);
        $this->assertCount(1, $preview['accounts']);
        $this->assertSame('How it is invested', $preview['accounts'][0]['kind']);
        $this->assertStringContainsString('70/25/5', $preview['accounts'][0]['to']);
    }

    /** A strategy applied before applied_snapshot existed has nothing to compare against. */
    public function test_a_strategy_applied_with_no_snapshot_does_not_read_as_drifted(): void
    {
        $strategy = RetirementStrategy::factory()->for($this->user)->applied()->create();

        $this->assertNull($strategy->applied_snapshot);
        $this->assertFalse($strategy->driftedSinceApplied());
    }

    /**
     * The split must add up to exactly what the confirm modal promised — the
     * last account absorbs the rounding remainder.
     */
    public function test_an_applied_contribution_adds_up_to_the_figure_agreed(): void
    {
        foreach (['A', 'B', 'C'] as $name) {
            RetirementAccount::factory()->for($this->user)->create([
                'name' => $name, 'monthly_contribution' => 0,
            ]);
        }

        $strategy = RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Thirds', 'monthly_contribution' => 1000,
        ]);

        $this->post("/retirement-strategies/{$strategy->id}/apply");

        $this->assertSame(
            1000.0,
            (float) RetirementAccount::forUser()->sum('monthly_contribution'),
        );
    }

    /**
     * Nullable means inherit, so a strategy that states nothing changes
     * nothing — and the page offers no Apply button rather than one that would
     * do nothing.
     */
    public function test_a_strategy_that_states_nothing_previews_empty(): void
    {
        RetirementAccount::factory()->for($this->user)->create([
            'monthly_contribution' => 500, 'expected_return_pct' => 6.5,
        ]);

        RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Same as now', 'risk_profile' => 'custom',
            'expected_return_pct' => 6.5,
        ]);

        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertSee('Same as now')
            ->assertDontSee('Apply to my accounts');
    }

    public function test_applying_needs_a_situation(): void
    {
        RetirementPlan::forUser()->delete();
        RetirementAccount::factory()->for($this->user)->create();
        $strategy = RetirementStrategy::factory()->for($this->user)->create();

        $this->from('/retirement/strategies')
            ->post("/retirement-strategies/{$strategy->id}/apply")
            ->assertRedirect('/retirement/strategies')
            ->assertSessionHasErrors();

        $this->assertNull($strategy->refresh()->applied_at);
    }

    public function test_foreign_strategies_are_not_reachable(): void
    {
        $foreign = RetirementStrategy::factory()->create();

        $this->put("/retirement-strategies/{$foreign->id}", $this->payload())->assertNotFound();
        $this->delete("/retirement-strategies/{$foreign->id}")->assertNotFound();
        $this->post("/retirement-strategies/{$foreign->id}/apply")->assertNotFound();
    }

    public function test_the_page_flags_an_applied_strategy_that_has_since_been_edited(): void
    {
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 500]);

        $strategy = RetirementStrategy::factory()->for($this->user)
            ->mix(70, 25, 5)
            ->create(['name' => 'Steady']);

        $this->post("/retirement-strategies/{$strategy->id}/apply");

        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertDontSee('edited since');

        $strategy->update(['allocation' => ['stocks' => 50, 'bonds' => 40, 'cash' => 10]]);

        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertSee('edited since');
    }

    public function test_the_strategies_page_summarises_the_current_course(): void
    {
        RetirementAccount::factory()->for($this->user)->create();
        RetirementStrategy::factory()->for($this->user)->create(['name' => 'Steady']);

        $this->get('/retirement/strategies')
            ->assertOk()
            ->assertSee('Your current course reaches')
            ->assertSee('See the Overview');
    }
}
