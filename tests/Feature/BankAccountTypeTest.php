<?php

namespace Tests\Feature;

use App\BankSync\BankSyncer;
use App\BankSync\ProviderRegistry;
use App\Enums\AccountType;
use App\Enums\BankConnectionStatus;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use App\Support\EmergencyFundFactors;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * A ledger made from a bank account takes the type the provider reported (the
 * account-type rule in docs/bank-sync-rules.md). Typed from the name alone, every
 * loan, retirement account and HSA of a real household arrived as Checking, and
 * the loans netted cash on hand down to nothing.
 */
class BankAccountTypeTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private BankConnection $connection;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = $this->signIn();
        $this->connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $this->connection->credentials = ['token' => 'tok'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
    }

    private function linkEverything(): void
    {
        app(BankSyncer::class)->sync($this->connection);
        $links = RemoteAccount::query()->pluck('id')->mapWithKeys(fn (int $id) => [$id => 'new'])->all();
        $this->put("/bank-connections/{$this->connection->id}/links", ['links' => $links])->assertRedirect('/accounts');
    }

    public function test_every_linked_account_takes_the_reported_type_whatever_its_name(): void
    {
        $types = ['Plaid 401k' => AccountType::Investment, 'Plaid HSA' => AccountType::Other, 'Plaid CD' => AccountType::Savings,
            'Plaid Mortgage' => AccountType::Loan, 'Plaid Home Equity Line of Credit' => AccountType::Loan,
            // Named for one thing and reported as another: the report wins.
            'Rainy Day Savings' => AccountType::Investment, 'Plaid Credit Card' => AccountType::CreditCard];
        foreach ($types as $name => $type) {
            $this->fake->account($name, $name, 100.0, $type);
        }
        // A provider that does not say leaves it to the name.
        $this->fake->account('Unsaid', 'Student Loan', -900.0);

        $this->linkEverything();

        $made = Account::query()->get()->mapWithKeys(fn (Account $a) => [$a->name => $a->type]);
        foreach ([...$types, 'Student Loan' => AccountType::Loan] as $name => $type) {
            $this->assertSame($type, $made[$name], $name);
        }
    }

    public function test_loans_are_not_netted_against_cash_on_hand(): void
    {
        $this->fake->account('C', 'Everyday', 110.0, AccountType::Checking);
        $this->fake->account('S', 'Reserve', 210.0, AccountType::Savings);
        $this->fake->account('M', 'House', -56302.06, AccountType::Loan);
        $this->fake->account('H', 'Health', 6009.0, AccountType::Other);
        $this->linkEverything();

        $sentence = (new ReflectionMethod(EmergencyFundFactors::class, 'thinCash'))->invoke(null, 2000.0);

        $this->assertStringContainsString('Outside your goals you hold $320.00', $sentence);
    }

    public function test_a_loan_is_neither_offered_nor_accepted_as_a_goals_account(): void
    {
        $loan = Account::factory()->for($this->user)->create(['name' => 'Car Note', 'type' => AccountType::Loan, 'starting_balance' => -9000]);
        $savings = Account::factory()->for($this->user)->create(['type' => AccountType::Savings]);

        $this->assertSame([$savings->id], $this->get('/savings-goals')->viewData('accounts')->pluck('id')->all());
        $this->post('/savings-goals', ['name' => 'Loan', 'target_amount' => 100, 'target_date' => now()->addYear()->toDateString(), 'account_ids' => [$loan->id]])
            ->assertSessionHasErrors('account_ids.0');
        $this->get('/accounts')->assertOk()->assertSee('const LIABILITY_TYPES = ["2","6"]', false);
        $this->assertSame(9000.0, $loan->owedBalance());
    }
}
