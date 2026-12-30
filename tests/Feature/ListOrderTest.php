<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Giving\GivingYear;
use App\Models\Account;
use App\Models\Asset;
use App\Models\DebtAccount;
use App\Models\GivingCause;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\PlanningMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The list order rule (docs/frontend-rules.md): what a reader drags is saved whole
 * or refused, and everywhere else that lists the same things follows it.
 */
class ListOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function account(string $name, array $attributes = []): Account
    {
        return Account::factory()->for($this->user)->create($attributes + [
            'name' => $name, 'type' => AccountType::Checking, 'active' => true,
        ]);
    }

    /** @param list<Account> $accounts */
    private function order(array $accounts): void
    {
        $this->putJson('/accounts/order', ['ids' => array_map(fn (Account $a) => $a->id, $accounts)])->assertOk();
    }

    public function test_the_accounts_page_lists_by_type_until_an_order_is_saved_and_in_that_order_after(): void
    {
        $savings = $this->account('Alpha', ['type' => AccountType::Savings]);
        $checking = $this->account('Zulu');
        $this->account('Bygone', ['active' => false]);

        $rows = fn (string ...$names) => array_map(fn ($name) => 'data-sort-value="'.$name.'"', $names);
        $this->get('/accounts')->assertSeeInOrder($rows('Zulu', 'Alpha', 'Bygone'), false);

        $this->order([$savings, $checking]);
        $this->get('/accounts')->assertSeeInOrder($rows('Alpha', 'Zulu', 'Bygone'), false);
    }

    public function test_menus_and_pickers_are_alphabetical_until_an_order_is_saved(): void
    {
        $b = $this->account('Bravo');
        $a = $this->account('Alpha');
        $names = fn () => Account::inMenu()->pluck('name')->all();

        $this->assertSame(['Alpha', 'Bravo'], $names());

        $this->order([$b, $a]);
        $this->assertSame(['Bravo', 'Alpha'], $names());

        // Two added since join the end, A–Z between themselves.
        $this->account('Delta');
        $this->account('Aardvark');
        $this->assertSame(['Bravo', 'Alpha', 'Aardvark', 'Delta'], $names());
    }

    public function test_the_ledger_switcher_and_a_picker_follow_the_order(): void
    {
        $a = $this->account('Amex', ['type' => AccountType::CreditCard]);
        $v = $this->account('Visa', ['type' => AccountType::CreditCard]);
        DebtAccount::factory()->for($this->user)->create();
        $this->order([$v, $a]);

        $this->assertSame(['Visa', 'Amex'], $this->get("/accounts/{$a->id}/ledger")->viewData('accounts')->pluck('name')->all());
        $this->assertSame(['Visa', 'Amex'], $this->get('/debt-advisor/debts')->viewData('accounts')->pluck('name')->all());
    }

    public function test_closing_an_account_gives_up_its_place(): void
    {
        [$a, $b, $c] = [$this->account('A'), $this->account('B'), $this->account('C')];
        $this->order([$c, $b, $a]);

        $this->put("/accounts/{$c->id}/close")->assertRedirect();
        $this->assertNull($c->refresh()->sort_order);
        $c->update(['active' => true]);

        $this->assertSame(['B', 'A', 'C'], Account::inMenu()->pluck('name')->all());
    }

    public function test_an_order_that_is_not_exactly_the_open_accounts_is_refused(): void
    {
        $a = $this->account('A');
        $b = $this->account('B');
        $closed = $this->account('Closed', ['active' => false]);
        $foreign = Account::factory()->for(User::factory())->create();

        foreach ([
            'missing' => [$a->id],
            'duplicate' => [$a->id, $a->id],
            'closed' => [$a->id, $b->id, $closed->id],
            'foreign' => [$a->id, $foreign->id],
            'empty' => [],
        ] as $case => $ids) {
            $this->assertSame(422, $this->putJson('/accounts/order', ['ids' => $ids])->status(), $case);
        }
        $this->assertSame(0, Account::query()->whereNotNull('sort_order')->count());
    }

    public function test_moving_a_row_is_not_an_edit_of_it(): void
    {
        $a = $this->account('A');
        $b = $this->account('B');
        DB::table('accounts')->update(['updated_at' => '2020-01-01 00:00:00']);

        $this->order([$b, $a]);

        $this->assertSame('2020-01-01', $a->refresh()->updated_at->toDateString());
    }

    public function test_one_open_account_draws_no_handle(): void
    {
        $this->account('Only');
        $this->get('/accounts')->assertDontSee('data-reorder-url', false)->assertDontSee('drag-handle', false);
    }

    public function test_the_planning_menu_follows_its_saved_order(): void
    {
        $default = array_keys(app(PlanningMenu::class)->for($this->user));
        $this->assertSame(['savings-goals', 'debt-advisor', 'life-insurance', 'health-insurance', 'giving', 'retirement'], $default);

        $order = ['retirement', 'giving', 'savings-goals', 'debt-advisor', 'health-insurance', 'life-insurance'];
        $this->putJson('/settings/tools/order', ['ids' => $order])->assertOk()->assertJson(['ids' => $order]);

        $keys = array_map(fn (string $key) => 'data-order-key="'.$key.'"', $order);
        $this->get('/dashboard')->assertSeeInOrder($keys, false);
        $this->get('/settings/tools')->assertSeeInOrder(array_map(fn (string $key) => 'data-reorder-id="'.$key.'"', $order), false);
    }

    public function test_a_tool_turned_off_keeps_its_place_and_a_new_one_takes_its_default(): void
    {
        $menu = fn () => array_keys(app(PlanningMenu::class)->for($this->user->fresh()));

        $this->putJson('/settings/tools/order', ['ids' => ['giving', 'retirement', 'savings-goals', 'debt-advisor', 'life-insurance', 'health-insurance']])->assertOk();
        $this->put('/settings/tools/giving', ['enabled' => 0]);
        $this->assertSame(['retirement', 'savings-goals', 'debt-advisor', 'life-insurance', 'health-insurance'], $menu());
        $this->put('/settings/tools/giving', ['enabled' => 1]);
        $this->assertSame('giving', $menu()[0]);

        // Ordered while off, so the order never names it: after health insurance.
        $this->put('/settings/tools/giving', ['enabled' => 0]);
        $this->putJson('/settings/tools/order', ['ids' => ['health-insurance', 'retirement', 'savings-goals', 'debt-advisor', 'life-insurance']])->assertOk();
        $this->put('/settings/tools/giving', ['enabled' => 1]);
        $this->assertSame(['health-insurance', 'giving', 'retirement', 'savings-goals', 'debt-advisor', 'life-insurance'], $menu());
    }

    public function test_a_menu_order_that_is_not_exactly_the_menu_is_refused(): void
    {
        $this->signIn(User::factory()->coreOnly()->create());

        foreach ([
            ['savings-goals', 'debt-advisor'],
            ['savings-goals', 'debt-advisor', 'debt-advisor'],
            ['savings-goals', 'debt-advisor', 'retirement', 'giving'],
            ['savings-goals', 'debt-advisor', 'nonsense'],
        ] as $ids) {
            $this->putJson('/settings/tools/order', ['ids' => $ids])->assertUnprocessable();
        }
        $this->assertSame(0, UserSetting::query()->whereNotNull('tool_order')->count());
    }

    public function test_a_malformed_stored_menu_order_reads_as_the_default(): void
    {
        $settings = UserSetting::query()->firstOrNew(['user_id' => $this->user->id]);
        $settings->tool_order = ['gone', ['nested'], 7, 'retirement'];
        $settings->save();

        $this->assertSame(
            ['savings-goals', 'debt-advisor', 'life-insurance', 'health-insurance', 'giving'],
            array_values(array_diff(array_keys(app(PlanningMenu::class)->for($this->user->fresh())), ['retirement'])),
        );
        $this->get('/dashboard')->assertOk();
    }

    public function test_causes_keep_one_order_for_every_year_and_the_overview_follows_it(): void
    {
        $year = (int) now()->year;
        $make = fn (string $name, int $at, array $more = []) => GivingCause::factory()
            ->create($more + ['user_id' => $this->user->id, 'name' => $name, 'sort_order' => $at]);
        $a = $make('Alpha', 0);
        $gone = $make('Bygone', 1, ['archived_at' => now()]);
        $older = $make('Ancient', 2, ['archived_at' => now()]);
        $c = $make('Charlie', 3);

        // The archived ones have nothing this year, so the page never listed them.
        $this->putJson("/giving/{$year}/causes/order", ['ids' => [$c->id, $a->id]])->assertOk();

        $this->assertSame(
            ['Charlie', 'Alpha', 'Bygone', 'Ancient'],
            GivingCause::forUser()->orderBy('sort_order')->pluck('name')->all(),
        );
        $this->get("/giving/{$year}/causes")->assertOk()
            ->assertSeeInOrder(['data-reorder-id="'.$c->id.'"', 'data-reorder-id="'.$a->id.'"'], false)
            ->assertSee('Back to my order');
        $this->get('/giving')->assertSeeInOrder(['Charlie', 'Alpha'])
            ->assertDontSee('data-sortable', false)->assertDontSee('drag-handle', false);
        $this->assertSame(['Charlie', 'Alpha'], GivingYear::load($year - 1)->causes->pluck('name')->all());

        foreach ([[$c->id], [$c->id, $c->id], [$c->id, $a->id, $gone->id], [$c->id, GivingCause::factory()->for(User::factory())->create()->id]] as $ids) {
            $this->putJson("/giving/{$year}/causes/order", ['ids' => $ids])->assertUnprocessable();
        }
        $this->putJson('/giving/1800/causes/order', ['ids' => [$c->id, $a->id]])->assertNotFound();
    }

    public function test_the_asset_list_sorts_by_its_columns(): void
    {
        Asset::factory()->for($this->user)->create(['value' => 1234]);

        $this->get('/assets')->assertOk()
            ->assertSee('data-sort-restore="assetsTable"', false)
            ->assertSee('data-sort-value="1234.00"', false)
            ->assertSee('Original order');
    }
}
