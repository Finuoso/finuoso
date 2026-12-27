<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\RetirementAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The guided needs-analysis setup.
 *
 * The two things worth pinning hardest are the ones a reader could not detect:
 * that going back does not discard what was typed, and that a row the app had no
 * figure for is skipped rather than written at zero. A needs analysis quietly
 * carrying a $0 "Final expenses" row looks complete and is not.
 */
class InsuranceNeedsWizardTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(User $user): InsuranceScenario
    {
        return InsuranceScenario::factory()->create([
            'user_id' => $user->id,
            'start_year' => 2026,
            'end_year' => 2046,
        ]);
    }

    public function test_the_intro_renders_and_teaches_every_kind(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $response = $this->get(route('insurance.wizard.start', $scenario->id))->assertOk();

        foreach (InsuranceLineItemKind::cases() as $kind) {
            $response->assertSee($kind->sectionHeading());
            $response->assertSee($kind->description());
        }
    }

    public function test_a_foreign_scenario_is_not_reachable(): void
    {
        $other = User::factory()->create();
        $scenario = $this->scenario($other);

        $this->signIn();

        $this->get(route('insurance.wizard.start', $scenario->id))->assertNotFound();
    }

    public function test_a_kind_step_seeds_liabilities_from_the_debt_advisor(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);
        DebtAccount::factory()->create(['user_id' => $user->id, 'name' => 'Home Mortgage', 'balance' => 285000]);

        // Step 2 is the first kind step; the kinds run in enum order, and
        // Liability is the second of them.
        $liabilityStep = array_search(InsuranceLineItemKind::Liability, InsuranceLineItemKind::cases(), true) + 1;

        $this->post(route('insurance.wizard.step', $scenario->id), ['step' => $liabilityStep])
            ->assertOk()
            ->assertSee('Home Mortgage')
            ->assertSee('285000');
    }

    public function test_enter_goes_forward_because_a_nameless_submit_precedes_back(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $action = route('insurance.wizard.step', $scenario->id);
        $html = $this->post($action, ['step' => 1])->assertOk()->getContent();
        $form = substr($html, strpos($html, 'action="'.$action.'"'));

        // Enter clicks the form's first submit button. It must be the nameless
        // one, which posts only the hidden "next" step, and never Back.
        preg_match_all('/<button type="submit"[^>]*>/', $form, $buttons);
        $this->assertNotEmpty($buttons[0]);
        $this->assertStringContainsString('visually-hidden', $buttons[0][0]);
        $this->assertStringNotContainsString('name=', $buttons[0][0]);
    }

    public function test_going_back_keeps_what_was_typed(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $costStep = array_search(InsuranceLineItemKind::CostAtDeath, InsuranceLineItemKind::cases(), true) + 1;

        // Type a figure on the costs step, move forward, then come back to it.
        $rows = [[
            'name' => 'Final expenses',
            'kind' => InsuranceLineItemKind::CostAtDeath->value,
            'amount' => '12500',
            'growth_pct' => '3',
            'checked' => '1',
        ]];

        $this->post(route('insurance.wizard.step', $scenario->id), [
            'step' => $costStep + 1,
            'rows' => $rows,
        ])->assertOk();

        $this->post(route('insurance.wizard.step', $scenario->id), [
            'step' => $costStep,
            'rows' => $rows,
        ])->assertOk()->assertSee('12500');
    }

    public function test_it_writes_only_ticked_rows_that_carry_a_figure(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $this->post(route('insurance.wizard.save', $scenario->id), [
            'rows' => [
                ['name' => 'Final expenses', 'kind' => 'cost_at_death', 'amount' => '12500', 'growth_pct' => '3', 'checked' => '1'],
                // Ticked, but the reader never filled it in — the ordinary state
                // of a prompt the app had no figure for.
                ['name' => 'Estate settlement', 'kind' => 'cost_at_death', 'amount' => '', 'checked' => '1'],
                // Has a figure, but unticked.
                ['name' => 'Childcare', 'kind' => 'ongoing_cost', 'amount' => '24000', 'checked' => '0'],
            ],
        ])->assertRedirect(route('life-insurance.needs', $scenario->id));

        $items = $scenario->lineItems()->get();

        $this->assertCount(1, $items);
        $this->assertSame('Final expenses', $items->first()->name);
        $this->assertSame('12500.00', $items->first()->base_amount);
        $this->assertSame('3.0000', $items->first()->growth_pct);
    }

    public function test_saving_nothing_says_so_rather_than_claiming_success(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $this->post(route('insurance.wizard.save', $scenario->id), ['rows' => []])
            ->assertRedirect(route('life-insurance.needs', $scenario->id))
            ->assertSessionHas('status', 'Nothing was added — no rows were filled in.');

        $this->assertSame(0, $scenario->lineItems()->count());
    }

    public function test_a_linked_row_is_stored_with_its_link(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);
        $debt = DebtAccount::factory()->create(['user_id' => $user->id, 'balance' => 285000]);

        $this->post(route('insurance.wizard.save', $scenario->id), [
            'rows' => [[
                'name' => 'Home Mortgage',
                'kind' => 'liability',
                'amount' => '285000',
                'link' => 'debt_account',
                'link_id' => (string) $debt->id,
                'checked' => '1',
            ]],
        ])->assertRedirect();

        $item = $scenario->lineItems()->sole();

        $this->assertSame(InsuranceLineItemLink::DebtAccount, $item->linked_type);
        $this->assertSame($debt->id, $item->linked_id);
    }

    public function test_a_link_to_another_users_debt_is_dropped_and_the_row_kept(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);
        $theirs = DebtAccount::factory()->create(['user_id' => User::factory()->create()->id]);

        $this->post(route('insurance.wizard.save', $scenario->id), [
            'rows' => [[
                'name' => 'Not my mortgage',
                'kind' => 'liability',
                'amount' => '1000',
                'link' => 'debt_account',
                'link_id' => (string) $theirs->id,
                'checked' => '1',
            ]],
        ])->assertRedirect();

        $item = $scenario->lineItems()->sole();

        $this->assertNull($item->linked_type);
        $this->assertNull($item->linked_id);
        $this->assertSame('Not my mortgage', $item->name);
    }

    public function test_a_link_the_kind_cannot_serve_is_dropped_rather_than_stored_broken(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);
        $debt = DebtAccount::factory()->create(['user_id' => $user->id]);

        // A cost at death may link to nothing at all — the matrix says so, and a
        // stored pairing outside it reads as a broken link in the grid forever.
        $this->post(route('insurance.wizard.save', $scenario->id), [
            'rows' => [[
                'name' => 'Final expenses',
                'kind' => 'cost_at_death',
                'amount' => '12500',
                'link' => 'debt_account',
                'link_id' => (string) $debt->id,
                'checked' => '1',
            ]],
        ])->assertRedirect();

        $item = $scenario->lineItems()->sole();

        $this->assertNull($item->linked_type);
        $this->assertNull($item->linked_id);
    }

    public function test_saved_rows_follow_the_ones_already_in_their_section(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);
        InsuranceLineItem::factory()->for($user)->for($scenario, 'scenario')->liability()
            ->create(['name' => 'Mortgage', 'sort_order' => 4]);

        $this->post(route('insurance.wizard.save', $scenario->id), [
            'rows' => [
                ['name' => 'Car loan', 'kind' => 'liability', 'amount' => '18000', 'checked' => '1'],
                ['name' => 'Funeral', 'kind' => 'cost_at_death', 'amount' => '14000', 'checked' => '1'],
                ['name' => 'Card', 'kind' => 'liability', 'amount' => '2000', 'checked' => '1'],
            ],
        ])->assertRedirect();

        $positions = $scenario->lineItems()->pluck('sort_order', 'name')->all();
        $this->assertSame(['Funeral' => 0, 'Mortgage' => 4, 'Car loan' => 5, 'Card' => 6], $positions);
    }

    public function test_growth_is_discarded_for_a_liability(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $this->post(route('insurance.wizard.save', $scenario->id), [
            'rows' => [[
                'name' => 'Car loan', 'kind' => 'liability', 'amount' => '18000',
                'growth_pct' => '5', 'checked' => '1',
            ]],
        ])->assertRedirect();

        $this->assertSame('0.0000', $scenario->lineItems()->sole()->growth_pct);
    }

    public function test_account_seeds_are_absent_when_accounts_are_off(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);
        Account::factory()->create([
            'user_id' => $user->id, 'name' => 'Everyday Checking',
            'type' => AccountType::Checking, 'starting_balance' => 4200,
        ]);
        RetirementAccount::factory()->create(['user_id' => $user->id, 'balance' => 90000]);

        $user->settings()->create(['accounts_enabled' => false]);
        $user->refresh()->setRelation('settings', $user->settings()->first());

        $assetStep = array_search(InsuranceLineItemKind::Asset, InsuranceLineItemKind::cases(), true) + 1;

        $this->post(route('insurance.wizard.step', $scenario->id), ['step' => $assetStep])
            ->assertOk()
            ->assertDontSee('Everyday Checking')
            // The retirement row is not an account link and so survives.
            ->assertSee('Retirement savings');
    }

    public function test_an_out_of_range_step_clamps_rather_than_erroring(): void
    {
        $user = $this->signIn();
        $scenario = $this->scenario($user);

        $this->post(route('insurance.wizard.step', $scenario->id), ['step' => 99])->assertOk();
        $this->post(route('insurance.wizard.step', $scenario->id), ['step' => -5])->assertOk();
    }

    private function stepFor(InsuranceLineItemKind $kind): int
    {
        return array_search($kind, InsuranceLineItemKind::cases(), true) + 1;
    }

    public function test_the_liabilities_step_names_what_to_add_when_there_are_no_debts(): void
    {
        $scenario = $this->scenario($this->signIn());

        $this->post(route('insurance.wizard.step', $scenario->id), ['step' => $this->stepFor(InsuranceLineItemKind::Liability)])
            ->assertOk()
            ->assertDontSee('Nothing to suggest here')
            ->assertSee('value="Mortgage"', false)
            ->assertSee('value="Other loan"', false)
            ->assertSee('Interest rate')
            ->assertSee('Monthly payment');
    }

    public function test_every_kind_step_can_add_a_row(): void
    {
        $scenario = $this->scenario($this->signIn());

        foreach (InsuranceLineItemKind::cases() as $kind) {
            $this->post(route('insurance.wizard.step', $scenario->id), ['step' => $this->stepFor($kind)])
                ->assertOk()
                ->assertSee('data-wizard-add-row', false)
                ->assertSee('name="rows[__i__][kind]" value="'.$kind->value.'"', false);
        }
    }

    public function test_a_liabilitys_terms_are_carried_and_stored(): void
    {
        $scenario = $this->scenario($this->signIn());
        $rows = [[
            'name' => 'Mortgage', 'kind' => 'liability', 'amount' => '210,000',
            'apr_pct' => '6.25', 'monthly_payment' => '1,100', 'checked' => '1',
        ]];

        // Carried as hidden fields on a later step.
        $this->post(route('insurance.wizard.step', $scenario->id), ['step' => $this->stepFor(InsuranceLineItemKind::Asset), 'rows' => $rows])
            ->assertOk()
            ->assertSee('name="rows[0][apr_pct]" value="6.25"', false)
            ->assertSee('name="rows[0][monthly_payment]" value="1100"', false);

        $this->post(route('insurance.wizard.save', $scenario->id), ['rows' => $rows])->assertRedirect();

        $item = $scenario->lineItems()->sole();
        $this->assertSame('6.2500', $item->apr_pct);
        $this->assertSame('1100.00', $item->monthly_payment);
    }

    public function test_terms_outside_the_modals_bounds_are_dropped_and_the_row_kept(): void
    {
        $scenario = $this->scenario($this->signIn());

        $this->post(route('insurance.wizard.save', $scenario->id), ['rows' => [[
            'name' => 'Mortgage', 'kind' => 'liability', 'amount' => '210000',
            'apr_pct' => '625', 'monthly_payment' => '-5', 'checked' => '1',
        ]]])->assertRedirect();

        $item = $scenario->lineItems()->sole();
        $this->assertNull($item->apr_pct);
        $this->assertNull($item->monthly_payment);
    }

    public function test_an_added_row_left_blank_is_not_listed_on_the_review(): void
    {
        $scenario = $this->scenario($this->signIn());

        $this->post(route('insurance.wizard.step', $scenario->id), [
            'step' => count(InsuranceLineItemKind::cases()) + 1,
            'rows' => [
                ['name' => '', 'kind' => 'liability', 'amount' => '', 'checked' => '1'],
                ['name' => 'Car loan', 'kind' => 'liability', 'amount' => '9000', 'checked' => '1'],
            ],
        ])->assertOk()->assertSee('Car loan')->assertDontSee('Unnamed row');
    }
}
