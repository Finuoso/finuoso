<?php

namespace Tests\Feature;

use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ThrottleStrikes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * /api/v1 as the phone sees it: the gate, scopes on every route, tenancy, the
 * accounts-off 404, the per-token limiter, and each endpoint's contract.
 * The way in (OAuth) is ApiAuthTest's. docs/api-rules.md.
 */
class ApiTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->user, $this->token] = $this->apiToken();
    }

    /** A fresh guard per request, as a real one would have — the test client reuses them. */
    private function api(string $method, string $uri, array $data = [], ?string $token = null): TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))
            ->json($method, '/api/v1'.$uri, $data);
    }

    public function test_every_route_but_me_and_disconnect_names_a_scope(): void
    {
        $unscoped = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route) => str_starts_with($route->uri(), 'api/v1/'))
            ->reject(fn (RouteDefinition $route) => in_array($route->getName(), ['api.me', 'api.connection.destroy'], true))
            ->reject(fn (RouteDefinition $route) => collect($route->gatherMiddleware())
                ->contains(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'scope:')))
            ->map(fn (RouteDefinition $route) => $route->uri())
            ->values()
            ->all();

        $this->assertSame([], $unscoped);
    }

    public function test_the_gate_off_answers_404_before_reading_a_token(): void
    {
        config(['finuoso.api.enabled' => false]);

        $this->api('GET', '/me')->assertNotFound();
        $this->getJson('/api/v1/me')->assertNotFound();
    }

    public function test_no_token_is_401_and_a_missing_scope_is_403(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();

        [, $glanceOnly] = $this->apiToken($this->user, ['read:dashboard']);
        $this->api('GET', '/glance', token: $glanceOnly)->assertOk();
        $this->api('GET', '/accounts', token: $glanceOnly)->assertForbidden();
    }

    public function test_me_states_the_user_their_words_and_their_scopes(): void
    {
        $this->api('GET', '/me')
            ->assertOk()
            ->assertJsonPath('data.email', $this->user->email)
            ->assertJsonPath('data.accounts_enabled', true)
            ->assertJsonPath('data.cash_flow.expense.heading', 'Cash Out')
            ->assertJsonPath('data.scopes', array_keys(config('finuoso.api.scopes')));
    }

    public function test_the_ledger_is_the_users_own_and_another_users_is_404(): void
    {
        $mine = Account::factory()->create(['user_id' => $this->user->id, 'starting_balance' => 100]);
        Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $mine->id, 'amount' => -25]);
        $theirs = Account::factory()->create();
        $theirRow = Transaction::factory()->create(['user_id' => $theirs->user_id, 'account_id' => $theirs->id]);

        $this->api('GET', '/accounts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.balance', '75.00')
            ->assertJsonMissingPath('data.0.user_id');

        $this->api('GET', "/accounts/{$mine->id}/transactions")
            ->assertOk()
            ->assertJsonPath('data.0.amount', '-25.00')
            ->assertJsonMissingPath('data.0.fingerprint');

        $this->api('GET', "/accounts/{$theirs->id}/transactions")->assertNotFound();
        $this->api('PUT', "/transactions/{$theirRow->id}/memo", ['memo' => 'mine now'])->assertNotFound();
    }

    public function test_the_ledger_is_404_with_accounts_off(): void
    {
        $this->user->settings->fill(['accounts_enabled' => false])->save();

        $this->api('GET', '/accounts')->assertNotFound();
        $this->api('GET', '/me')->assertOk()->assertJsonPath('data.accounts_enabled', false);
    }

    public function test_quick_capture_signs_the_amount_and_shares_the_web_forms_rules(): void
    {
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $category = Category::factory()->create(['user_id' => $this->user->id]);

        $this->api('POST', "/accounts/{$account->id}/transactions", [
            'date' => '2026-10-26', 'payee' => 'Corner Cafe', 'amount' => '4.50',
            'direction' => 'outflow', 'category_id' => $category->id,
        ])->assertCreated()
            ->assertJsonPath('data.amount', '-4.50')
            ->assertJsonPath('data.category_id', $category->id)
            ->assertJsonPath('data.source', 'manual');

        $this->api('POST', "/accounts/{$account->id}/transactions", [
            'date' => '2026-10-26', 'payee' => 'Nothing', 'amount' => '0', 'direction' => 'outflow',
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        // Another user's category is refused exactly as on the web form.
        $this->api('POST', "/accounts/{$account->id}/transactions", [
            'date' => '2026-10-26', 'payee' => 'X', 'amount' => '1', 'direction' => 'outflow',
            'category_id' => Category::factory()->create()->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    public function test_the_review_queue_is_synced_rows_still_needing_a_category(): void
    {
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $category = Category::factory()->create(['user_id' => $this->user->id]);
        $waiting = Transaction::factory()->create([
            'user_id' => $this->user->id, 'account_id' => $account->id, 'source' => TransactionSource::Sync,
        ]);
        Transaction::factory()->create([
            'user_id' => $this->user->id, 'account_id' => $account->id, 'source' => TransactionSource::Sync,
            'category_id' => $category->id,
        ]);
        Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $account->id]);

        $this->api('GET', "/accounts/{$account->id}/transactions?review=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $waiting->id)
            ->assertJsonPath('data.0.editable_category', true);

        // Categorizing it is the web endpoint, reached with a token.
        $this->api('PUT', "/transactions/{$waiting->id}/category", ['category_id' => $category->id])
            ->assertOk()
            ->assertJsonPath('data.id', $waiting->id)
            ->assertJsonPath('data.category_id', $category->id);

        $this->api('GET', "/accounts/{$account->id}/transactions?review=1")->assertJsonCount(0, 'data');
    }

    public function test_the_glance_restates_its_figures_and_carries_no_model_columns(): void
    {
        SavingsGoal::factory()->create(['user_id' => $this->user->id, 'name' => 'Rainy day']);

        $this->api('GET', '/glance')
            ->assertOk()
            ->assertJsonStructure(['data' => ['net_worth', 'budget', 'savings_goals' => [['id', 'name', 'target', 'saved', 'status']]]])
            ->assertJsonPath('data.savings_goals.0.name', 'Rainy day')
            ->assertJsonMissingPath('data.savings_goals.0.user_id')
            ->assertJsonMissingPath('data.savings_goals.0.current_amount');
    }

    /**
     * The dashboard widget moved to tracked months, but v1's budget fields keep
     * the calendar meaning they shipped with: the compatibility rule forbids a
     * change of meaning under the same name.
     */
    public function test_the_glance_budget_keeps_its_calendar_meaning_and_adds_the_tracked_one(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        $groceries = Category::factory()->create(['user_id' => $this->user->id, 'name' => 'Groceries']);
        Budget::factory()->create(['user_id' => $this->user->id, 'category_id' => $groceries->id, 'year' => 2026, 'amount' => 12000]);
        TrackingEntry::factory()->create([
            'user_id' => $this->user->id, 'category_id' => $groceries->id, 'year' => 2026, 'month' => 6, 'amount' => 2000,
        ]);

        $this->api('GET', '/glance')
            ->assertOk()
            // v1's names keep the calendar reading they shipped with...
            ->assertJsonPath('data.budget.months_elapsed', 12)
            ->assertJsonPath('data.budget.expense_expected', '12000.00')
            ->assertJsonPath('data.budget.expense_actual', '2000.00')
            ->assertJsonPath('data.budget.top_over_budget', [])
            // ...and the widget's tracked reading sits beside them: one month of
            // $1,000 budget against $2,000 spent, with the gap named.
            ->assertJsonPath('data.budget.months_tracked', 1)
            ->assertJsonPath('data.budget.untracked_months', [1, 2, 3, 4, 5, 7, 8, 9, 10, 11])
            ->assertJsonPath('data.budget.expense_expected_tracked', '1000.00')
            ->assertJsonPath('data.budget.income_expected_tracked', '0.00')
            ->assertJsonPath('data.budget.top_over_budget_tracked', [[
                'category_id' => $groceries->id, 'name' => 'Groceries', 'actual' => '2000.00', 'expected' => '1000.00',
            ]]);
    }

    public function test_guidance_lists_nudges_and_takes_an_answer(): void
    {
        $nudges = $this->api('GET', '/guidance')->assertOk()->assertJsonStructure(['data' => ['enabled', 'nudges']])->json('data.nudges');

        if ($nudges !== []) {
            $this->api('PUT', '/guidance/'.$nudges[0]['key'], ['action' => 'snooze'])->assertOk();
        }

        $this->api('PUT', '/guidance/no-such-rule', ['action' => 'snooze'])->assertNotFound();
    }

    public function test_an_idempotency_key_makes_a_retried_capture_one_transaction(): void
    {
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $capture = ['date' => '2026-10-26', 'payee' => 'Corner Cafe', 'amount' => '4.50', 'direction' => 'outflow'];
        // flushHeaders(): the test client otherwise carries the last key into the next call.
        $send = fn (array $body, ?string $key) => $this->flushHeaders()
            ->withHeaders($key === null ? [] : ['Idempotency-Key' => $key])
            ->api('POST', "/accounts/{$account->id}/transactions", $body);

        $first = $send($capture, 'k-1')->assertCreated()->json('data.id');
        $send($capture, 'k-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first);
        $this->assertSame(1, $account->transactions()->count());

        // The same key for a different body is a client bug, not a retry.
        $send(['amount' => '9.00'] + $capture, 'k-1')->assertUnprocessable()->assertJsonPath('code', 'idempotency_mismatch');
        // A new key is a new transaction; no key is the old behaviour.
        $send($capture, 'k-2')->assertCreated();
        $send($capture, null)->assertCreated();
        $this->assertSame(3, $account->transactions()->count());

        // A key from one user means nothing to another.
        [, $other] = $this->apiToken();
        $theirs = Account::factory()->create(['user_id' => User::query()->latest('id')->value('id')]);
        $this->flushHeaders()->withHeader('Idempotency-Key', 'k-1')
            ->api('POST', "/accounts/{$theirs->id}/transactions", $capture, $other)->assertCreated();

        $send($capture, str_repeat('x', 256))->assertUnprocessable()->assertJsonPath('code', 'invalid_idempotency_key');
    }

    public function test_an_app_build_below_the_minimum_is_told_to_upgrade(): void
    {
        $build = fn (?string $version) => $this->flushHeaders()->withHeaders($version === null ? [] : ['X-Finuoso-App-Version' => $version])
            ->api('GET', '/me');

        $build('0.1.0')->assertOk(); // no minimum configured: every build is served

        config(['finuoso.api.min_app_version' => '1.2.0']);
        $build('1.1.9')->assertStatus(426)->assertJsonPath('code', 'upgrade_required');
        $build('1.2.0')->assertOk()->assertJsonPath('data.api.min_app_version', '1.2.0');
        $build(null)->assertOk();          // a client that states no version is not an app build
        $build('nightly')->assertOk();     // nor is one that states something else
    }

    public function test_an_outdated_build_can_still_disconnect(): void
    {
        config(['finuoso.api.min_app_version' => '1.2.0']);

        $this->withHeaders(['X-Finuoso-App-Version' => '1.1.9'])->api('DELETE', '/connection')->assertOk();
        $this->flushHeaders()->api('GET', '/me')->assertUnauthorized();
    }

    public function test_api_errors_carry_a_code_and_the_web_apps_do_not(): void
    {
        $this->api('GET', '/accounts/999999/transactions')
            ->assertNotFound()->assertJsonPath('message', 'Not Found')->assertJsonPath('code', 'not_found');

        // The same controller method reached from the ledger page keeps its old
        // shapes: a fragment on success, no envelope on a refusal.
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $row = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $account->id]);
        $this->signIn($this->user);
        $this->putJson("/transactions/{$row->id}/memo", ['memo' => 'web'])->assertExactJson(['memo' => 'web']);
        $this->putJson('/transactions/999999/memo', ['memo' => 'web'])->assertNotFound()->assertJsonMissingPath('code');
    }

    public function test_the_limiter_is_per_token_and_a_refusal_counts_as_a_strike(): void
    {
        config(['finuoso.api.requests_per_minute' => 2]);
        [, $phone] = $this->apiToken($this->user);
        $strikes = $this->spy(ThrottleStrikes::class);

        $this->api('GET', '/me')->assertOk();
        $this->api('GET', '/me')->assertOk();
        $this->api('GET', '/me')->assertTooManyRequests();

        // The same account's other connection keeps its own allowance.
        $this->api('GET', '/me', token: $phone)->assertOk();

        // Recorded once, for the one 429 — the strike recorder wraps this limiter.
        $strikes->shouldHaveReceived('record')->once();
    }
}
