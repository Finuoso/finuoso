<?php

namespace Tests\Feature;

use App\Contracts\AccountAccess;
use App\Enums\BankConnectionStatus;
use App\Enums\CashFlow;
use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\RemoteAccount;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use App\Services\ThrottleStrikes;
use App\Services\TransferService;
use App\Support\AccessLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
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

    public function test_every_route_but_me_server_and_disconnect_names_a_scope(): void
    {
        $unscoped = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route) => str_starts_with($route->uri(), 'api/v1/'))
            ->reject(fn (RouteDefinition $route) => in_array($route->getName(), ['api.me', 'api.server', 'api.connection.destroy'], true))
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

    public function test_me_says_what_a_write_needs_to_know_first(): void
    {
        config(['finuoso.api.idempotency_minutes' => 90]);
        $this->api('GET', '/me')->assertOk()
            ->assertJsonPath('data.access', ['read_only' => false, 'message' => null])
            ->assertJsonPath('data.timezone', null)
            ->assertJsonPath('data.api.idempotency_minutes', 90);

        $this->user->settings->fill(['timezone' => 'America/New_York'])->save();
        $this->app->instance(AccountAccess::class, new class implements AccountAccess
        {
            public function levelFor(User $user): AccessLevel
            {
                return AccessLevel::readOnly('Paused.');
            }
        });
        $this->api('GET', '/me')->assertOk()
            ->assertJsonPath('data.access', ['read_only' => true, 'message' => 'Paused.'])
            ->assertJsonPath('data.timezone', 'America/New_York');
    }

    public function test_the_accounts_come_in_the_order_the_reader_put_them_in(): void
    {
        $a = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Alpha']);
        $b = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Bravo']);
        $names = fn () => $this->api('GET', '/accounts')->assertOk()->json('data.*.name');

        $this->assertSame(['Alpha', 'Bravo'], $names());

        $b->forceFill(['sort_order' => 0])->save();
        $a->forceFill(['sort_order' => 1])->save();
        $this->assertSame(['Bravo', 'Alpha'], $names());
        $this->assertSame([$b->id, $a->id], $this->api('GET', '/counts')->assertOk()->json('data.accounts.*.id'));
    }

    public function test_an_account_says_how_fresh_its_bank_feed_is(): void
    {
        $this->travelTo('2026-03-20 12:00:00');
        config(['finuoso.bank_sync.enabled' => true]);
        $owner = ['user_id' => $this->user->id];
        $fed = Account::factory()->create($owner + ['name' => 'A fed']);
        Account::factory()->create($owner + ['name' => 'B by hand']);
        $connection = new BankConnection(['provider' => 'simplefin', 'status' => BankConnectionStatus::Active]);
        $connection->credentials = ['token' => 't'];
        $connection->forceFill($owner)->save();
        $remote = RemoteAccount::query()->forceCreate($owner + ['bank_connection_id' => $connection->id,
            'external_id' => 'ACT-1', 'name' => 'Fed', 'account_id' => $fed->id]);
        $bank = fn () => $this->api('GET', '/accounts')->assertOk()->assertJsonPath('data.1.bank', null)->json('data.0.bank');
        $active = ['status' => 'active', 'status_label' => 'Active'];

        $this->assertSame($active + ['as_of' => null, 'stale' => false], $bank());

        $remote->forceFill(['balance_as_of' => '2026-03-19 08:00:00'])->save();
        $this->assertSame($active + ['as_of' => '2026-03-19', 'stale' => false], $bank());

        $remote->forceFill(['balance_as_of' => '2026-03-10 08:00:00'])->save();
        $this->assertSame($active + ['as_of' => '2026-03-10', 'stale' => true], $bank());

        $connection->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();
        $this->assertSame(['status' => 'paused', 'status_label' => 'Paused', 'as_of' => '2026-03-10', 'stale' => false], $bank());

        config(['finuoso.bank_sync.enabled' => false]);
        $this->assertNull($bank());
    }

    public function test_the_feeds_are_read_in_one_query_however_many_accounts(): void
    {
        config(['finuoso.bank_sync.enabled' => true]);
        Account::factory()->count(3)->create(['user_id' => $this->user->id]);
        DB::enableQueryLog();

        $this->api('GET', '/accounts')->assertOk()->assertJsonCount(3, 'data');

        $this->assertCount(1, array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'remote_accounts')));
    }

    public function test_a_split_lists_its_lines_signed_and_what_is_left_over(): void
    {
        $owner = ['user_id' => $this->user->id];
        $food = Category::factory()->create($owner);
        $account = Account::factory()->create($owner);
        $row = fn (string $date, float $amount) => Transaction::factory()->create($owner + ['account_id' => $account->id, 'date' => $date, 'amount' => $amount]);
        $lines = [['category_id' => $food->id, 'amount' => 30, 'sort_order' => 1], ['category_id' => null, 'amount' => 12.5, 'sort_order' => 0]];
        $row('2026-03-03', -50)->splits()->createMany($lines);
        $row('2026-03-02', 42.5)->splits()->createMany($lines);
        $row('2026-03-01', -9);

        $this->api('GET', "/accounts/{$account->id}/transactions")->assertOk()
            ->assertJsonPath('data.0.splits', [['category_id' => null, 'amount' => '-12.50'], ['category_id' => $food->id, 'amount' => '-30.00']])
            ->assertJsonPath('data.0.split_unallocated', '-7.50')
            ->assertJsonPath('data.1.splits.1.amount', '30.00')
            ->assertJsonPath('data.1.split_unallocated', '0.00')
            ->assertJsonPath('data.2.splits', [])
            ->assertJsonPath('data.2.split_unallocated', null);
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

    /** Its own value, not `behind` under a new label: a client switches on `status`. */
    public function test_the_glance_calls_an_ongoing_goal_not_fully_funded(): void
    {
        SavingsGoal::factory()->ongoing()->create(['user_id' => $this->user->id, 'target_amount' => 1000, 'current_amount' => 650]);

        $this->api('GET', '/glance')
            ->assertOk()
            ->assertJsonPath('data.savings_goals.0.target_date', null)
            ->assertJsonPath('data.savings_goals.0.status', 'not_fully_funded')
            ->assertJsonPath('data.savings_goals.0.status_label', 'Not fully funded')
            ->assertJsonPath('data.savings_goals.0.remaining', '350.00')
            ->assertJsonPath('data.savings_goals.0.percent', 65);
    }

    public function test_the_glance_says_how_far_past_its_target_a_goal_is(): void
    {
        SavingsGoal::factory()->create(['user_id' => $this->user->id, 'target_amount' => 1000, 'current_amount' => 1270]);

        $this->api('GET', '/glance')
            ->assertOk()
            ->assertJsonPath('data.savings_goals.0.status', 'fully_funded')
            ->assertJsonPath('data.savings_goals.0.remaining', '0.00')
            ->assertJsonPath('data.savings_goals.0.percent', 127);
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
            ]])
            ->assertJsonPath('data.budget.expense_percent_tracked', 200)
            ->assertJsonPath('data.budget.expense_tone_tracked', 'danger');
    }

    public function test_guidance_lists_nudges_and_takes_an_answer(): void
    {
        $nudges = $this->api('GET', '/guidance')->assertOk()->assertJsonStructure(['data' => ['enabled', 'nudges']])->json('data.nudges');

        if ($nudges !== []) {
            $this->api('PUT', '/guidance/'.$nudges[0]['key'], ['action' => 'snooze'])->assertOk();
        }

        // Setup cannot be dismissed, so the web draws no Dismiss and there is nothing to offer.
        $setup = collect($nudges)->firstWhere('key', 'set-up-categories');
        $this->assertNotNull($setup);
        $this->assertFalse($setup['dismissible']);
        $this->assertNull($setup['choices']);

        $this->api('PUT', '/guidance/no-such-rule', ['action' => 'snooze'])->assertNotFound();
    }

    public function test_a_dismissible_suggestion_carries_the_web_choosers_words(): void
    {
        $category = Category::factory()->create(['user_id' => $this->user->id]);
        Budget::factory()->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'year' => now()->year, 'amount' => 1200]);

        $nudge = collect($this->api('GET', '/guidance')->assertOk()->json('data.nudges'))->firstWhere('dismissible', true);
        $this->assertNotNull($nudge);

        $this->actingAs($this->user);
        $web = app(GuidanceEvaluator::class)->suppressionChoices($nudge['key']);
        $this->assertSame(['snooze' => $web['later'], 'dismiss' => $web['dismiss']], $nudge['choices']);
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

    public function test_the_counts_are_what_the_review_queues_hold(): void
    {
        $owner = ['user_id' => $this->user->id];
        $busy = Account::factory()->create($owner + ['name' => 'Checking']);
        $clear = Account::factory()->create($owner + ['name' => 'Savings']);
        $closed = Account::factory()->create($owner + ['name' => 'Old card', 'active' => false]);
        $waiting = ['source' => TransactionSource::Sync, 'category_id' => null] + $owner;
        Transaction::factory()->count(2)->create($waiting + ['account_id' => $busy->id]);
        Transaction::factory()->create($waiting + ['account_id' => $closed->id]);
        // Neither a filed row nor a hand-entered one is waiting, and nor is anybody else's.
        Transaction::factory()->create(['category_id' => Category::factory()->create($owner)->id] + $waiting + ['account_id' => $busy->id]);
        Transaction::factory()->create(['source' => TransactionSource::Manual] + $waiting + ['account_id' => $busy->id]);
        $theirs = Account::factory()->create();
        Transaction::factory()->create(['user_id' => $theirs->user_id, 'account_id' => $theirs->id, 'source' => TransactionSource::Sync, 'category_id' => null]);

        $this->api('GET', '/counts')->assertOk()->assertExactJson(['data' => [
            'needs_category' => 2,
            'held' => 0,
            'accounts' => [
                ['id' => $busy->id, 'needs_category' => 2, 'held' => 0],
                ['id' => $clear->id, 'needs_category' => 0, 'held' => 0],
            ],
        ]]);
        $this->api('GET', "/accounts/{$busy->id}/transactions?review=1")->assertJsonCount(2, 'data');

        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->api('GET', '/counts')->assertNotFound();
    }

    public function test_a_category_is_suggested_from_the_users_rules_then_their_history(): void
    {
        $owner = ['user_id' => $this->user->id];
        $account = Account::factory()->create($owner);
        [$coffee, $gifts] = [Category::factory()->create($owner + ['name' => 'Coffee']), Category::factory()->create($owner + ['name' => 'Gifts'])];
        Transaction::factory()->create($owner + ['account_id' => $account->id, 'payee' => 'Corner Cafe', 'category_id' => $coffee->id]);
        $suggest = fn (array $query) => $this->api('POST', '/categories/suggestion', $query + ['direction' => 'outflow']);

        $suggest(['payee' => 'corner cafe'])->assertOk()->assertExactJson(['data' => ['category_id' => $coffee->id]]);
        $suggest(['payee' => 'Qzxv Holdings'])->assertOk()->assertExactJson(['data' => ['category_id' => null]]);

        CategoryRule::factory()->create($owner + ['pattern' => 'corner', 'match_field' => RuleMatchField::Payee, 'category_id' => $gifts->id]);
        $suggest(['payee' => 'Corner Cafe'])->assertJsonPath('data.category_id', $gifts->id);

        $suggest([])->assertUnprocessable()->assertJsonValidationErrors('payee');
        $suggest(['payee' => 'X', 'direction' => 'sideways'])->assertUnprocessable()->assertJsonValidationErrors('direction');

        // Never in a URL, where an access log would keep it.
        $this->api('GET', '/categories/suggestion?payee=Corner+Cafe&direction=outflow')->assertStatus(405);
        $this->api('POST', '/categories/suggestion?payee=Corner+Cafe', ['direction' => 'outflow'])->assertJsonValidationErrors('payee');

        // Somebody else's history is theirs.
        [, $stranger] = $this->apiToken();
        $this->api('POST', '/categories/suggestion', ['payee' => 'Corner Cafe', 'direction' => 'outflow'], token: $stranger)
            ->assertExactJson(['data' => ['category_id' => null]]);
    }

    public function test_an_edit_shares_the_web_forms_rules_and_leaves_out_what_was_not_sent(): void
    {
        $owner = ['user_id' => $this->user->id];
        $account = Account::factory()->create($owner);
        $category = Category::factory()->create($owner);
        $row = Transaction::factory()->create($owner + ['account_id' => $account->id, 'memo' => 'kept', 'category_id' => $category->id]);
        $edit = ['date' => '2026-10-27', 'payee' => 'Corner Café', 'amount' => '1,234.50', 'direction' => 'inflow'];

        $this->api('PUT', "/transactions/{$row->id}", $edit)->assertOk()
            ->assertJsonPath('data.date', '2026-10-27')
            ->assertJsonPath('data.payee', 'Corner Café')
            ->assertJsonPath('data.amount', '1234.50')
            ->assertJsonPath('data.memo', 'kept')
            ->assertJsonPath('data.category_id', $category->id);
        $this->api('PUT', "/transactions/{$row->id}", $edit + ['memo' => null, 'category_id' => null])
            ->assertJsonPath('data.memo', null)->assertJsonPath('data.category_id', null);

        $this->api('PUT', "/transactions/{$row->id}", ['amount' => '0'] + $edit)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->api('PUT', "/transactions/{$row->id}", $edit + ['category_id' => Category::factory()->create()->id])
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    public function test_a_split_row_keeps_its_categories_and_its_floor_when_edited(): void
    {
        $owner = ['user_id' => $this->user->id];
        [$dormant, $food, $other] = Category::factory()->count(3)->create($owner)->all();
        $row = Transaction::factory()->create($owner + ['account_id' => Account::factory()->create($owner)->id, 'amount' => -50, 'category_id' => $dormant->id]);
        $row->splits()->create(['category_id' => $food->id, 'amount' => 30, 'sort_order' => 0]);
        $edit = ['date' => '2026-10-27', 'payee' => 'Market', 'direction' => 'outflow', 'category_id' => $other->id];

        $this->api('PUT', "/transactions/{$row->id}", $edit + ['amount' => '29.99'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->api('PUT', "/transactions/{$row->id}", $edit + ['amount' => '30.00'])->assertOk()
            ->assertJsonPath('data.amount', '-30.00')->assertJsonPath('data.split', true);
        $this->assertSame($dormant->id, $row->fresh()->category_id);
        $this->assertSame(1, $row->splits()->count());
    }

    public function test_a_transaction_can_be_deleted_but_a_transfer_is_left_to_the_web(): void
    {
        $owner = ['user_id' => $this->user->id];
        [$from, $to] = Account::factory()->count(2)->create($owner)->all();
        $row = Transaction::factory()->create($owner + ['account_id' => $from->id]);
        $this->api('DELETE', "/transactions/{$row->id}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
        $this->assertModelMissing($row);
        // Asked again after a lost answer: already gone.
        $this->api('DELETE', "/transactions/{$row->id}")->assertNotFound()->assertJsonPath('code', 'not_found');

        app(TransferService::class)->create($from, $to, ['date' => '2026-10-27', 'amount' => 20, 'memo' => null, 'category_id' => null]);
        foreach (Transaction::query()->where('user_id', $this->user->id)->pluck('id') as $leg) {
            $this->api('DELETE', "/transactions/{$leg}")->assertUnprocessable()->assertJsonPath('code', 'transaction_not_editable');
            $this->api('PUT', "/transactions/{$leg}", ['date' => '2026-10-27', 'payee' => 'X', 'amount' => '1', 'direction' => 'outflow'])
                ->assertUnprocessable()->assertJsonPath('code', 'transaction_not_editable');
        }
        $this->api('GET', "/accounts/{$from->id}/transactions")->assertJsonPath('data.0.editable', false);
    }

    public function test_editing_and_deleting_need_their_own_scope_and_an_account_that_can_write(): void
    {
        $row = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => Account::factory()->create(['user_id' => $this->user->id])->id]);
        $theirs = Transaction::factory()->create();
        $edit = ['date' => '2026-10-27', 'payee' => 'X', 'amount' => '1', 'direction' => 'outflow'];

        // What an app approved before this scope existed holds.
        [, $older] = $this->apiToken($this->user, ['read:ledger', 'write:transactions']);
        $this->api('PUT', "/transactions/{$row->id}", $edit, token: $older)->assertForbidden()->assertJsonPath('code', 'missing_scope');
        $this->api('DELETE', "/transactions/{$row->id}", token: $older)->assertForbidden()->assertJsonPath('code', 'missing_scope');

        $this->api('PUT', "/transactions/{$theirs->id}", $edit)->assertNotFound();
        $this->api('DELETE', "/transactions/{$theirs->id}")->assertNotFound();

        $this->app->instance(AccountAccess::class, new class implements AccountAccess
        {
            public function levelFor(User $user): AccessLevel
            {
                return AccessLevel::readOnly('Paused.');
            }
        });
        $this->api('DELETE', "/transactions/{$row->id}")->assertForbidden()->assertJsonPath('code', 'read_only');
        $this->assertModelExists($row);
        $this->assertModelExists($theirs);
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

    public function test_the_listing_across_accounts_holds_every_open_ledger_and_no_one_elses(): void
    {
        $owner = ['user_id' => $this->user->id];
        [$a, $b] = [Account::factory()->create($owner), Account::factory()->create($owner)];
        $closed = Account::factory()->create($owner + ['active' => false]);
        $row = fn (Account $account, string $date, array $more = []) => Transaction::factory()
            ->create($more + ['user_id' => $account->user_id, 'account_id' => $account->id, 'date' => $date]);
        $old = $row($a, '2026-01-01', ['source' => TransactionSource::Sync, 'category_id' => null]);
        $new = $row($b, '2026-02-01', ['source' => TransactionSource::Manual]);
        $shut = $row($closed, '2026-03-01');
        $theirs = $row(Account::factory()->create(), '2026-03-02');

        $ids = fn (string $query) => $this->api('GET', '/transactions'.$query)->assertOk()->json('data.*.id');
        $this->assertSame([$new->id, $old->id], $ids(''));
        $this->assertSame([$old->id], $ids('?review=1'));
        $this->assertSame([$new->id], $ids('?from=2026-01-15'));
        $this->api('GET', '/transactions?search=rent')->assertUnprocessable()->assertJsonValidationErrors('search');

        // A closed ledger's row can still be read by id; another user's cannot.
        $this->api('GET', "/transactions/{$shut->id}")->assertOk()->assertJsonPath('data.id', $shut->id);
        $this->api('GET', "/transactions/{$theirs->id}")->assertNotFound();

        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->api('GET', '/transactions')->assertNotFound();
    }

    public function test_the_listing_across_accounts_pages_without_losing_a_row(): void
    {
        $owner = ['user_id' => $this->user->id];
        $accounts = [Account::factory()->create($owner), Account::factory()->create($owner)];
        foreach (range(1, 60) as $n) {
            Transaction::factory()->create($owner + ['account_id' => $accounts[$n % 2]->id, 'date' => '2026-02-01']);
        }

        $first = $this->api('GET', '/transactions')->assertOk()->assertJsonCount(50, 'data');
        $second = $this->api('GET', '/transactions?cursor='.$first->json('meta.next_cursor'))->assertOk()->assertJsonCount(10, 'data');
        $this->assertCount(60, array_unique([...$first->json('data.*.id'), ...$second->json('data.*.id')]));
        $this->assertNull($second->json('meta.next_cursor'));
    }

    /** An app writes the outgoing row it was shown, and a transfer still ends up with one category. */
    public function test_an_app_sets_a_transfers_category_on_its_outgoing_row_only(): void
    {
        [$from, $to] = [Account::factory()->for($this->user)->create(), Account::factory()->for($this->user)->create()];
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $out = app(TransferService::class)->create($from, $to, ['date' => '2026-02-01', 'amount' => 50, 'category_id' => $income->id]);
        $this->assertSame($income->id, $out->transferPeer->category_id);

        $this->api('PUT', "/transactions/{$out->transfer_id}/category", ['category_id' => $expense->id])
            ->assertStatus(422)->assertJsonPath('code', 'category_not_editable');
        $this->api('PUT', "/transactions/{$out->id}/category", ['category_id' => $expense->id])
            ->assertOk()->assertJsonPath('data.category_id', $expense->id);
        $this->assertNull($out->transferPeer->fresh()->category_id);
    }

    public function test_a_transfer_names_the_account_on_its_other_side(): void
    {
        $owner = ['user_id' => $this->user->id];
        [$from, $to] = [Account::factory()->create($owner), Account::factory()->create($owner)];
        $this->actingAs($this->user);
        app(TransferService::class)->create($from, $to, ['date' => '2026-02-01', 'amount' => 50, 'memo' => null, 'category_id' => null]);
        $plain = Transaction::factory()->create($owner + ['account_id' => $from->id, 'date' => '2026-01-01']);

        $this->api('GET', "/accounts/{$from->id}/transactions")->assertJsonPath('data.0.transfer_account_id', $to->id)
            ->assertJsonPath('data.1.id', $plain->id)->assertJsonPath('data.1.transfer_account_id', null);
        $this->api('GET', "/accounts/{$to->id}/transactions")->assertJsonPath('data.0.transfer_account_id', $from->id);
    }

    public function test_the_budget_lines_give_the_year_and_its_months(): void
    {
        $this->travelTo('2026-03-20 12:00:00');
        $owner = ['user_id' => $this->user->id];
        $food = Category::factory()->create($owner + ['name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $pay = Category::factory()->create($owner + ['name' => 'Salary', 'group_name' => 'Income', 'cash_flow' => CashFlow::Income]);
        Budget::factory()->create($owner + ['category_id' => $food->id, 'year' => 2026, 'amount' => 1200]);
        Budget::factory()->create($owner + ['category_id' => $pay->id, 'year' => 2026, 'amount' => 60000]);
        foreach ([1, 2] as $month) {
            TrackingEntry::factory()->create($owner + ['category_id' => $food->id, 'year' => 2026, 'month' => $month, 'amount' => 700.25]);
        }

        $this->api('GET', '/budget/2026')->assertOk()
            ->assertJsonPath('data.has_budget', true)
            ->assertJsonPath('data.totals.expense', ['budget' => '1200.00', 'actual' => '1400.50', 'remaining' => '-200.50', 'budget_by_month' => array_fill(0, 12, '100.00')])
            ->assertJsonPath('data.totals.income.remaining', '60000.00')
            ->assertJsonPath('data.totals.transfer.budget', '0.00')
            ->assertJsonCount(2, 'data.lines')
            ->assertJsonFragment(['category_id' => $food->id, 'name' => 'Groceries', 'group' => 'Food', 'cash_flow' => 'expense',
                'budget' => '1200.00', 'actual' => '1400.50', 'remaining' => '-200.50', 'budget_by_month' => array_fill(0, 12, '100.00')]);
        $this->api('GET', '/budget/2025')->assertOk()->assertJsonPath('data.has_budget', false);
        $this->api('GET', '/budget/2199')->assertNotFound();
        $this->api('GET', '/budget/2026', token: $this->apiToken($this->user, ['read:dashboard'])[1])->assertJsonPath('code', 'missing_scope');

        // A budget needs no ledger.
        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->api('GET', '/budget/2026')->assertOk();
    }
}
