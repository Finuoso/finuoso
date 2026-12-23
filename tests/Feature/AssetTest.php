<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\User;
use App\Services\PaymentCapacityService;
use App\Support\GlanceSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The asset rule (docs/asset-rules.md): an asset is its own record that a debt
 * points at, so paying the debt off leaves it in net worth, and it feeds net
 * worth and nothing else.
 */
class AssetTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_the_page_lists_assets_with_the_loans_that_paid_for_them(): void
    {
        $home = Asset::factory()->for($this->user)->create(['name' => 'Home', 'value' => 400000]);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Mortgage', 'asset_id' => $home->id]);

        $this->get('/assets')->assertOk()
            ->assertSee('Home')
            ->assertSee('$400,000.00')
            ->assertSee('Mortgage');
    }

    public function test_adding_an_asset_dates_its_value_today(): void
    {
        $this->post('/assets', ['name' => 'Car', 'kind' => 'vehicle', 'value' => '$18,500'])
            ->assertRedirect('/assets');

        $asset = Asset::query()->sole();
        $this->assertSame(AssetKind::Vehicle, $asset->kind);
        $this->assertSame('18500.00', $asset->value);
        $this->assertSame(today()->toDateString(), $asset->valued_on->toDateString());
    }

    public function test_names_are_unique_per_user(): void
    {
        Asset::factory()->for($this->user)->create(['name' => 'Home']);
        Asset::factory()->create(['name' => 'Car']); // somebody else's

        $this->post('/assets', ['name' => 'Home', 'kind' => 'home', 'value' => 1])->assertSessionHasErrors('name');
        $this->post('/assets', ['name' => 'Car', 'kind' => 'vehicle', 'value' => 1])->assertSessionHasNoErrors();
    }

    public function test_changing_the_value_moves_valued_on_and_a_rename_does_not(): void
    {
        $asset = Asset::factory()->for($this->user)->create([
            'name' => 'Home', 'kind' => 'home', 'value' => 300000, 'valued_on' => '2024-01-15',
        ]);

        $this->put("/assets/{$asset->id}", ['name' => 'House', 'kind' => 'home', 'value' => '300000']);
        $this->assertSame('2024-01-15', $asset->fresh()->valued_on->toDateString());

        $this->put("/assets/{$asset->id}", ['name' => 'House', 'kind' => 'home', 'value' => '350000']);
        $this->assertSame(today()->toDateString(), $asset->fresh()->valued_on->toDateString());
    }

    public function test_valued_on_cannot_be_posted(): void
    {
        $this->post('/assets', ['name' => 'Car', 'kind' => 'vehicle', 'value' => 9000, 'valued_on' => '2001-01-01']);

        $this->assertSame(today()->toDateString(), Asset::query()->sole()->valued_on->toDateString());
    }

    public function test_another_users_asset_is_not_found(): void
    {
        $theirs = Asset::factory()->create();

        $this->put("/assets/{$theirs->id}", ['name' => 'Mine', 'kind' => 'home', 'value' => 1])->assertNotFound();
        $this->delete("/assets/{$theirs->id}")->assertNotFound();
        $this->assertModelExists($theirs);
    }

    public function test_removing_an_asset_leaves_its_loan_standing(): void
    {
        $home = Asset::factory()->for($this->user)->create();
        $mortgage = DebtAccount::factory()->for($this->user)->create(['asset_id' => $home->id]);

        $this->delete("/assets/{$home->id}")->assertRedirect('/assets');

        $this->assertModelMissing($home);
        $this->assertNull($mortgage->fresh()->asset_id);
    }

    public function test_removing_a_loan_leaves_its_asset(): void
    {
        $home = Asset::factory()->for($this->user)->create();
        $mortgage = DebtAccount::factory()->for($this->user)->create(['asset_id' => $home->id]);

        $this->delete(route('debts.destroy', $mortgage));

        $this->assertModelExists($home);
    }

    public function test_the_debt_modal_can_create_the_asset_in_the_same_save(): void
    {
        $this->post(route('debts.store'), $this->debt([
            'asset_id' => 'new', 'asset_name' => 'Home', 'asset_kind' => 'home', 'asset_value' => '425,000',
        ]))->assertRedirect(route('debt-advisor.debts'));

        $home = Asset::query()->sole();
        $this->assertSame('Home', $home->name);
        $this->assertSame('425000.00', $home->value);
        $this->assertSame($home->id, DebtAccount::query()->sole()->asset_id);
    }

    public function test_a_refused_debt_leaves_no_asset_behind(): void
    {
        $this->post(route('debts.store'), $this->debt([
            'minimum_payment' => '', // refused
            'asset_id' => 'new', 'asset_name' => 'Home', 'asset_kind' => 'home', 'asset_value' => '425000',
        ]))->assertSessionHasErrors('minimum_payment');

        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, DebtAccount::query()->count());
    }

    public function test_a_new_asset_is_checked_by_the_assets_own_rules(): void
    {
        Asset::factory()->for($this->user)->create(['name' => 'Home']);

        $this->post(route('debts.store'), $this->debt(['asset_id' => 'new', 'asset_name' => 'Home', 'asset_kind' => 'home']))
            ->assertSessionHasErrors(['asset_name', 'asset_value']);

        $this->assertSame(0, DebtAccount::query()->count());
    }

    public function test_two_loans_may_name_one_asset_but_not_somebody_elses(): void
    {
        $home = Asset::factory()->for($this->user)->create();
        $theirs = Asset::factory()->create();

        $this->post(route('debts.store'), $this->debt(['name' => 'Mortgage', 'asset_id' => $home->id]))->assertSessionHasNoErrors();
        $this->post(route('debts.store'), $this->debt(['name' => 'HELOC', 'asset_id' => $home->id]))->assertSessionHasNoErrors();
        $this->post(route('debts.store'), $this->debt(['name' => 'Theirs', 'asset_id' => $theirs->id]))->assertSessionHasErrors('asset_id');

        $this->assertSame(2, $home->debts()->count());
    }

    public function test_the_debts_tab_names_what_a_loan_pays_for_and_the_closeout_says_it_stays(): void
    {
        $home = Asset::factory()->for($this->user)->create(['name' => 'Home', 'value' => 400000]);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Mortgage', 'asset_id' => $home->id]);

        $this->get(route('debt-advisor.debts'))->assertOk()
            ->assertSee('Pays for')
            ->assertSee('data-debt-asset-note="Home ($400,000) stays in your net worth.', false);
    }

    public function test_paying_off_the_loan_leaves_the_asset_in_net_worth(): void
    {
        $home = Asset::factory()->for($this->user)->create(['value' => 400000]);
        $mortgage = DebtAccount::factory()->for($this->user)->create(['balance' => 250000, 'asset_id' => $home->id]);

        $before = $this->netWorth();
        $this->assertEqualsWithDelta(150000, $before['net_worth'], 0.001);

        $this->post(route('debts.close', $mortgage), ['amount' => 250000, 'already_paid' => 1])->assertSessionHasNoErrors();

        $after = $this->netWorth();
        $this->assertEqualsWithDelta(400000, $after['asset_total'], 0.001);
        $this->assertEqualsWithDelta(400000, $after['net_worth'], 0.001);
        $this->assertSame($home->id, $mortgage->fresh()->asset_id);
    }

    public function test_the_reader_can_keep_property_out_of_net_worth(): void
    {
        Asset::factory()->for($this->user)->create(['value' => 400000]);
        DebtAccount::factory()->for($this->user)->create(['balance' => 250000]);

        $this->excludeProperty();

        $worth = $this->netWorth();
        $this->assertNull($worth['asset_total']);
        $this->assertTrue($worth['has_assets']);
        $this->assertEqualsWithDelta(-250000, $worth['net_worth'], 0.001);
    }

    public function test_glance_reports_the_assets_term(): void
    {
        Asset::factory()->for($this->user)->create(['value' => 1234.5]);

        $data = app(GlanceSnapshot::class)->data();
        $this->assertSame('1234.50', $data['net_worth']['assets']);

        $this->excludeProperty();
        $this->assertNull(app(GlanceSnapshot::class)->data()['net_worth']['assets']);
    }

    public function test_the_dashboard_offers_the_switch_only_once_there_is_an_asset(): void
    {
        DashboardWidget::factory()->for($this->user)->create(['type' => 'net-worth']);
        DebtAccount::factory()->for($this->user)->create();

        $this->get('/dashboard')->assertOk()->assertDontSee('dashboard.net_worth_assets');

        Asset::factory()->for($this->user)->create();

        $this->get('/dashboard')->assertOk()->assertSee('data-view-pref="dashboard.net_worth_assets"', false);
    }

    public function test_a_ticked_asset_on_the_balance_review_is_vouched_for_today(): void
    {
        $home = Asset::factory()->for($this->user)->create(['value' => 300000, 'valued_on' => '2024-03-01']);
        $car = Asset::factory()->for($this->user)->create(['value' => 9000, 'valued_on' => '2024-03-01']);

        $this->get('/balances')->assertOk()->assertSee('What you own');

        $this->put('/balances', [
            'assets' => [
                $home->id => ['confirm' => '1', 'value' => '300,000'],
                $car->id => ['value' => '1'], // not ticked
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(today()->toDateString(), $home->fresh()->valued_on->toDateString());
        $this->assertSame('2024-03-01', $car->fresh()->valued_on->toDateString());
        $this->assertSame('9000.00', $car->fresh()->value);
    }

    public function test_an_asset_does_not_change_what_the_reader_could_pay(): void
    {
        DebtAccount::factory()->for($this->user)->create(['balance' => 5000, 'minimum_payment' => 100]);
        $debts = fn () => DebtAccount::forUser()->open()->with('category')->get();
        $today = Carbon::parse('2026-06-15');

        $without = app(PaymentCapacityService::class)->for($debts(), today: $today);
        Asset::factory()->for($this->user)->create(['value' => 900000]);
        $with = app(PaymentCapacityService::class)->for($debts(), today: $today);

        $this->assertEquals($without, $with);
    }

    /**
     * The structural half of "net worth and nothing else": every file in app/
     * that names the Asset model. Adding a reader means adding it here, which
     * is the moment to read the asset rule in docs/asset-rules.md — a home is
     * not money any capacity tier, goal or retirement figure may spend.
     */
    public function test_only_the_known_surfaces_read_assets(): void
    {
        $readers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            if (preg_match('/\bApp\\\\Models\\\\Asset\b|\bAsset::|\(Asset \$|\bAsset::class\b/', $source)
                || ($file->getPathname() === app_path('Models/Asset.php'))) {
                $readers[] = str_replace(app_path().'/', '', $file->getPathname());
            }
        }

        sort($readers);

        $this->assertSame([
            'Dashboard/Widgets/NetWorthWidget.php',
            // Whether one exists, to offer the net worth widget. Never what it is worth.
            'Guidance/Rules/SuggestNetWorthWidgetRule.php',
            'Http/Controllers/AssetController.php',
            'Http/Controllers/DebtAccountController.php',
            'Http/Controllers/DebtAdvisorController.php',
            'Models/Asset.php',
            'Models/DebtAccount.php',
            'Services/StaleFigureReview.php',
            'Support/UserDataManifest.php',
        ], $readers);
    }

    private function excludeProperty(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'dashboard.net_worth_assets', 'value' => false])
            ->assertOk();
    }

    /** @return array<string, mixed> */
    private function netWorth(): array
    {
        return app(WidgetRegistry::class)->get('net-worth')->data(new DashboardWidget);
    }

    /** @return array<string, mixed> */
    private function debt(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Mortgage',
            'balance' => '250000',
            'apr_pct' => '6.5',
            'minimum_payment' => '1600',
        ];
    }
}
