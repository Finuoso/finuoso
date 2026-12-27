<?php

namespace Tests\Feature;

use App\DebtPlanning\OfferStep;
use App\DebtPlanning\OfferWizard;
use App\Models\DebtAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The offer analyzer's walk-through (App\DebtPlanning\OfferWizard): a fresh
 * visit is asked one question per screen, the last screen posts to the same
 * analysis the single form does, and a refused analysis comes back as the
 * single form holding what was sent. The analysis itself is TransferAnalyzerTest's.
 */
class TransferAnalyzerWizardTest extends TestCase
{
    use RefreshDatabase;

    private DebtAccount $card;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
        $this->card = DebtAccount::factory()->for(auth()->user())->create([
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 10.4, 'minimum_payment' => 150,
        ]);
    }

    private function step(OfferStep|int $step, array $fields = []): TestResponse
    {
        $index = $step instanceof OfferStep ? OfferWizard::index($step) : $step;

        return $this->post('/debt-advisor/transfer-analyzer/step', ['step' => $index] + $fields);
    }

    private function ticked(array $fields = []): array
    {
        return $fields + ['sources' => [['debt_id' => $this->card->id, 'amount' => '']]];
    }

    /**
     * The hidden fields a screen carries, as the nested array they post as.
     *
     * @return array<string, mixed>
     */
    private function carried(TestResponse $response): array
    {
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $response->getContent(), $m, PREG_SET_ORDER);
        parse_str(implode('&', array_map(
            fn ($f) => urlencode(html_entity_decode($f[1])).'='.urlencode(html_entity_decode($f[2])),
            $m,
        )), $fields);

        return $fields;
    }

    public function test_a_fresh_visit_opens_the_walk_through(): void
    {
        $this->get('/debt-advisor/transfer-analyzer')
            ->assertOk()
            ->assertViewIs('debts.analyzer.intro')
            ->assertSee('What kind of offer is it?')
            ->assertSee('Balance transfer')
            ->assertSee('Consolidation loan')
            ->assertSee('Next: the balances')
            ->assertSee('transfer-analyzer?form=1', false);
    }

    public function test_the_single_form_is_one_link_away(): void
    {
        $this->get('/debt-advisor/transfer-analyzer?form=1')
            ->assertOk()
            ->assertViewIs('debts.analyzer')
            ->assertSee('id="anKind"', false)
            ->assertSee('Walk me through it');
    }

    public function test_with_no_debts_the_page_says_to_add_one_first(): void
    {
        $this->card->delete();

        $this->get('/debt-advisor/transfer-analyzer')->assertOk()->assertSee('Add a debt first');
        $this->step(OfferStep::Terms)->assertRedirect('/debt-advisor/transfer-analyzer');
    }

    public function test_each_screen_carries_everything_it_does_not_draw(): void
    {
        $response = $this->step(OfferStep::Balances, ['offer_kind' => 'consolidation_loan'])
            ->assertOk()
            ->assertSee('id="anSrc'.$this->card->id.'"', false);

        $carried = $this->carried($response);
        $this->assertSame('consolidation_loan', $carried['offer_kind']);
        $this->assertSame('36', $carried['term_months']);
        // Drawn on this screen, so carrying it too would post it twice.
        $this->assertArrayNotHasKey('sources', $carried);
    }

    public function test_a_transfer_and_a_loan_ask_for_different_terms(): void
    {
        $this->step(OfferStep::Terms, $this->ticked())
            ->assertOk()
            ->assertSee('id="anPromoMonths"', false)
            ->assertSee('id="anCreditLimit"', false)
            ->assertDontSee('id="anTermMonths"', false)
            ->assertSee('Next: the rate afterwards');

        $this->step(OfferStep::Terms, $this->ticked(['offer_kind' => 'consolidation_loan']))
            ->assertOk()
            ->assertSee('id="anTermMonths"', false)
            ->assertDontSee('id="anPromoMonths"', false)
            ->assertDontSee('id="anCreditLimit"', false)
            ->assertSee('Next: the loan&#039;s rate', false);
    }

    public function test_nothing_past_the_balances_is_drawn_while_none_is_ticked(): void
    {
        $this->step(OfferStep::Rate)
            ->assertOk()
            ->assertViewHas('screen', OfferStep::Balances)
            ->assertSee('Tick at least one balance to move.');
    }

    public function test_the_review_is_the_analysis_so_asking_for_it_lands_on_the_last_screen(): void
    {
        $this->step(99, $this->ticked())->assertOk()->assertViewHas('screen', OfferStep::Cash);
    }

    public function test_a_balance_that_is_not_the_readers_own_is_dropped(): void
    {
        $foreign = DebtAccount::factory()->for(User::factory()->create())->create();

        $carried = $this->carried($this->step(OfferStep::Terms, [
            'sources' => [
                ['debt_id' => $foreign->id, 'amount' => ''],
                ['debt_id' => $this->card->id, 'amount' => '2,500'],
            ],
        ]));

        $this->assertSame([0 => ['debt_id' => (string) $this->card->id, 'amount' => '2,500']], $carried['sources']);
    }

    public function test_a_figure_is_carried_as_typed_and_judged_only_by_the_analysis(): void
    {
        $carried = $this->carried($this->step(OfferStep::Rate, $this->ticked(['fee_pct' => 'lots'])));

        $this->assertSame('lots', $carried['fee_pct']);
    }

    public function test_an_untick_of_deferred_interest_is_carried(): void
    {
        $carried = $this->carried($this->step(OfferStep::Cash, $this->ticked(['deferred_interest' => '1'])));
        $this->assertSame('1', $carried['deferred_interest']);

        $carried = $this->carried($this->step(OfferStep::Cash, $this->ticked(['deferred_interest' => '0'])));
        $this->assertSame('0', $carried['deferred_interest']);
    }

    public function test_the_last_screen_posts_to_the_analysis_and_goes_back_through_the_steps(): void
    {
        $html = $this->step(OfferStep::Cash, $this->ticked())->assertOk()->getContent();

        $this->assertStringContainsString('action="'.route('debt-advisor.analyzer.analyze').'#analysis-results"', $html);
        $this->assertStringContainsString('formaction="'.route('debt-advisor.analyzer.step').'"', $html);
        $this->assertStringContainsString('Analyze this offer', $html);
    }

    public function test_the_last_screen_leaves_out_the_other_kinds_fields(): void
    {
        $loan = $this->carried($this->step(OfferStep::Cash, $this->ticked(['offer_kind' => 'consolidation_loan'])));
        $this->assertArrayHasKey('term_months', $loan);
        $this->assertArrayNotHasKey('promo_months', $loan);
        $this->assertArrayNotHasKey('credit_limit', $loan);
        $this->assertArrayNotHasKey('deferred_interest', $loan);

        $transfer = $this->carried($this->step(OfferStep::Cash, $this->ticked()));
        $this->assertArrayHasKey('promo_months', $transfer);
        $this->assertArrayNotHasKey('term_months', $transfer);
    }

    /** The walk-through's state is the shape the analysis reads, end to end. */
    public function test_what_the_last_screen_carries_is_an_offer_the_analysis_accepts(): void
    {
        $fields = $this->carried($this->step(OfferStep::Cash, $this->ticked([
            'fee_pct' => '5', 'goto_apr_pct' => '24.99',
        ])));

        $analysis = $this->post('/debt-advisor/transfer-analyzer', $fields + ['lump_sum' => ''])
            ->assertOk()
            ->viewData('analysis');

        $this->assertSame(6000.0, $analysis['moved']);
    }

    public function test_a_refused_analysis_comes_back_as_the_single_form_holding_what_was_sent(): void
    {
        $this->from('/debt-advisor/transfer-analyzer')
            ->post('/debt-advisor/transfer-analyzer', $this->ticked([
                'fee_pct' => '4', 'promo_months' => '18', 'promo_apr_pct' => '0',
                'goto_apr_pct' => '21', 'lump_sum' => '9000',
            ]))
            ->assertRedirect('/debt-advisor/transfer-analyzer');

        $html = $this->get('/debt-advisor/transfer-analyzer')
            ->assertOk()
            ->assertViewIs('debts.analyzer')
            ->getContent();

        $this->assertMatchesRegularExpression('/id="anFeePct" name="fee_pct" value="4"/', $html);
        $this->assertMatchesRegularExpression('/id="anPromoMonths" name="promo_months" value="18"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="anSrc'.$this->card->id.'"[^>]*checked/', $html);
        // The message sits under the field it is about, which is marked.
        $this->assertMatchesRegularExpression('/class="form-control money-input is-invalid"\s+id="anLumpSum"/', $html);
        $this->assertStringContainsString('<div class="invalid-feedback d-block">That would clear this debt outright', $html);
    }

    /**
     * The last screen's address is the step action, which answers only a post,
     * so going back by the Referer would be a 405.
     */
    public function test_a_refusal_from_the_last_screen_lands_on_the_analyzer(): void
    {
        $this->withHeader('referer', route('debt-advisor.analyzer.step'))
            ->post('/debt-advisor/transfer-analyzer', $this->ticked(['fee_pct' => '3']))
            ->assertRedirect('/debt-advisor/transfer-analyzer')
            ->assertSessionHasErrors('goto_apr_pct');
    }

    public function test_the_answer_folds_the_form_above_it(): void
    {
        $this->post('/debt-advisor/transfer-analyzer', $this->ticked([
            'fee_pct' => 5, 'promo_months' => 12, 'promo_apr_pct' => 0, 'goto_apr_pct' => 10.4,
        ]))
            ->assertOk()
            ->assertSee('class="collapse" id="offerEditor"', false)
            ->assertSee('Change the offer')
            ->assertSee('Balance transfer at 5% fee', false);
    }

    /** A screen reads the debts and nothing more: the projection is the analysis's alone. */
    public function test_a_screen_runs_no_analysis(): void
    {
        DebtAccount::factory()->for(auth()->user())->count(4)->create();
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->step(OfferStep::Rate, $this->ticked())->assertOk()->assertViewMissing('analysis');

        $this->assertLessThan(15, $queries);
    }

    /** The button Enter presses says what the visible one says; the intro has only the visible one. */
    public function test_the_default_button_matches_the_visible_one_and_the_intro_has_none(): void
    {
        $html = $this->step(OfferStep::Cash, $this->ticked())->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, '>Analyze this offer</button>'));
        $this->assertStringNotContainsString('>Review</button>', $html);

        foreach ([route('debt-advisor.analyzer'), route('budget.setup.start')] as $intro) {
            $this->get($intro)->assertOk()->assertDontSee('class="visually-hidden" tabindex="-1"', false);
        }
    }
}
