<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\DebtAccount;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\InsuranceScenario;
use App\Models\RetirementPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The server half of the modal form rule: a request carrying X-Modal-Form gets
 * its redirect handed back as {redirect: url} (App\Http\Middleware\RedirectAsJson)
 * so resources/js/modal-form.js can navigate itself, and a rejection comes back
 * as a 422 instead of bouncing the user off the page with their typing gone.
 *
 * The JS half needs a browser; what is pinned here is the contract it reads.
 */
class ModalFormTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    /** @param array<string, mixed> $data */
    private function modalPost(string $uri, array $data)
    {
        return $this->withHeaders(['X-Modal-Form' => '1'])->postJson($uri, $data);
    }

    /** @return array<string, mixed> */
    private function accountPayload(): array
    {
        return [
            'name' => 'Everyday Checking',
            'type' => AccountType::Checking->value,
            'starting_balance' => '1200.00',
            'started_on' => '2026-01-01',
        ];
    }

    public function test_a_redirect_to_a_named_route_comes_back_as_json_with_the_flash_intact(): void
    {
        $response = $this->from('/accounts')->modalPost('/accounts', $this->accountPayload());

        $response->assertOk()->assertExactJson(['redirect' => url('/accounts')]);
        // The point of handing the redirect over rather than following it: the
        // status message is still waiting for the navigation the client makes.
        $response->assertSessionHas('status', 'Account created.');
        $this->assertDatabaseHas('accounts', ['user_id' => $this->user->id, 'name' => 'Everyday Checking']);
    }

    public function test_a_back_redirect_resolves_off_the_referer_under_fetch(): void
    {
        $this->from('/insurance-policy-plans')
            ->modalPost('/insurance-policy-plans', ['name' => 'Proposed 20-yr ladder'])
            ->assertOk()
            ->assertExactJson(['redirect' => url('/insurance-policy-plans')]);
    }

    /**
     * A redirect to a named route rather than back() still comes through as a
     * target the client can navigate to. This used to carry a #needs fragment,
     * which is the branch of navigate() that replaces then reloads; the grid is
     * the top of its own tab now, so there is nothing to scroll past and the
     * bare reload restores the scroll position instead.
     */
    public function test_a_route_target_comes_back_as_a_redirect(): void
    {
        $scenario = InsuranceScenario::factory()->for($this->user)->create();

        $response = $this->modalPost("/insurance-scenarios/{$scenario->id}/line-items", [
            'name' => 'Mortgage', 'kind' => 'liability', 'base_amount' => '250000', 'growth_pct' => '0',
        ])->assertOk();

        $this->assertSame(
            route('life-insurance.needs', $scenario->id),
            $response->json('redirect'),
        );
    }

    public function test_an_ordinary_post_without_the_header_still_redirects(): void
    {
        $this->from('/accounts')->post('/accounts', $this->accountPayload())
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', 'Account created.');
    }

    public function test_a_json_request_without_the_header_still_redirects(): void
    {
        // Guards the gate: every apiFetch caller sends Accept: application/json
        // too, and none of them expects a redirect to arrive as a payload.
        $this->from('/accounts')->postJson('/accounts', $this->accountPayload())
            ->assertRedirect('/accounts');
    }

    /**
     * The roster of pages whose modals must keep the opt-in. Nothing else catches
     * a view refactor quietly restoring the old lose-your-typing behavior, and
     * one list is easier to keep honest than a line buried in each page's tests.
     */
    public function test_every_page_with_a_posting_modal_opts_into_the_shared_handler(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)->create();
        RetirementPlan::factory()->for($this->user)->create();
        $category = Category::factory()->for($this->user)->create();
        CategoryAlias::remember('Some Grocery Store', $category->id, $this->user->id);
        $health = HealthComparison::factory()->for($this->user)->create();
        HealthMember::factory()->create(['comparison_id' => $health->id]);

        // Bank sync is off by default; its Connect form is on the Accounts page
        // only while it is on (SimpleFIN, the default, needs no credentials).
        config()->set('finuoso.bank_sync.enabled', true);

        $pages = [
            '/accounts' => ['accountForm', 'bankConnectForm'],
            '/settings/import-mappings' => ['aliasEditForm', 'ruleForm'],
            "/accounts/{$account->id}/ledger" => ['transactionForm', 'bankBalanceForm'],
            // The debt advisor's modals left the Overview when it became three
            // tabs: debts are edited on their own tab, plans and their actions
            // on theirs, and the Overview is read-only.
            '/debt-advisor/debts' => ['debtForm'],
            '/assets' => ['assetForm'],
            '/bills' => ['billForm', 'billDateForm'],
            '/debt-advisor/plans' => ['debtPlanForm', 'actionForm'],
            '/savings-goals' => ['goalForm'],
            // The retirement modals split the same way when that planner became
            // three tabs: accounts are edited on their own tab, strategies on
            // theirs. #spendForm is deliberately absent: the spend worksheet
            // posts nothing at all now — it stages its rows onto the model form
            // and rides that one commit — so it is not a candidate for this
            // contract rather than a form that forgot to opt in.
            '/retirement' => ['milestoneForm', 'retirementSituationModalForm'],
            '/retirement/accounts' => ['accountForm'],
            '/retirement/strategies' => ['strategyForm', 'milestoneForm'],
            // The scenario modal left the three planner tabs for the manage
            // screen; the Overview now hosts no posting modal at all.
            '/life-insurance/scenarios' => ['scenarioForm'],
            "/life-insurance/{$scenario->id}/needs" => ['itemForm'],
            '/insurance-policy-plans' => ['planForm', 'policyForm'],
            // Health insurance: Settings is the one modal on its Overview, the
            // tab's inputs kept out of its results.
            '/health-insurance/comparisons' => ['healthComparisonForm'],
            "/health-insurance/{$health->id}" => ['healthSettingsForm'],
            "/health-insurance/{$health->id}/plans" => ['healthPlanForm', 'healthOptionForm'],
            "/health-insurance/{$health->id}/care" => ['healthMemberForm', 'healthNeedForm', 'healthScenarioForm'],
            '/giving/'.now()->year.'/causes' => ['givingCauseForm'],
        ];

        foreach ($pages as $uri => $formIds) {
            $html = $this->get($uri)->assertOk()->getContent();

            foreach ($formIds as $formId) {
                $this->assertMatchesRegularExpression(
                    '/<form[^>]*\bdata-modal-form\b[^>]*id="'.preg_quote($formId, '/').'"/',
                    $html,
                    "{$uri}: #{$formId} must carry data-modal-form",
                );
            }
        }
    }

    /**
     * The debt Plans tab and the insurance Coverage Plans tab both hold a
     * "plan" modal, and debt-advisor.js is wired from app.js on every page. An
     * unprefixed #planModal on both meant the debt module found the insurance
     * one, threw, and — a throw at module evaluation abandoning the rest of the
     * module — left the whole app without its window.* helpers. See the
     * page-module rule in docs/frontend-rules.md.
     */
    public function test_the_two_plan_modals_do_not_share_ids(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 4000, 'apr_pct' => 20, 'minimum_payment' => 100,
        ]);
        $scenario = InsuranceScenario::factory()->for($this->user)->create();

        $debt = $this->get('/debt-advisor/plans')->assertOk()->getContent();
        $insurance = $this->get("/insurance-policy-plans/{$scenario->id}")->assertOk()->getContent();

        foreach (['planModal', 'planForm', 'planMethod', 'planName'] as $id) {
            $this->assertStringNotContainsString(
                'id="'.$id.'"',
                $debt,
                "The debt Plans tab must not use #{$id} — the insurance plans page owns it.",
            );
        }

        $this->assertStringContainsString('id="debtPlanModal"', $debt);
        $this->assertStringContainsString('id="planModal"', $insurance);
    }

    public function test_a_rejection_is_a_422_that_leaves_no_errors_in_the_session(): void
    {
        $response = $this->from('/accounts')->modalPost('/accounts', [
            'name' => '', 'type' => AccountType::Checking->value,
            'starting_balance' => '0', 'started_on' => '2026-01-01',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['name']);
        // Nothing is flashed for a later real page load to pick up and show in
        // the page's top-of-page alert — the modal itself is showing it.
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseCount('accounts', 0);
    }
}
