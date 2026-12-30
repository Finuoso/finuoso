<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TransferAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private DebtAccount $card;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->card = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 10.4, 'minimum_payment' => 150,
        ]);
    }

    /** The offer from the worked example: 0% for 12 months, 5% fee. */
    private function offer(array $overrides = []): array
    {
        return $overrides + [
            'sources' => [['debt_id' => $this->card->id, 'amount' => null]],
            'name' => 'Promo card',
            'fee_pct' => 5,
            'promo_months' => 12,
            'promo_apr_pct' => 0,
            'goto_apr_pct' => 10.4,
        ];
    }

    public function test_the_form_renders(): void
    {
        // "Offer analyzer" rather than "Balance transfer analyzer": the page
        // now weighs a consolidation loan on the same axes. The route and the
        // class names keep the older word, which is churn without benefit.
        $this->get('/debt-advisor/transfer-analyzer?form=1')
            ->assertOk()
            ->assertSee('Offer analyzer')
            ->assertSee('Rate after the promotion');
    }

    /**
     * A fresh page used to tick the first debt automatically so the form was
     * submittable without a click. That silently modeled an offer against a
     * balance the reader never chose, so nothing is ticked by default now —
     * "Tick at least one balance to move" already covers an empty submit.
     */
    public function test_no_balance_is_ticked_by_default(): void
    {
        $html = $this->get('/debt-advisor/transfer-analyzer?form=1')->assertOk()->getContent();

        preg_match('/<input[^>]*id="anSrc'.$this->card->id.'"[^>]*>/', $html, $match);
        $this->assertNotEmpty($match);
        $this->assertStringNotContainsString('checked', $match[0]);
    }

    /**
     * A frozen, cleared debt keeps its old minimum on purpose even once its
     * balance reaches $0 (the debt plans rule's cleared-debt clamp) — so the figure a checkbox
     * carries for the "this balance costs" readout must be clamped to the
     * balance, or a stale minimum inflates what a $0 balance is said to cost.
     */
    public function test_a_ticked_balances_carried_minimum_never_exceeds_its_balance(): void
    {
        $cleared = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Old Store Card', 'balance' => 0, 'minimum_payment' => 45,
        ]);

        $html = $this->get('/debt-advisor/transfer-analyzer?form=1')->assertOk()->getContent();

        preg_match('/<input[^>]*id="anSrc'.$cleared->id.'"[^>]*>/', $html, $match);
        $this->assertNotEmpty($match);
        $this->assertStringContainsString('data-committed="0"', $match[0]);
    }

    /**
     * The readout and the projection agree: a balance on a pay-by deadline is
     * said to cost what the payoff engine commits for it, which is also what
     * BalanceTransfer falls back to for the new card.
     */
    public function test_a_ticked_balance_on_a_deadline_carries_what_the_engine_commits(): void
    {
        $deadline = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store Card', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 75,
            'pay_by_date' => now()->addMonths(12)->toDateString(),
        ]);
        $committed = app(DebtPayoffCalculator::class)->committedPayment($deadline->fresh());
        $this->assertGreaterThan(75.0, $committed);

        $html = $this->get('/debt-advisor/transfer-analyzer?form=1')->assertOk()->getContent();

        preg_match('/<input[^>]*id="anSrc'.$deadline->id.'"[^>]*>/', $html, $match);
        $this->assertNotEmpty($match);
        $this->assertStringContainsString('data-committed="'.$committed.'"', $match[0]);
    }

    public function test_the_go_to_rate_flips_the_verdict(): void
    {
        // The whole point of the feature: same balance, same fee, same promo.
        // Only the rate that applies afterwards differs.
        $cheap = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        $dear = $this->post('/debt-advisor/transfer-analyzer', $this->offer(['goto_apr_pct' => 24.99]))
            ->assertOk()->viewData('analysis');

        $this->assertSame(300.0, $cheap['fee']);
        $this->assertEqualsWithDelta(1399.35, $cheap['stay_now']['total_cost'], 0.01);
        $this->assertEqualsWithDelta(1034.05, $cheap['transfer_now']['total_cost'], 0.01);
        $this->assertEqualsWithDelta(2933.64, $dear['transfer_now']['total_cost'], 0.01);

        $this->assertLessThan(
            $cheap['stay_now']['total_cost'],
            $cheap['transfer_now']['total_cost'],
            'At a 10.4% go-to rate the transfer should win',
        );
        $this->assertGreaterThan(
            $dear['stay_now']['total_cost'],
            $dear['transfer_now']['total_cost'],
            'At a 24.99% go-to rate the same offer should lose',
        );
    }

    public function test_it_leads_with_paying_more_when_that_beats_the_offer(): void
    {
        // Clearing $6,300 inside 12 months needs ~$525/mo, which pays the card
        // off so fast that staying put at that rate is cheaper than the fee.
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        $this->assertTrue($analysis['payment_differs']);
        $this->assertLessThan(
            $analysis['transfer_now']['total_cost'],
            $analysis['stay_more']['total_cost'],
        );
        $this->assertSame('Paying more beats taking this offer.', $analysis['verdict']->headline);
    }

    public function test_it_names_the_loss_as_well_when_the_offer_is_actively_worse(): void
    {
        // "Pay more" wins here either way, but at a 24.99% go-to rate the
        // transfer is not merely second-best — it costs more than doing
        // nothing, and a reader who cannot raise the payment must be told.
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer(['goto_apr_pct' => 24.99]))
            ->assertOk()->viewData('analysis');

        $verdict = $analysis['verdict'];
        $this->assertSame('Paying more beats taking this offer.', $verdict->headline);
        $this->assertSame('danger', $verdict->tone);
        $this->assertStringContainsString('actively worse', $verdict->detail);

        // …and at the cheaper go-to rate the same headline stays a warning,
        // because the transfer is genuinely the second-best option there
        $mild = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');
        $this->assertSame('warning', $mild['verdict']->tone);
        $this->assertStringNotContainsString('actively worse', $mild['verdict']->detail);
    }

    public function test_the_verdict_agrees_with_its_own_table(): void
    {
        // At $525/mo the 0% promo clears the balance inside the window, so the
        // transfer's only cost is the fee and it edges ahead of staying put.
        // The reader can see that in the grid, so the paragraph above it must
        // not claim otherwise — a headline disprovable at a glance is worse
        // than a longer one.
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        $this->assertLessThan(
            $analysis['stay_more']['total_cost'],
            $analysis['transfer_more']['total_cost'],
        );
        $this->assertStringContainsString('edge back ahead', $analysis['verdict']->detail);
    }

    public function test_deferred_interest_dominates_the_verdict(): void
    {
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'deferred_interest' => 1,
            'goto_apr_pct' => 26.99,
        ]))->assertOk()->viewData('analysis');

        $this->assertGreaterThan(0, $analysis['transfer_now']['deferred_at_risk']);
        $this->assertSame('danger', $analysis['verdict']->tone);
        $this->assertStringContainsString('defers interest', $analysis['verdict']->headline);
    }

    public function test_the_fee_is_expressed_in_months_of_interest(): void
    {
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        // $300 fee against $52/mo of interest on $6,000 at 10.4%
        $this->assertEqualsWithDelta(5.8, $analysis['fee_in_months'], 0.05);
    }

    public function test_a_fee_floor_and_cap_are_applied(): void
    {
        $capped = $this->post('/debt-advisor/transfer-analyzer', $this->offer(['fee_max' => 100]))
            ->assertOk()->viewData('analysis');
        $this->assertSame(100.0, $capped['fee']);

        $floored = $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'fee_pct' => 0, 'fee_min' => 25,
        ]))->assertOk()->viewData('analysis');
        $this->assertSame(25.0, $floored['fee']);
    }

    public function test_the_go_to_rate_is_required(): void
    {
        $offer = $this->offer();
        unset($offer['goto_apr_pct']);

        $this->post('/debt-advisor/transfer-analyzer', $offer)
            ->assertSessionHasErrors('goto_apr_pct');
    }

    public function test_a_foreign_debt_cannot_be_analyzed(): void
    {
        $foreign = DebtAccount::factory()->create();

        $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'sources' => [['debt_id' => $foreign->id, 'amount' => null]],
        ]))->assertSessionHasErrors('sources.0.debt_id');
    }

    public function test_saving_keeps_the_offer_as_a_one_action_plan(): void
    {
        $this->post('/debt-advisor/transfer-analyzer/save', $this->offer([
            'plan_name' => 'The 0% offer',
        ]))->assertRedirect('/debt-advisor/plans');

        $plan = DebtPlan::firstOrFail();
        $this->assertSame('The 0% offer', $plan->name);

        $action = DebtPlanAction::firstOrFail();
        $this->assertSame('balance_transfer', $action->type);
        // Key order within each row is not asserted: MySQL's native JSON
        // column type does not preserve the original member order the way
        // SQLite's text-backed storage does, so an order-sensitive assertSame
        // here passes on SQLite and fails on MySQL for identical data.
        $sources = $action->params['sources'];
        $this->assertCount(1, $sources);
        $this->assertSame($this->card->id, $sources[0]['debt_id']);
        $this->assertNull($sources[0]['amount']);
        // No minimum_payment is posted at all. MinimumRule already falls back to
        // what the ticked sources cost each month — this card's own $150 — so
        // naming it here would be a second definition of one figure. The saved
        // plan still projects the comparison the analyzer showed; the pin for
        // that is test_the_saved_plan_pays_the_new_card_what_the_sources_cost.
        $this->assertArrayNotHasKey('minimum_payment', $action->params);
    }

    /** A budget that funds $390/mo of debt and $150/mo of unbudgeted income. */
    private function budget(float $debtLine = 7200, float $income = 84000, float $spending = 61200): void
    {
        $cards = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $cards->id, 'year' => now()->year, 'amount' => $debtLine,
        ]);
        $this->card->update(['category_id' => $cards->id]);

        foreach ([['income', $income], ['expense', $spending]] as [$kind, $amount]) {
            $category = Category::factory()->for($this->user)
                ->when($kind === 'income', fn ($f) => $f->income())
                ->create();
            Budget::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => now()->year, 'amount' => $amount,
            ]);
        }
    }

    public function test_the_analysis_carries_the_curve_capacity_and_best_move(): void
    {
        $this->budget();

        $response = $this->post('/debt-advisor/transfer-analyzer', $this->offer())->assertOk();
        $analysis = $response->viewData('analysis');

        $this->assertNotEmpty($analysis['curve']['points']);
        $this->assertNotEmpty($analysis['curve']['zones']);
        $this->assertFalse($analysis['capacity']->blind());
        $this->assertNotNull($analysis['best_move']);
        $this->assertSame([], $analysis['per_debt'], 'the only debt is the one being analyzed');
    }

    /**
     * With the card unlinked, its minimum is counted as paid out of income
     * budgeted to nothing, and a Credit Cards line that already pays it is
     * invisible — so "the most your budget covers" can be well short of what
     * the reader budgets. The arithmetic stays conservative (the unlinked-line
     * rule); the sentence says what it assumed and how to fix it.
     */
    public function test_the_best_move_says_what_an_unlinked_debt_costs_it(): void
    {
        $this->budget();
        $this->card->update(['category_id' => null]);

        $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()
            ->assertSee('That is the most your budget covers.')
            ->assertSee('on debts not linked to a budget category', false)
            ->assertSee(route('debt-advisor.debts'), false);

        $this->card->update(['category_id' => Category::where('name', 'Credit Cards')->value('id')]);

        $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()
            ->assertSee('That is the most your budget covers.')
            ->assertDontSee('on debts not linked to a budget category', false);
    }

    /**
     * The card used to say the transfer saves $7,801.17, which set $1,110/mo
     * against $310/mo. The offer's own saving is at one payment.
     */
    public function test_the_best_move_separates_the_offers_saving_from_paying_more(): void
    {
        $this->card->update(['name' => 'Card A', 'balance' => 8450, 'apr_pct' => 27.49, 'minimum_payment' => 255]);
        $store = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store card', 'balance' => 1380, 'apr_pct' => 29.99, 'minimum_payment' => 55,
        ]);
        // $310/mo budgeted to the cards and $800/mo of income to spare.
        $this->budget(debtLine: 3720, income: 84000, spending: 70680);
        $store->update(['category_id' => $this->card->fresh()->category_id]);

        $offer = $this->offer([
            'sources' => [
                ['debt_id' => $this->card->id, 'amount' => null],
                ['debt_id' => $store->id, 'amount' => null],
            ],
            'fee_pct' => 3, 'promo_months' => 18, 'goto_apr_pct' => 24.99, 'credit_limit' => 10000,
        ]);

        $this->post('/debt-advisor/transfer-analyzer', $offer)
            ->assertOk()
            ->assertSeeTextInOrder([
                'At this payment the offer saves $993.01', 'against staying put.',
                'Against your $310.00/mo today it saves', '$7,801.17,', 'most', 'of it from paying more.',
            ])
            ->assertDontSee('It saves', false);

        // With nothing to spare the payment is today's, so there is one figure.
        Budget::where('amount', 70680)->update(['amount' => 80280]);

        $this->post('/debt-advisor/transfer-analyzer', $offer)
            ->assertOk()
            ->assertSee('At this payment the offer saves')
            ->assertDontSee('of it from paying more.');
    }

    public function test_staying_put_as_the_best_move_keeps_its_sentence_against_today(): void
    {
        $this->budget();

        $this->post('/debt-advisor/transfer-analyzer', $this->offer(['fee_pct' => 30]))
            ->assertOk()
            ->assertSeeTextInOrder(['It saves', 'against staying put at', '$150.00/mo.'])
            ->assertDontSee('the offer saves');
    }

    public function test_the_verdict_says_so_when_the_better_payment_is_unfundable(): void
    {
        // $6,000 at 10.4% wants ~$525/mo to clear a 12-month promo, and this
        // budget reaches $190. The old copy recommended it anyway.
        $this->budget(2400, 30000, 27600);

        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        $this->assertStringContainsString(
            'nothing here would fund that payment',
            $analysis['verdict']->headline,
        );
    }

    public function test_the_same_offer_without_a_budget_keeps_the_original_copy(): void
    {
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        $this->assertTrue($analysis['capacity']->blind());
        $this->assertStringNotContainsString('fund that payment', $analysis['verdict']->headline);
        $this->assertSame([], $analysis['curve']['zones']);
        $this->assertNull($analysis['best_move']);
    }

    public function test_the_page_renders_the_slider_at_the_chosen_payment(): void
    {
        $this->budget();

        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()
            ->assertSee('id="paymentSlider"', false)
            ->assertSee('data-curve-payment', false)
            ->viewData('analysis');

        // Server-rendered, so the handle is in place before the module runs.
        $this->assertGreaterThan(0, $analysis['curve']['floor']);
        $this->assertContains($analysis['selected_payment'], $analysis['curve']['points']);
    }

    public function test_every_other_debt_gets_its_own_isolated_row(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store card', 'balance' => 2000, 'apr_pct' => 24.99, 'minimum_payment' => 60,
        ]);

        $rows = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis')['per_debt'];

        $this->assertCount(1, $rows);
        $this->assertSame('Store card', $rows[0]['name']);
        $this->assertSame(100.0, $rows[0]['fee'], '5% of that debt\'s own balance');
        $this->assertNotNull($rows[0]['saving']);
    }

    public function test_the_sweep_stays_inside_its_budget(): void
    {
        // The pin that fails loudly if BuildsDebtContext ever creeps back into
        // this controller, or the grid stops being bounded.
        $this->budget();
        DebtAccount::factory()->count(3)->for($this->user)->create(['minimum_payment' => 50]);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer())
            ->assertOk()->viewData('analysis');

        $this->assertLessThanOrEqual(64, count($analysis['curve']['points']));
        $this->assertLessThan(40, $queries, 'the sweep itself must issue no queries at all');
    }

    public function test_a_chosen_payment_is_saved_as_the_plans_monthly_pool(): void
    {
        $this->post('/debt-advisor/transfer-analyzer/save', $this->offer([
            'payment' => 340,
        ]))->assertRedirect('/debt-advisor/plans');

        // The pool is how the analysis expressed the payment too, and it is the
        // only expression that survives a partial transfer's two debts.
        $this->assertSame(340.0, (float) DebtPlan::firstOrFail()->monthly_pool);
    }

    public function test_a_payment_below_the_debts_minimum_is_refused(): void
    {
        $this->post('/debt-advisor/transfer-analyzer/save', $this->offer(['payment' => 40]))
            ->assertSessionHasErrors('payment');
    }

    public function test_a_lump_sum_that_clears_the_debt_leaves_nothing_to_compare(): void
    {
        $this->post('/debt-advisor/transfer-analyzer', $this->offer(['lump_sum' => 6000]))
            ->assertSessionHasErrors('lump_sum');
    }

    public function test_a_consolidation_loan_is_saved_as_two_actions(): void
    {
        $this->post('/debt-advisor/transfer-analyzer/save', [
            'sources' => [['debt_id' => $this->card->id, 'amount' => null]],
            'offer_kind' => 'consolidation_loan',
            'name' => 'Refi',
            'fee_pct' => 1,
            'goto_apr_pct' => 11,
            'term_months' => 36,
        ])->assertRedirect('/debt-advisor/plans');

        $actions = DebtPlanAction::orderBy('sort_order')->get();

        // A consolidation loan *is* a new debt plus the lump sum that spends
        // its proceeds — which is what ROADMAP's "one action" would be sugar over.
        $this->assertSame(['new_debt', 'lump_sum'], $actions->pluck('type')->all());
        $this->assertSame(6000.0, (float) $actions[0]->params['balance']);
        $this->assertSame(60.0, (float) $actions[0]->params['fee']);
        $targets = $actions[1]->params['targets'];
        $this->assertCount(1, $targets);
        $this->assertSame($this->card->id, $targets[0]['debt_id']);
        $this->assertSame(6000.0, (float) $targets[0]['amount']);
    }

    public function test_a_multi_debt_transfer_is_saved_as_one_action_with_every_source(): void
    {
        $store = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store', 'balance' => 1200, 'apr_pct' => 26.4, 'minimum_payment' => 40,
        ]);

        $this->post('/debt-advisor/transfer-analyzer/save', $this->offer([
            'sources' => [
                ['debt_id' => $this->card->id, 'amount' => null],
                ['debt_id' => $store->id, 'amount' => null],
            ],
        ]))->assertRedirect('/debt-advisor/plans');

        $actions = DebtPlanAction::get();
        $this->assertCount(1, $actions, 'one offer is one action, whatever it clears');

        $ids = array_column($actions[0]->params['sources'], 'debt_id');
        sort($ids);
        $this->assertSame([$this->card->id, $store->id], $ids);
    }

    public function test_the_saved_plan_pays_the_new_card_what_the_sources_cost(): void
    {
        $store = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store', 'balance' => 1200, 'apr_pct' => 26.4, 'minimum_payment' => 40,
        ]);

        $this->post('/debt-advisor/transfer-analyzer/save', $this->offer([
            'sources' => [
                ['debt_id' => $this->card->id, 'amount' => null],
                ['debt_id' => $store->id, 'amount' => null],
            ],
        ]))->assertRedirect('/debt-advisor/plans');

        // Nothing posted the figure; MinimumRule derived it from the two ticked
        // sources. This is the pin that the derivation actually reaches the
        // stored plan, and so the saved plan agrees with the analysis.
        $derived = app(DebtPlanProjector::class)
            ->derivedDebts(DebtPlan::with('actions')->firstOrFail(), DebtAccount::forUser()->get())
            ->firstWhere(fn ($d) => $d->id <= 0);

        $this->assertSame(190.0, (float) $derived->minimum_payment, '$150 + $40');
    }

    public function test_the_per_debt_table_leaves_out_every_ticked_balance(): void
    {
        $store = DebtAccount::factory()->for($this->user)->create(['name' => 'Store']);
        $car = DebtAccount::factory()->for($this->user)->create(['name' => 'Car']);

        $rows = $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'sources' => [
                ['debt_id' => $this->card->id, 'amount' => null],
                ['debt_id' => $store->id, 'amount' => null],
            ],
        ]))->assertOk()->viewData('analysis')['per_debt'];

        $this->assertSame(['Car'], array_column($rows, 'name'));
    }

    public function test_an_offer_may_not_name_more_balances_than_a_transfer_can_carry(): void
    {
        $debts = DebtAccount::factory()->count(13)->for($this->user)->create();

        $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'sources' => $debts->map(fn ($d) => ['debt_id' => $d->id, 'amount' => null])->all(),
        ]))->assertSessionHasErrors('sources');
    }

    public function test_ticking_nothing_is_refused_in_the_readers_own_words(): void
    {
        // An unticked row submits nothing at all, so "no sources" is what an
        // empty form looks like — and the raw rule would name a field the
        // reader cannot see.
        $offer = $this->offer();
        unset($offer['sources']);

        $this->post('/debt-advisor/transfer-analyzer', $offer)
            ->assertSessionHasErrors(['sources' => 'Tick at least one balance to move.']);
    }

    public function test_a_loan_requires_a_term_and_a_transfer_requires_a_promo(): void
    {
        $this->post('/debt-advisor/transfer-analyzer', [
            'sources' => [['debt_id' => $this->card->id, 'amount' => null]],
            'offer_kind' => 'consolidation_loan', 'fee_pct' => 1, 'goto_apr_pct' => 11,
        ])->assertSessionHasErrors('term_months');

        $this->post('/debt-advisor/transfer-analyzer', [
            'sources' => [['debt_id' => $this->card->id, 'amount' => null]],
            'offer_kind' => 'balance_transfer', 'fee_pct' => 1, 'goto_apr_pct' => 11,
        ])->assertSessionHasErrors('promo_months');
    }

    /**
     * The persona repro: $8,450 at 27.49% and $1,380 at 29.99% onto a 0% card
     * with a 3% fee and a $10,000 limit. Uncapped it moved $9,830 plus a
     * $294.90 fee, $10,124.90, past the limit and with no word said.
     *
     * @return array{0: DebtAccount, 1: DebtAccount}
     */
    private function overLimitDebts(): array
    {
        $this->card->delete();
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Discover', 'balance' => 4120, 'apr_pct' => 22.99, 'minimum_payment' => 90,
        ]);

        return [
            DebtAccount::factory()->for($this->user)->create([
                'name' => 'Chase', 'balance' => 8450, 'apr_pct' => 27.49, 'minimum_payment' => 220,
            ]),
            DebtAccount::factory()->for($this->user)->create([
                'name' => 'Store', 'balance' => 1380, 'apr_pct' => 29.99, 'minimum_payment' => 45,
            ]),
        ];
    }

    private function overLimitOffer(array $overrides = []): array
    {
        [$chase, $store] = $this->overLimitDebts();

        return $overrides + [
            'sources' => [
                ['debt_id' => $chase->id, 'amount' => null],
                ['debt_id' => $store->id, 'amount' => null],
            ],
            'name' => '0% card',
            'fee_pct' => 3,
            'promo_months' => 18,
            'promo_apr_pct' => 0,
            'goto_apr_pct' => 24.99,
        ];
    }

    public function test_a_credit_limit_caps_balance_plus_fee_and_says_what_stays_behind(): void
    {
        $response = $this->post('/debt-advisor/transfer-analyzer', $this->overLimitOffer(['credit_limit' => '10,000']))
            ->assertOk();
        $analysis = $response->viewData('analysis');

        $this->assertSame(9708.74, $analysis['moved']);
        $this->assertSame(291.26, $analysis['fee']);
        $this->assertLessThanOrEqual(10000.0, $analysis['moved'] + $analysis['fee']);
        // The dearest balance moves first, so the cheaper one keeps the rest.
        $this->assertSame(
            [['name' => 'Chase', 'apr_pct' => 27.49, 'amount' => 121.26]],
            $analysis['left_behind'],
        );

        $response->assertSee('Not everything fits under the', false)
            ->assertSee('$121.26 stays on Chase at 27.49%,')
            ->assertSee('which keeps that share of its')
            // The field comes back filled, so a re-run keeps the limit.
            ->assertSee('name="credit_limit" value="10000"', false);
    }

    public function test_without_a_limit_the_whole_selection_moves_as_before(): void
    {
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->overLimitOffer())
            ->assertOk()->viewData('analysis');

        $this->assertSame(9830.0, $analysis['moved']);
        $this->assertSame(294.9, $analysis['fee']);
        $this->assertSame([], $analysis['left_behind']);
    }

    public function test_a_limit_the_selection_fits_under_says_nothing(): void
    {
        $response = $this->post('/debt-advisor/transfer-analyzer', $this->overLimitOffer(['credit_limit' => 15000]))
            ->assertOk();

        $this->assertSame(9830.0, $response->viewData('analysis')['moved']);
        $response->assertDontSee('data-left-behind', false);
    }

    public function test_a_saved_plan_moves_only_what_fits_under_the_limit(): void
    {
        $this->post('/debt-advisor/transfer-analyzer/save', $this->overLimitOffer(['credit_limit' => 10000]))
            ->assertRedirect('/debt-advisor/plans');

        $amounts = collect(DebtPlanAction::firstOrFail()->params['sources'])->pluck('amount', 'debt_id');
        $chase = DebtAccount::where('name', 'Chase')->firstOrFail();
        $store = DebtAccount::where('name', 'Store')->firstOrFail();
        // The capped source names its amount; the one that moves whole still
        // says "all of it".
        $this->assertEquals(8328.74, $amounts[$chase->id]);
        $this->assertNull($amounts[$store->id]);

        $derived = app(DebtPlanProjector::class)
            ->derivedDebts(DebtPlan::with('actions')->firstOrFail(), DebtAccount::forUser()->get());
        $this->assertSame(10000.0, (float) $derived->firstWhere(fn ($d) => $d->id <= 0)->balance);
        $this->assertSame(121.26, (float) $derived->firstWhere('name', 'Chase')->balance);
    }

    public function test_the_per_debt_table_says_how_much_of_a_large_balance_fits(): void
    {
        [$chase] = $this->overLimitDebts();
        $store = DebtAccount::where('name', 'Store')->firstOrFail();

        $rows = $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'sources' => [['debt_id' => $store->id, 'amount' => null]],
            'fee_pct' => 3, 'credit_limit' => 5000,
        ]))->assertOk()->viewData('analysis')['per_debt'];

        $row = collect($rows)->firstWhere('name', 'Chase');
        // $4,854.37 + a $145.63 fee is the $5,000 exactly.
        $this->assertSame(4854.37, $row['moved']);
        $this->assertSame(3595.63, $row['left_behind']);
        $this->assertSame(0.0, collect($rows)->firstWhere('name', 'Discover')['left_behind']);
    }

    public function test_a_limit_the_fee_alone_fills_is_refused(): void
    {
        $this->post('/debt-advisor/transfer-analyzer', $this->offer(['fee_min' => 50, 'credit_limit' => 50]))
            ->assertSessionHasErrors(['credit_limit' => 'That limit would not even cover the fee, so nothing could move.']);
    }

    /**
     * An offer that needs more than today's payment has no figure at today's
     * payment. The engine ran it at its own and the page printed that under
     * "what you pay now".
     */
    public function test_an_offer_needing_more_than_today_says_so_instead_of_a_figure(): void
    {
        $response = $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'offer_kind' => 'consolidation_loan', 'term_months' => 12, 'fee_pct' => 0, 'goto_apr_pct' => 8,
        ]))->assertOk();
        $analysis = $response->viewData('analysis');

        $this->assertTrue($analysis['needs_more']);
        $this->assertNull($analysis['transfer_now']);
        $response->assertSeeInOrder(['Needs at least', '$'.number_format($analysis['least_payment'], 2), '/mo'], false)
            ->assertSee('at $'.number_format($analysis['least_payment'], 2).'/mo', false)
            ->assertSee('so the rows compare', false);
    }

    public function test_applying_a_partial_transfer_lists_and_writes_the_old_cards_smaller_minimum(): void
    {
        $this->post('/debt-advisor/transfer-analyzer/save', $this->offer([
            'sources' => [['debt_id' => $this->card->id, 'amount' => 4000]],
        ]))->assertRedirect('/debt-advisor/plans');
        $plan = DebtPlan::firstOrFail();

        $this->get('/debt-advisor/plans')->assertOk()
            ->assertSee('At least $50.00 a month stays on Visa and $100.00 goes to ');

        $this->post("/debt-plans/{$plan->id}/apply")->assertRedirect();

        $this->assertSame(50.0, (float) $this->card->fresh()->minimum_payment);
        $this->assertSame(150.0, (float) DebtAccount::forUser()->sum('minimum_payment'));
    }

    public function test_a_loan_ignores_a_credit_limit(): void
    {
        $analysis = $this->post('/debt-advisor/transfer-analyzer', $this->offer([
            'offer_kind' => 'consolidation_loan', 'term_months' => 36, 'credit_limit' => 1000,
        ]))->assertOk()->viewData('analysis');

        $this->assertSame(6000.0, $analysis['moved']);
        $this->assertNull($analysis['credit_limit']);
    }
}
