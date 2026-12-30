<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Contracts\AccountAccess;
use App\Enums\AccountType;
use App\Enums\BankConnectionStatus;
use App\Enums\BankFeedStatus;
use App\Enums\BudgetTone;
use App\Enums\CashFlow;
use App\Enums\LedgerStatusFilter;
use App\Enums\RemoteTransactionState;
use App\Enums\SavingsGoalStatus;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Guidance\Severity;
use App\Http\Middleware\EnsureSupportedAppVersion;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\RetirementAccount;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AccessLevel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The client API's v1 contract, pinned — the compatibility rule in
 * docs/api-rules.md made executable. Two halves:
 *
 * 1. **Enum wire values.** Several are derived from PHP case *names*
 *    (`Str::snake($status->name)`), so renaming a case would silently rename a
 *    value every installed app build switches on. The lists are written out
 *    here; a rename fails this test instead of shipping.
 *
 * 2. **Response shapes.** Every endpoint, and every error a client is expected
 *    to branch on, is called against one fixed, realistic account and its
 *    response compared to `docs/api/fixtures/<name>.json` by **shape**: the
 *    same keys, the same value types, recursively. Values are not compared, so
 *    a fixture survives a factory changing a default; a removed, renamed or
 *    retyped field does not survive. Adding a field fails too, deliberately —
 *    regenerate and the diff of the fixture *is* the review of the change.
 *
 * Regenerate with `UPDATE_API_FIXTURES=1` after an intended change. The
 * fixtures are also what an app is built against without this repository
 * (`docs/api/README.md`), which is why they hold real output rather than
 * hand-typed samples.
 */
class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURES = 'docs/api/fixtures';

    /** Rows a listing fixture keeps; the shape is read from the first. */
    private const LISTING_ROWS = 3;

    private User $user;

    private string $token;

    private FakeBankProvider $bank;

    /** @var array<string, string> path placeholder => id */
    private array $ids = [];

    /** @var list<string> */
    private array $mismatches = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-19 12:00:00');
        // A production error body carries no trace; debug's would be in the fixture.
        config(['app.debug' => false, 'finuoso.bank_sync.enabled' => true, 'finuoso.bank_sync.provider' => 'fake',
            'finuoso.bank_sync.providers' => ['fake' => ['enabled' => true]]]);
        $this->bank = new FakeBankProvider;
        $this->bank->account('ACT-1', 'Everyday Checking');
        $this->app->instance(FakeBankProvider::class, $this->bank);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));

        $this->user = User::factory()->create(['name' => 'Alex Example', 'email' => 'alex@example.test']);
        $this->user->settings->fill(['timezone' => 'America/New_York'])->save();
        [, $this->token] = $this->apiToken($this->user);
        $this->seedAccount();
    }

    public function test_enum_wire_values_are_pinned(): void
    {
        $snake = fn (string $enum) => array_map(fn ($case) => Str::snake($case->name), $enum::cases());
        $values = fn (string $enum) => array_map(fn ($case) => $case->value, $enum::cases());

        $this->assertSame(['checking', 'savings', 'credit_card', 'cash', 'investment', 'other', 'loan'], $snake(AccountType::class));
        $this->assertSame(['manual', 'import', 'sync'], $snake(TransactionSource::class));
        $this->assertSame(['pending', 'uncleared', 'cleared'], $snake(TransactionStatus::class));
        $this->assertSame(['income', 'expense', 'transfer'], $snake(CashFlow::class));
        $this->assertSame(['fully_funded', 'on_track', 'behind', 'not_fully_funded'], $values(SavingsGoalStatus::class));
        $this->assertSame(['good', 'warning', 'danger'], $values(BudgetTone::class));
        // `not_linked` is the Accounts page's alone; an account without a feed says null.
        $this->assertSame(['active', 'paused', 'not_linked'], $values(BankFeedStatus::class));
        $this->assertSame(['info', 'warning'], $values(Severity::class));
        // Of these a connection is never listed `disconnected`, and an answered bank row is held, written or dismissed.
        $this->assertSame(['active', 'needs_attention', 'disconnected'], $values(BankConnectionStatus::class));
        $this->assertSame(['pending', 'staged', 'held', 'written', 'dismissed', 'vanished'], $values(RemoteTransactionState::class));
        // Inputs a client sends.
        $this->assertSame(['all', 'cleared', 'uncleared'], $values(LedgerStatusFilter::class));
    }

    public function test_every_response_keeps_its_published_shape(): void
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Finuoso', ['finuoso://auth'], confidential: false);
        $client->forceFill(['id' => '019a9c3e-5b1f-7d42-9c55-3f0e8a7b6c21'])->save();
        config(['finuoso.api.app_client_id' => $client->getKey()]);
        $this->check('server', 'GET', '/server', token: false);
        $this->check('me', 'GET', '/me');
        $this->check('glance', 'GET', '/glance');
        $this->check('accounts', 'GET', '/accounts');
        $this->check('categories', 'GET', '/categories');
        $this->check('transactions', 'GET', '/accounts/{account}/transactions', listing: true);
        $this->check('transactions-review', 'GET', '/accounts/{account}/transactions?review=1', listing: true);
        $first = $this->check('transactions-page', 'GET', '/accounts/{card}/transactions', listing: true);
        $this->check('transactions-next-page', 'GET', '/accounts/{card}/transactions?cursor='.$first->json('meta.next_cursor'), listing: true);
        $this->check('category-suggestion', 'POST', '/categories/suggestion', ['payee' => 'Green Grocer', 'direction' => 'outflow']);
        $this->check('guidance', 'GET', '/guidance');

        $this->check('transaction-category', 'PUT', '/transactions/{synced}/category', ['category_id' => (int) $this->ids['groceries']]);
        $this->check('transaction-memo', 'PUT', '/transactions/{synced}/memo', ['memo' => 'Weekly shop']);
        $this->check('transaction-status', 'PUT', '/transactions/{synced}/status', ['cleared' => true]);
        $this->check('guidance-answer', 'PUT', '/guidance/set-up-categories', ['action' => 'snooze']);

        $capture = ['date' => '2026-11-19', 'payee' => 'Corner Cafe', 'memo' => null, 'amount' => '4.50',
            'direction' => 'outflow', 'category_id' => (int) $this->ids['dining']];
        $created = $this->check('transaction-create', 'POST', '/accounts/{account}/transactions', $capture, ['Idempotency-Key' => 'capture-0001']);
        $this->ids['captured'] = (string) $created->json('data.id');
        $this->check('transaction-create-replayed', 'POST', '/accounts/{account}/transactions', $capture, ['Idempotency-Key' => 'capture-0001']);

        $this->check('transaction-update', 'PUT', '/transactions/{captured}', ['payee' => 'Corner Café', 'amount' => '5.25'] + $capture);
        $this->check('transaction-delete', 'DELETE', '/transactions/{captured}');

        $this->check('budget', 'GET', '/budget/2026');
        $this->check('transactions-all', 'GET', '/transactions?from=2026-11-01', listing: true);
        $this->check('transaction', 'GET', '/transactions/{transfer_in}');

        // After the guidance, which would otherwise be about these.
        $this->seedReview();
        $this->check('counts', 'GET', '/counts');
        $this->check('bank-review', 'GET', '/bank-review');
        $this->check('bank-review-answer', 'POST', '/bank-review/{held}', ['action' => 'same', 'transaction_id' => (int) $this->ids['typed']]);
        $this->check('error-already-answered', 'POST', '/bank-review/{held}', ['action' => 'same', 'transaction_id' => (int) $this->ids['typed']]);
        $this->check('bank-connections', 'GET', '/bank-connections');
        $this->bank->posted('TXN-4', 'ACT-1', '2026-11-18', -12.40, 'CORNER PHARMACY');
        $this->check('bank-sync', 'POST', '/bank-connections/{connection}/sync');
        $this->check('error-sync-too-soon', 'POST', '/bank-connections/{connection}/sync');

        // Its own token, since it ends the one it is called with.
        $this->check('connection-delete', 'DELETE', '/connection', token: $this->apiToken($this->user)[1]);

        $this->check('error-unauthenticated', 'GET', '/me', token: false);
        $this->check('error-missing-scope', 'GET', '/accounts', token: $this->apiToken($this->user, ['read:dashboard'])[1]);
        $this->check('error-not-found', 'GET', '/accounts/999999/transactions');
        $this->check('error-validation', 'POST', '/accounts/{account}/transactions',
            ['date' => '2026-11-19', 'payee' => 'Nothing', 'amount' => '0', 'direction' => 'outflow']);
        $this->check('error-idempotency-mismatch', 'POST', '/accounts/{account}/transactions',
            ['amount' => '5.00'] + $capture, ['Idempotency-Key' => 'capture-0001']);
        $this->check('error-category-not-editable', 'PUT', '/transactions/{transfer_in}/category', ['category_id' => null]);
        $this->check('error-transaction-not-editable', 'DELETE', '/transactions/{transfer_in}');
        $this->check('error-not-dismissible', 'PUT', '/guidance/set-up-categories', ['action' => 'dismiss']);

        // Only reads follow, so the account can stay held to them.
        $this->app->instance(AccountAccess::class, new class implements AccountAccess
        {
            public function levelFor(User $user): AccessLevel
            {
                return AccessLevel::readOnly('Your account is paused. You can still see everything in it.');
            }
        });
        $this->check('error-read-only', 'POST', '/accounts/{account}/transactions', $capture);

        config(['finuoso.api.min_app_version' => '2.0.0']);
        $this->check('error-upgrade-required', 'GET', '/me', headers: [EnsureSupportedAppVersion::HEADER => '1.4.0']);
        config(['finuoso.api.min_app_version' => null]);

        config(['finuoso.api.requests_per_minute' => 1]);
        [, $limited] = $this->apiToken($this->user);
        $this->api('GET', '/me', token: $limited);
        $this->check('error-rate-limited', 'GET', '/me', token: $limited);

        $this->assertSame([], $this->mismatches, implode("\n", $this->mismatches));
    }

    /**
     * Call one endpoint and compare (or, with UPDATE_API_FIXTURES, record) it.
     * Answers the response, so a later call can follow it (a next cursor).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function check(string $name, string $method, string $path, array $body = [], array $headers = [],
        string|false|null $token = null, bool $listing = false): TestResponse
    {
        $response = $this->api($method, $path, $body, $headers, $token);
        $actual = $response->json() ?? [];

        if ($listing && isset($actual['data'])) {
            $actual['data'] = array_slice($actual['data'], 0, self::LISTING_ROWS);
        }

        $file = base_path(self::FIXTURES."/{$name}.json");

        if (env('UPDATE_API_FIXTURES')) {
            $fixture = array_filter([
                'request' => array_filter([
                    'method' => $method,
                    'path' => '/api/v1'.$path,
                    'headers' => ($token === false ? [] : ['Authorization' => 'Bearer <access token>']) + $headers,
                    'body' => $body ?: null,
                ]),
                'note' => $listing ? 'data trimmed to the first '.self::LISTING_ROWS.' rows; a page holds up to 50' : null,
                'status' => $response->status(),
                'headers' => $this->notableHeaders($response) ?: null,
                'body' => $actual,
            ], fn ($value) => $value !== null);

            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

            return $response;
        }

        if (! is_file($file)) {
            $this->mismatches[] = "{$name}: no fixture — run with UPDATE_API_FIXTURES=1";

            return $response;
        }

        $fixture = json_decode(file_get_contents($file), true);

        if ($fixture['status'] !== $response->status()) {
            $this->mismatches[] = "{$name}: status {$response->status()}, fixture says {$fixture['status']}";
        }

        if ($this->shape($fixture['body']) !== $this->shape($actual)) {
            $this->mismatches[] = "{$name}: body shape changed\n  fixture: ".json_encode($this->shape($fixture['body']))
                ."\n  actual:  ".json_encode($this->shape($actual));
        }

        return $response;
    }

    /**
     * Keys and value types, recursively. A list is the shape of its first item
     * (an empty list is just a list); an object keeps its keys in order.
     */
    private function shape(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return $value === [] ? ['list'] : ['list', $this->shape($value[0])];
            }

            return array_map(fn ($item) => $this->shape($item), $value);
        }

        return get_debug_type($value);
    }

    /** @return array<string, string> */
    private function notableHeaders(TestResponse $response): array
    {
        return collect(['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'Idempotent-Replayed'])
            ->mapWithKeys(fn ($header) => [$header => $response->headers->get($header)])
            ->filter(fn ($value) => $value !== null)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function api(string $method, string $path, array $body = [], array $headers = [], string|false|null $token = null): TestResponse
    {
        app('auth')->forgetGuards();
        $path = strtr($path, collect($this->ids)->mapWithKeys(fn ($id, $key) => ['{'.$key.'}' => $id])->all());

        if ($token !== false) {
            $headers['Authorization'] = 'Bearer '.($token ?? $this->token);
        }

        // A fresh header bag per call: the test client otherwise carries one
        // call's Authorization into the next.
        $this->defaultHeaders = [];

        return $this->withHeaders($headers)->json($method, '/api/v1'.$path, $body);
    }

    /** One household's worth of figures, fixed so a regenerated fixture reads the same. */
    private function seedAccount(): void
    {
        $owner = ['user_id' => $this->user->id];

        $salary = Category::factory()->create($owner + ['name' => 'Salary', 'group_name' => 'Income', 'cash_flow' => CashFlow::Income]);
        $groceries = Category::factory()->create($owner + ['name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);
        $dining = Category::factory()->create($owner + ['name' => 'Dining Out', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);

        foreach ([[$salary, 72000, 6000], [$groceries, 9600, 850], [$dining, 2400, 310]] as [$category, $budget, $monthly]) {
            Budget::factory()->create($owner + ['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
            foreach (range(1, 10) as $month) {
                TrackingEntry::factory()->create($owner + ['category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $monthly]);
            }
        }

        $checking = Account::factory()->create($owner + [
            'name' => 'Everyday Checking', 'type' => AccountType::Checking, 'institution' => 'First Example Bank',
            'starting_balance' => 2500, 'started_on' => '2026-01-01',
        ]);
        $savings = Account::factory()->create($owner + [
            'name' => 'Rainy Day Savings', 'type' => AccountType::Savings, 'institution' => 'First Example Bank',
            'starting_balance' => 8000, 'started_on' => '2026-01-01',
        ]);

        $row = fn (array $attributes) => Transaction::factory()->create($owner + ['account_id' => $checking->id] + $attributes);
        $row(['date' => '2026-11-01', 'payee' => 'Acme Payroll', 'amount' => 3000, 'category_id' => $salary->id, 'status' => TransactionStatus::Cleared]);
        $row(['date' => '2026-11-03', 'payee' => 'Green Grocer', 'amount' => -84.12, 'category_id' => $groceries->id, 'status' => TransactionStatus::Cleared]);
        $row(['date' => '2026-11-10', 'payee' => 'Noodle Bar', 'amount' => -23.50, 'category_id' => $dining->id]);
        $synced = $row(['date' => '2026-11-17', 'payee' => 'MARKET ST GROCERY 0042', 'amount' => -61.07, 'source' => TransactionSource::Sync, 'status' => TransactionStatus::Cleared]);
        $row(['date' => '2026-11-18', 'payee' => 'CITY TRANSIT', 'amount' => -2.75, 'source' => TransactionSource::Sync, 'status' => TransactionStatus::Pending]);

        // A transfer pair, written the way TransferService links one.
        $out = $row(['date' => '2026-11-05', 'payee' => 'Transfer to Rainy Day Savings', 'amount' => -200]);
        $in = Transaction::factory()->create($owner + [
            'account_id' => $savings->id, 'date' => '2026-11-05', 'payee' => 'Transfer from Everyday Checking',
            'amount' => 200, 'transfer_id' => $out->id,
        ]);
        $out->update(['transfer_id' => $in->id]);

        // A split that leaves part of the amount unallocated, first in the listing.
        $row(['date' => '2026-11-19', 'payee' => 'Corner Market', 'amount' => -100, 'status' => TransactionStatus::Cleared])
            ->splits()->createMany([
                ['category_id' => $groceries->id, 'amount' => 60, 'sort_order' => 0],
                ['category_id' => $dining->id, 'amount' => 25, 'sort_order' => 1],
            ]);

        // The bank feed behind the checking account.
        $connection = new BankConnection(['provider' => 'fake', 'label' => 'First Example Bank', 'status' => BankConnectionStatus::Active]);
        $connection->credentials = ['token' => 'example'];
        $connection->forceFill($owner)->save();
        $remote = RemoteAccount::query()->forceCreate($owner + [
            'bank_connection_id' => $connection->id, 'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
            'account_id' => $checking->id, 'balance' => 5000, 'balance_as_of' => '2026-11-18 09:00:00',
            'sync_from' => '2026-11-01',
        ]);

        // A card busy enough to page: 55 rows is one full page of 50 and a second.
        $card = Account::factory()->create($owner + [
            'name' => 'Example Rewards Card', 'type' => AccountType::CreditCard, 'institution' => 'Example Card Co',
            'starting_balance' => 0, 'started_on' => '2026-01-01',
        ]);
        foreach (range(1, 55) as $n) {
            Transaction::factory()->create($owner + [
                'account_id' => $card->id, 'date' => Carbon::parse('2026-09-01')->addDays($n)->toDateString(),
                'payee' => 'Card purchase '.$n, 'amount' => -10 - $n, 'category_id' => $groceries->id,
                'status' => TransactionStatus::Cleared,
            ]);
        }

        DebtAccount::factory()->create($owner + ['name' => 'Visa', 'balance' => 1850, 'apr_pct' => 22.99, 'minimum_payment' => 55]);
        RetirementAccount::factory()->create($owner + ['name' => '401(k)', 'balance' => 64000, 'monthly_contribution' => 500,
            'employer_match_monthly' => 250, 'expected_return_pct' => 6]);
        SavingsGoal::factory()->create($owner + ['name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 8000,
            'target_date' => '2027-12-31', 'started_on' => '2026-01-01']);

        $this->ids = [
            'account' => (string) $checking->id,
            'card' => (string) $card->id,
            'synced' => (string) $synced->id,
            'transfer_in' => (string) $in->id,
            'groceries' => (string) $groceries->id,
            'dining' => (string) $dining->id,
            'connection' => (string) $connection->id,
            'remote' => (string) $remote->id,
        ];
    }

    /** One bank row in each of the three lists of GET /bank-review. */
    private function seedReview(): void
    {
        $ledger = fn (string $payee) => Transaction::query()->where('payee', $payee)->firstOrFail();
        $row = fn (string $id, string $date, float $amount, string $payee, array $more) => RemoteTransaction::query()->forceCreate($more + [
            'user_id' => $this->user->id, 'remote_account_id' => (int) $this->ids['remote'], 'external_id' => $id,
            'posted_on' => $date, 'amount' => $amount, 'payee' => $payee, 'last_seen_at' => now(),
        ]);

        $this->ids['typed'] = (string) $ledger('Noodle Bar')->id;
        $this->ids['held'] = (string) $row('TXN-1', '2026-11-11', -23.50, 'NOODLE BAR 114',
            ['state' => RemoteTransactionState::Held, 'matched_transaction_id' => (int) $this->ids['typed']])->id;
        $row('TXN-2', '2026-11-12', -9.99, 'TEST CHARGE', ['state' => RemoteTransactionState::Dismissed]);
        $row('TXN-3', '2026-11-04', -84.12, 'GREEN GROCER 7',
            ['state' => RemoteTransactionState::Written, 'transaction_id' => $ledger('Green Grocer')->id]);
    }
}
