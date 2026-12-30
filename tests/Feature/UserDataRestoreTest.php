<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\Http\Controllers\UserDataRestoreController;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Models\GivingPlanLine;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\RetirementPlan;
use App\Models\Situation;
use App\Models\SocialIdentity;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserModule;
use App\Models\UserSetting;
use App\Services\UserDataExportService;
use App\Services\UserDataRestorer;
use App\Support\RecentAuthentication;
use App\Support\UserDataManifest;
use App\Support\UserDataRestoreRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SeedsUserData;
use Tests\TestCase;

/**
 * The restore rule in docs/user-accounts.md: an export rebuilds the account it
 * came from, in an empty account, all or nothing.
 */
class UserDataRestoreTest extends TestCase
{
    use RefreshDatabase;
    use SeedsUserData;

    protected function setUp(): void
    {
        parent::setUp();

        // A bank connection's saved hook asks the attention mail whether to send.
        Mail::fake();
    }

    public function test_an_export_restored_into_a_fresh_account_exports_the_same(): void
    {
        // The whole contract in one assertion: every section, every join,
        // every kept column survives the trip, because the second export of
        // the restored account is the first one, ref for ref.
        $from = User::factory()->create();
        $this->seedEveryLink($from);
        $this->seedTheRest($from);
        $file = $this->export($from);

        foreach ($file['data'] as $section => $rows) {
            $this->assertNotEmpty($rows, "Seed {$section}, or the round trip does not cover it.");
        }

        $to = User::factory()->create();
        $this->restorer()->restore($to, $this->read($file));
        $again = $this->export($to);

        $skipped = array_keys(UserDataRestorer::SKIPPED);
        $this->assertSame(
            array_diff_key($file['data'], array_flip($skipped)),
            array_diff_key($again['data'], array_flip($skipped)),
        );
    }

    public function test_the_day_a_starting_balance_was_stated_for_survives_the_trip(): void
    {
        // Not the start, which importing older rows has moved back.
        $from = User::factory()->create();
        Account::factory()->for($from)->create(['name' => 'Checking', 'started_on' => '2024-01-14', 'balance_as_of' => '2026-12-27', 'starting_balance' => 1050]);
        $row = Transaction::factory()->for($from)->for(Account::query()->sole())->create(['date' => '2024-01-15', 'amount' => -50]);
        $row->forceFill(['in_opening' => true])->save();
        $file = $this->export($from);

        $to = User::factory()->create();
        $this->restorer()->restore($to, $this->read($file));

        $ledger = Account::query()->where('user_id', $to->id)->sole();
        $this->assertSame('2026-12-27', $ledger->balance_as_of->toDateString());
        $this->assertSame('2024-01-14', $ledger->started_on->toDateString());
        // And so does each row's part in it.
        $ledger->transactions()->sole()->delete();
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());

        // A file from before the column: the start is the only day there is.
        unset($file['data']['accounts'][0]['balance_as_of'], $file['data']['transactions'][0]['in_opening']);
        $old = User::factory()->create();
        $this->restorer()->restore($old, $this->read($file));
        $this->assertSame('2024-01-14', Account::query()->where('user_id', $old->id)->sole()->balanceStatedOn()->toDateString());
    }

    public function test_the_sections_a_restore_skips_are_left_out_and_the_preview_says_why(): void
    {
        $from = User::factory()->create();
        $this->seedEveryLink($from);
        $this->seedTheRest($from);
        $file = $this->read($this->export($from));
        $to = User::factory()->create();

        $preview = $this->restorer()->preview($to, $file);
        $this->assertSame(['profile', 'linked-sign-in-methods', 'bank-connections', 'bank-accounts', 'bank-transactions', 'bank-consents'], array_keys($preview['skipped']));
        $this->assertSame(1, $preview['held']);
        $this->assertArrayNotHasKey('bank-connections', $preview['restoring']);
        $this->assertNull($preview['blocked']);

        $this->restorer()->restore($to, $file);

        $again = $this->export($to)['data'];
        foreach (['linked-sign-in-methods', 'bank-connections', 'bank-accounts', 'bank-transactions', 'bank-consents'] as $section) {
            $this->assertSame([], $again[$section], "{$section} was restored");
        }
    }

    public function test_the_profile_is_never_taken_from_the_file(): void
    {
        // A file is something a person can edit. Nothing in it may make an
        // account an administrator, change its address or set its 2FA.
        $file = $this->minimalFile();
        $file['data']['profile'] = [[
            'ref' => 'profile-1', 'name' => 'Mallory', 'email' => 'mallory@example.com',
            'is_admin' => true, 'two_factor_secret' => 'x', 'two_factor_confirmed_at' => '2026-01-01T00:00:00Z',
        ]];
        $file['data']['linked-sign-in-methods'] = [['ref' => 'sign-in-1', 'provider' => 'google', 'email' => 'mallory@example.com', 'name' => 'M']];
        $to = User::factory()->create(['name' => 'Alex', 'email' => 'alex@example.com']);

        $this->restorer()->restore($to, $file);

        $to->refresh();
        $this->assertSame('Alex', $to->name);
        $this->assertSame('alex@example.com', $to->email);
        $this->assertFalse((bool) $to->is_admin);
        $this->assertNull($to->two_factor_secret);
        $this->assertNull($to->two_factor_confirmed_at);
        $this->assertSame(0, SocialIdentity::query()->count());
        $this->assertSame(1, Category::query()->where('user_id', $to->id)->count());
    }

    public function test_an_account_that_holds_records_is_refused(): void
    {
        $to = User::factory()->create();
        Category::factory()->create(['user_id' => $to->id, 'name' => 'Already here']);

        $this->assertStringContainsString('already holds categories', $this->restorer()->blockedBecause($to));

        $this->expectException(UserDataRestoreRefused::class);
        $this->restorer()->restore($to, $this->minimalFile());
    }

    public function test_what_a_new_account_gains_on_its_own_is_replaced_rather_than_blocking(): void
    {
        // A settings row, the default dashboard and a turned-on tool arrive
        // before anyone has entered anything; they are no reason to refuse.
        $to = User::factory()->coreOnly()->create();
        (new UserSetting)->forceFill(['user_id' => $to->id, 'theme' => 'light'])->save();
        DashboardWidget::factory()->create(['user_id' => $to->id, 'type' => 'net-worth']);
        (new UserModule)->forceFill(['user_id' => $to->id, 'module' => 'health-insurance', 'enabled_at' => now()])->save();
        $this->assertNull($this->restorer()->blockedBecause($to));

        $file = $this->minimalFile();
        $file['data']['settings'] = [['ref' => 'settings-1', 'theme' => 'dark']];
        $this->restorer()->restore($to, $file);

        $this->assertSame('dark', UserSetting::query()->where('user_id', $to->id)->sole()->theme->value);
        $this->assertSame(0, DashboardWidget::query()->where('user_id', $to->id)->count());
        $this->assertSame(0, UserModule::query()->where('user_id', $to->id)->count());
    }

    public function test_a_declined_question_does_not_block_a_restore(): void
    {
        // The real press, since the bug was what it leaves behind.
        $to = $this->signIn();
        $this->post('/situation/decline', ['facts' => ['birth_date']])->assertSessionHasNoErrors();
        $this->assertSame(1, Situation::query()->where('user_id', $to->id)->count());

        $this->assertNull($this->restorer()->blockedBecause($to));
        $this->get('/settings/data')->assertOk()->assertSee('Upload and review');
    }

    public function test_the_files_situation_replaces_the_answers_already_given(): void
    {
        $to = User::factory()->create();
        Situation::factory()->create(['user_id' => $to->id, 'has_partner' => false, 'child_birth_years' => [2019], 'declined' => ['employment']]);

        $file = $this->minimalFile();
        $file['data']['situation'] = [['ref' => 'situation-1', 'has_partner' => true]];

        Storage::fake();
        $this->signIn($to);
        RecentAuthentication::stamp();
        $this->post('/settings/data/restore', ['file' => $this->upload($file)]);
        $this->get('/settings/data/restore')->assertOk()
            ->assertSee("replaced by the file's, and so are your answers under Your situation.", false);
        $this->post('/settings/data/restore/confirm')->assertSessionHasNoErrors();

        $situation = Situation::query()->where('user_id', $to->id)->sole();
        $this->assertTrue($situation->has_partner);
        $this->assertNull($situation->child_birth_years);
        $this->assertNull($situation->declined);
    }

    public function test_a_file_without_a_situation_leaves_the_answers_already_given(): void
    {
        $to = User::factory()->create();
        Situation::factory()->create(['user_id' => $to->id, 'child_birth_years' => [2019]]);

        $this->restorer()->restore($to, $this->minimalFile());

        $this->assertSame([2019], Situation::query()->where('user_id', $to->id)->sole()->child_birth_years);
    }

    public function test_only_a_live_bank_connection_blocks_a_restore(): void
    {
        $to = User::factory()->create();
        $connection = new BankConnection(['provider' => 'fake']);
        $connection->credentials = ['token' => 'secret'];
        $connection->forceFill(['user_id' => $to->id])->save();
        $remote = RemoteAccount::query()->forceCreate([
            'user_id' => $to->id, 'bank_connection_id' => $connection->id, 'external_id' => 'ACT-1', 'name' => 'Checking',
        ]);
        RemoteTransaction::query()->forceCreate([
            'user_id' => $to->id, 'remote_account_id' => $remote->id, 'external_id' => 'T-1', 'posted_on' => '2026-11-04',
            'amount' => -9.99, 'payee' => 'Streaming Co', 'state' => 'written',
        ]);
        (new BankConsent)->forceFill([
            'user_id' => $to->id, 'bank_connection_id' => $connection->id, 'provider' => 'fake', 'version' => 1,
            'text_hash' => str_repeat('c', 64), 'accepted_at' => '2026-11-01 08:00:00',
        ])->save();
        $this->assertStringContainsString('already holds bank connections', $this->restorer()->blockedBecause($to));

        app(BankConnector::class)->disconnect($connection);
        $this->assertNull($this->restorer()->blockedBecause($to));

        $this->restorer()->restore($to, $this->minimalFile());
        $this->assertSame(1, Category::query()->where('user_id', $to->id)->count());
        // The record of what was agreed to is not a restore's to remove.
        $this->assertNotNull(BankConsent::query()->where('user_id', $to->id)->sole()->withdrawn_at);
    }

    public function test_a_file_from_a_newer_format_is_refused(): void
    {
        $file = $this->minimalFile();
        $file['format_version'] = UserDataExportService::FORMAT_VERSION + 1;

        $this->expectExceptionMessage('newer version of Finuoso');
        $this->restorer()->read(json_encode($file));
    }

    public function test_something_that_is_not_an_export_is_refused(): void
    {
        foreach (['PK'."\x03\x04".'zip bytes', '{"format":"something-else","format_version":1,"data":{}}', '[]'] as $contents) {
            try {
                $this->restorer()->read($contents);
                $this->fail('Read a file that is not an export.');
            } catch (UserDataRestoreRefused $e) {
                $this->assertStringContainsString('not a Finuoso export', $e->getMessage());
            }
        }
    }

    public function test_a_ref_the_file_does_not_hold_refuses_the_whole_restore(): void
    {
        $file = $this->minimalFile();
        $file['data']['budgets'] = [['ref' => 'budget-1', 'category' => 'category-9', 'year' => 2026, 'amount' => '10.00', 'note' => null]];
        $to = User::factory()->create();

        try {
            $this->restorer()->restore($to, $file);
            $this->fail('Restored a budget pointing at a category the file does not hold.');
        } catch (UserDataRestoreRefused $e) {
            $this->assertStringContainsString('category-9', $e->getMessage());
        }

        $this->assertSame(0, Category::query()->where('user_id', $to->id)->count());
    }

    public function test_a_value_this_version_cannot_read_refuses_before_anything_is_written(): void
    {
        $file = $this->minimalFile();
        $file['data']['categories'][0]['cash_flow'] = 'sideways';
        $to = User::factory()->create();

        $this->expectExceptionMessage('category-1');

        try {
            $this->restorer()->preview($to, $file);
        } finally {
            $this->assertSame(0, Category::query()->count());
        }
    }

    public function test_a_missing_section_or_field_reads_as_the_default(): void
    {
        // What an older export looks like: a section added since is absent, a
        // column added since is absent from its rows. Both restore as the
        // migration that added them left every existing row.
        $from = User::factory()->create();
        $this->seedEveryLink($from);
        $this->seedTheRest($from);
        $file = $this->read($this->export($from));
        unset($file['data']['prompt-history']);
        unset($file['data']['retirement-plan'][0]['retirement_tax_rate_pct']);
        $to = User::factory()->create();

        $this->restorer()->restore($to, $file);

        // 15 is what 2026_12_15_000002_add_retirement_tax_columns gave every
        // plan that existed when it ran. The seeded plan carries another rate.
        $this->assertNotEquals(15, RetirementPlan::query()->where('user_id', $from->id)->sole()->retirement_tax_rate_pct);
        $this->assertEquals(15, RetirementPlan::query()->where('user_id', $to->id)->sole()->retirement_tax_rate_pct);
        $this->assertSame([], $this->export($to)['data']['prompt-history']);
    }

    public function test_what_this_version_does_not_know_is_left_out_and_named(): void
    {
        $file = $this->minimalFile();
        $file['data']['crystal-balls'] = [['ref' => 'ball-1']];
        $file['data']['tools'] = [['ref' => 'tool-1', 'module' => 'astrology', 'enabled_at' => null]];
        $file['data']['dashboard-widgets'] = [['ref' => 'widget-1', 'type' => 'horoscope', 'sort_order' => 0, 'settings' => null]];
        $to = User::factory()->create();

        $preview = $this->restorer()->preview($to, $file);
        $this->assertSame(['crystal-balls'], $preview['unknown']);
        $this->assertContains('The astrology tool is left out: this version of Finuoso does not have it.', $preview['notes']);
        $this->assertContains('One dashboard card is left out: this version of Finuoso does not have that kind.', $preview['notes']);

        $this->restorer()->restore($to, $file);
        $this->assertSame(0, UserModule::query()->count());
        $this->assertSame(0, DashboardWidget::query()->count());
    }

    public function test_the_row_quota_refuses_a_file_too_big_for_the_account(): void
    {
        $to = User::factory()->coreOnly()->create();
        config(['finuoso.limits.rows' => ['default' => 1]]);
        $file = $this->minimalFile();
        $file['data']['categories'][] = ['ref' => 'category-2', 'name' => 'Rent', 'group_name' => null, 'cash_flow' => 1, 'show_as' => 1, 'sort_order' => 1];

        $this->expectExceptionMessage('limit of 1');

        try {
            $this->restorer()->restore($to, $file);
        } finally {
            $this->assertSame(0, Category::query()->count());
        }
    }

    public function test_an_imported_rows_fingerprint_survives_and_a_manual_rows_is_worked_out_again(): void
    {
        $from = User::factory()->create();
        $this->seedEveryLink($from);
        $this->seedTheRest($from);
        $to = User::factory()->create();

        $this->restorer()->restore($to, $this->read($this->export($from)));

        $rows = Transaction::query()->where('user_id', $to->id)->get()->keyBy('payee');
        $this->assertSame(str_repeat('b', 64), $rows['Renamed after import']->fingerprint);
        $this->assertSame(
            Transaction::fingerprintFor($rows['Split parent']->date->toDateString(), (float) $rows['Split parent']->amount, 'Split parent'),
            $rows['Split parent']->fingerprint,
        );
    }

    public function test_an_export_in_v0_3_3s_shape_still_restores(): void
    {
        // Frozen, never regenerated: the oldest version-1 export there is.
        // It lacks every section and field added since (tools, assets,
        // giving, prompt history, bank consents; a goal's category, a debt's
        // asset, the retirement tax rate…), which is what keeps every file a
        // person has downloaded restorable. If this fails, the change that
        // broke it needs a FORMAT_VERSION bump and a shim, not a new fixture.
        $to = User::factory()->create();
        $file = $this->restorer()->read(file_get_contents(base_path('tests/Fixtures/user-data-export-v1.json')));

        $counts = $this->restorer()->restore($to, $file);

        $this->assertSame(4, $counts['transactions']);
        $this->assertSame(1, $counts['categories']);
        $this->assertSame(3, $counts['debt-plan-actions']);
        $this->assertArrayNotHasKey('giving-causes', $counts);
        $this->assertSame(2, $counts['tools'], 'Both insurance tools, as every account had then.');
        $this->assertEquals(15, RetirementPlan::query()->where('user_id', $to->id)->sole()->retirement_tax_rate_pct);

        $transfer = Transaction::query()->where('user_id', $to->id)->where('payee', 'Transfer out')->sole();
        $this->assertSame('Transfer in', Transaction::query()->findOrFail($transfer->transfer_id)->payee);
    }

    public function test_a_version_1_giving_plan_keeps_its_budget_line(): void
    {
        $to = User::factory()->create();
        $file = json_decode(file_get_contents(base_path('tests/Fixtures/user-data-export-v1.json')), true);
        $line = $file['data']['categories'][0]['ref'];
        $file['data']['giving-causes'] = [['ref' => 'giving-cause-1', 'name' => 'Community Fund', 'kind' => 'worship', 'sort_order' => 0]];
        $file['data']['giving-plans'] = [
            ['ref' => 'giving-plan-1', 'year' => 2025, 'pool_amount' => '900.00', 'pool_source' => 'fixed', 'category' => $line],
            ['ref' => 'giving-plan-2', 'year' => 2026, 'pool_amount' => '1200.00', 'pool_source' => 'budget', 'category' => $line],
        ];
        $file['data']['giving-allocations'] = array_map(fn (int $year) => [
            'ref' => "giving-allocation-{$year}", 'giving_cause' => 'giving-cause-1', 'year' => $year, 'mode' => 'amount', 'value' => '50.00', 'cadence' => 'annual',
        ], [2024, 2025, 2026]);

        $this->restorer()->restore($to, $this->restorer()->read(json_encode($file)));

        $category = Category::query()->where('user_id', $to->id)->sole()->id;
        $lines = GivingPlanLine::query()->where('user_id', $to->id)->orderBy('id')->get();
        $this->assertSame([[$category, 'rest', null], [$category, 'budget', '1200.00']],
            $lines->map(fn ($l) => [$l->category_id, $l->source->value, $l->amount])->all());
        $this->assertSame([null, $category, $category], GivingAllocation::query()->where('user_id', $to->id)->orderBy('year')->pluck('category_id')->all());
        $this->assertSame('charity', GivingCause::query()->where('user_id', $to->id)->sole()->kind->value);
    }

    public function test_a_file_from_before_tools_restores_with_the_two_every_account_then_was_given(): void
    {
        // 2026_11_28_000002 gave every existing account both insurance tools;
        // a file from then gets the same, not the nothing a new account has.
        $file = $this->minimalFile();
        unset($file['data']['tools']);
        $to = User::factory()->coreOnly()->create();

        $this->restorer()->restore($to, $this->read($file));

        $this->assertEqualsCanonicalizing(
            ['life-insurance', 'health-insurance'],
            UserModule::query()->where('user_id', $to->id)->pluck('module')->all(),
        );
    }

    public function test_a_file_from_before_0_4_2_reads_zero_tax_rates_as_never_answered(): void
    {
        // As 2026_12_15_000004 did to the comparisons that existed then. A
        // later file's 0 and 0 is an answer, and is kept.
        foreach (['0.4.1' => null, '0.4.2' => '0.00'] as $version => $expected) {
            $file = $this->minimalFile();
            $file['version'] = $version;
            $file['data']['health-comparisons'] = [[
                'ref' => 'health-comparison-1', 'name' => 'Open enrollment', 'plan_year' => 2026,
                'federal_rate_pct' => '0.00', 'state_rate_pct' => '0.00', 'fica_applies' => true, 'pay_periods' => 26,
            ]];
            $to = User::factory()->create();

            $this->restorer()->restore($to, $this->read($file));

            $raw = DB::table('health_comparisons')->where('user_id', $to->id)->sole();
            $this->assertEquals($expected, $raw->federal_rate_pct, "a file from {$version}");
            $this->assertEquals($expected, $raw->state_rate_pct, "a file from {$version}");
        }
    }

    public function test_every_section_is_written_after_the_sections_it_points_at(): void
    {
        $order = $this->restorer()->order(UserDataManifest::sections(User::factory()->create()));

        $this->assertLessThan(array_search('transactions', $order), array_search('accounts', $order));
        $this->assertLessThan(array_search('insurance-scenarios', $order), array_search('insurance-policy-plans', $order));
        $this->assertLessThan(array_search('follow-ups', $order), array_search('debt-plans', $order));
        $this->assertNotContains('bank-connections', $order);
    }

    public function test_the_page_offers_a_restore_only_to_an_empty_account(): void
    {
        $user = $this->signIn();
        $this->get('/settings/data')->assertOk()->assertSee('Upload and review');

        Category::factory()->create(['user_id' => $user->id]);
        $this->get('/settings/data')->assertOk()
            ->assertDontSee('Upload and review')
            ->assertSee('A restore only goes into an empty account');
    }

    public function test_upload_review_and_confirm_rebuild_the_account(): void
    {
        Storage::fake();
        $user = $this->signIn();
        RecentAuthentication::stamp();

        $file = $this->minimalFile();
        $file['data']['settings'] = [['ref' => 'settings-1', 'landing_page' => 'budget']];

        $this->post('/settings/data/restore', ['file' => $this->upload($file)])
            ->assertRedirect(route('settings.data.restore'));
        Storage::assertExists(UserDataRestoreController::parked($user));
        $this->assertSame(0, Category::query()->count(), 'An upload writes nothing.');

        $this->get('/settings/data/restore')->assertOk()
            ->assertSee('Restore 2 records')
            ->assertSee('Categories')
            ->assertDontSee('so are your answers under Your situation')
            ->assertSee('exported on December 1, 2026', false);

        // Straight to the landing page the file chose: through `/`, a second
        // redirect, the toast's flash would be spent before anything showed it.
        $this->post('/settings/data/restore/confirm')
            ->assertRedirect(route('budget.index'))
            ->assertSessionHas('status', 'Restored 2 records from your export.');
        $this->assertSame('Groceries', Category::query()->where('user_id', $user->id)->sole()->name);
        Storage::assertMissing(UserDataRestoreController::parked($user));
    }

    public function test_a_second_press_of_restore_says_the_first_one_worked(): void
    {
        Storage::fake();
        $user = $this->signIn();
        RecentAuthentication::stamp();
        $this->post('/settings/data/restore', ['file' => $this->upload($this->minimalFile())]);
        $this->post('/settings/data/restore/confirm')->assertSessionHasNoErrors();

        // Once the first has tidied its upload away, and again before it has.
        foreach ([false, true] as $parked) {
            if ($parked) {
                Storage::put(UserDataRestoreController::parked($user), json_encode($this->minimalFile()));
            }

            $this->post('/settings/data/restore/confirm')
                ->assertRedirect(route('settings.data'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', fn (string $status) => str_contains($status, 'the first one worked'));
            Storage::assertMissing(UserDataRestoreController::parked($user));
        }

        $this->assertSame(1, Category::query()->where('user_id', $user->id)->count());
    }

    public function test_an_account_filled_while_the_restore_was_being_built_is_refused(): void
    {
        // What two overlapping presses look like from the second one: empty when
        // it looked, full by the time it holds the lock. Goals have no unique
        // key, so nothing in the database would refuse the copy.
        $file = $this->minimalFile();
        $file['data'] = ['savings-goals' => [['ref' => 'goal-1', 'name' => 'Trip', 'target_amount' => '500.00', 'current_amount' => '0.00', 'started_on' => '2026-01-01']]];
        $to = User::factory()->create();
        $raced = false;
        DB::beforeStartingTransaction(function () use (&$raced, $to, $file) {
            if (! $raced) {
                $raced = true;
                $this->restorer()->restore($to, $file);
            }
        });

        try {
            $this->restorer()->restore($to, $file);
            $this->fail('Restored twice into one account.');
        } catch (UserDataRestoreRefused $e) {
            $this->assertStringContainsString('only goes into an empty account', $e->getMessage());
        }

        $this->assertSame(1, DB::table('savings_goals')->where('user_id', $to->id)->count());
    }

    public function test_the_account_is_locked_first_and_built_rows_get_their_real_keys(): void
    {
        // The ledger is built before the transaction, with stand-in ids for the
        // account and category it points at (SQLite has one writer, and building
        // thousands of rows inside it kept every other page from saving).
        $file = $this->minimalFile();
        $file['data']['accounts'] = [['ref' => 'account-1', 'name' => 'Checking', 'type' => 0, 'starting_balance' => '0.00', 'started_on' => '2026-01-01', 'active' => true, 'show_in_menu' => true]];
        $file['data']['transactions'] = [['ref' => 'transaction-1', 'account' => 'account-1', 'category' => 'category-1', 'date' => '2026-01-02', 'payee' => 'Shop', 'amount' => '-5.00', 'status' => 2, 'source' => 0]];
        $to = User::factory()->create();
        Category::factory()->count(3)->create(['user_id' => User::factory()->create()->id]); // so no stand-in is right by luck
        $outside = DB::transactionLevel();
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            $seen[] = [DB::transactionLevel(), $query->sql];
        });

        $this->restorer()->restore($to, $file);

        $first = collect($seen)->first(fn (array $q) => $q[0] > $outside);
        $this->assertStringContainsString('update "users"', str_replace('`', '"', $first[1]), 'The account is locked before anything else is read or written.');
        $row = Transaction::query()->where('user_id', $to->id)->sole();
        $this->assertSame(Category::query()->where('user_id', $to->id)->value('id'), $row->category_id);
        $this->assertSame(DB::table('accounts')->where('user_id', $to->id)->value('id'), $row->account_id);
    }

    public function test_a_damaged_date_or_version_does_not_break_the_review(): void
    {
        Storage::fake();
        $this->signIn();
        RecentAuthentication::stamp();

        foreach ([['not a date', '0.4.0'], [['x'], ['y']], ['2026-13-45T99:00', 'latest']] as [$exported, $version]) {
            $this->post('/settings/data/restore', ['file' => $this->upload(['exported_at' => $exported, 'version' => $version] + $this->minimalFile())])
                ->assertRedirect(route('settings.data.restore'));

            $this->get('/settings/data/restore')->assertOk()
                ->assertSee('This file was exported')
                ->assertDontSee('exported on');
        }
    }

    public function test_a_record_named_by_number_inside_json_is_refused(): void
    {
        $file = $this->minimalFile();
        $file['data']['dashboard-widgets'] = [['ref' => 'widget-1', 'type' => 'account-spotlight', 'sort_order' => 1, 'settings' => ['account_id' => 7]]];

        $this->expectException(UserDataRestoreRefused::class);
        $this->expectExceptionMessage('named by number');
        $this->restorer()->preview(User::factory()->create(), $file);
    }

    #[DataProvider('outOfRange')]
    public function test_a_figure_no_form_would_take_is_refused(string $section, array $row, string $named): void
    {
        $file = $this->minimalFile();
        $file['data'][$section] = [['ref' => 'edited-1'] + $row];
        $to = User::factory()->create();

        foreach (['preview', 'restore'] as $step) {
            try {
                $this->restorer()->{$step}($to, $file);
                $this->fail("The {$step} took a {$named} no form would.");
            } catch (UserDataRestoreRefused $e) {
                $this->assertStringContainsString("edited-1 in this file's", $e->getMessage());
                $this->assertStringContainsString($named, $e->getMessage());
            }
        }
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function outOfRange(): array
    {
        return [
            'a budget year' => ['budgets', ['category' => 'category-1', 'year' => 20260, 'amount' => '1.00'], 'year'],
            'a tracked month' => ['tracking-entries', ['category' => 'category-1', 'year' => 2026, 'month' => 13, 'amount' => '1.00'], 'month'],
            'an age' => ['retirement-plan', ['birth_date' => '1980-01-01', 'target_retirement_age' => 65, 'life_expectancy' => 9000], 'life expectancy'],
            'a rate' => ['debts', ['name' => 'Card', 'balance' => '1.00', 'apr_pct' => '900', 'minimum_payment' => '1.00'], 'apr'],
            'a horizon' => ['insurance-scenarios', ['name' => 'Us', 'start_year' => 1900, 'end_year' => 2100], 'end year'],
            'a child' => ['situation', ['child_birth_years' => [2015, 99999]], 'child birth years'],
        ];
    }

    public function test_a_file_that_is_not_an_export_is_turned_away_at_the_upload(): void
    {
        Storage::fake();
        $user = $this->signIn();
        RecentAuthentication::stamp();

        $this->from('/settings/data')
            ->post('/settings/data/restore', ['file' => UploadedFile::fake()->createWithContent('budget.csv', "Date,Amount\n")])
            ->assertRedirect('/settings/data')
            ->assertSessionHasErrors(['restore' => 'That file is not a Finuoso export. Choose the JSON file from Settings → Your data, not the spreadsheets.']);
        Storage::assertMissing(UserDataRestoreController::parked($user));
    }

    public function test_cancelling_the_review_forgets_the_upload(): void
    {
        Storage::fake();
        $user = $this->signIn();
        RecentAuthentication::stamp();
        $this->post('/settings/data/restore', ['file' => $this->upload($this->minimalFile())]);

        $this->delete('/settings/data/restore')->assertRedirect(route('settings.data'));

        Storage::assertMissing(UserDataRestoreController::parked($user));
        $this->assertSame(0, Category::query()->count());
    }

    public function test_a_restore_needs_a_recently_proved_factor(): void
    {
        // A restore writes a whole financial history into the account, so a
        // stolen idle session must not be able to do it, any more than export.
        Storage::fake();
        $user = $this->signIn();
        $user->forceFill(['password' => bcrypt('secret-password')])->save();

        $this->post('/settings/data/restore', ['file' => $this->upload($this->minimalFile())])
            ->assertRedirect(route('password.confirm'));
        $this->post('/settings/data/restore/confirm')->assertRedirect(route('password.confirm'));
        Storage::assertMissing(UserDataRestoreController::parked($user));
    }

    public function test_the_first_run_setup_mentions_the_restore_quietly(): void
    {
        $this->signIn();

        $this->get('/budget/setup')->assertOk()
            ->assertSee('Moving here from another Finuoso?')
            ->assertSee(route('settings.data').'#restore', false);
    }

    public function test_the_command_restores_and_its_dry_run_writes_nothing(): void
    {
        $user = User::factory()->create(['email' => 'moving@example.com']);
        $path = tempnam(sys_get_temp_dir(), 'restore-');
        file_put_contents($path, json_encode($this->minimalFile()));

        $this->artisan('finuoso:restore-user', ['email' => 'moving@example.com', 'file' => $path, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->assertSuccessful();
        $this->assertSame(0, Category::query()->count());

        $this->artisan('finuoso:restore-user', ['email' => 'moving@example.com', 'file' => $path])
            ->expectsOutputToContain('Restored 1 record into moving@example.com.')
            ->assertSuccessful();
        $this->assertSame(1, Category::query()->where('user_id', $user->id)->count());

        // Not empty any more, so a second run is refused.
        $this->artisan('finuoso:restore-user', ['email' => 'moving@example.com', 'file' => $path])
            ->expectsOutputToContain('A restore only goes into an empty account')
            ->assertFailed();

        unlink($path);
    }

    private function upload(array $file): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('finuoso-data-2026-12-01.json', json_encode($file));
    }

    private function restorer(): UserDataRestorer
    {
        return app(UserDataRestorer::class);
    }

    /**
     * Through `read()`, as the upload and the command do, so every test
     * restores what the envelope check passed.
     */
    private function read(array $file): array
    {
        return $this->restorer()->read(json_encode($file));
    }

    /**
     * The smallest export a restore accepts: one category.
     */
    private function minimalFile(): array
    {
        return $this->read([
            'format' => 'finuoso-export',
            'format_version' => 1,
            'exported_at' => '2026-12-01T00:00:00+00:00',
            'application' => 'Finuoso',
            'version' => '0.4.3',
            'data' => [
                // Present, if empty, as in every export since tools shipped:
                // a file without it reads as one from before 0.4.0.
                'tools' => [],
                'categories' => [['ref' => 'category-1', 'name' => 'Groceries', 'group_name' => 'Living', 'cash_flow' => 1, 'show_as' => 1, 'sort_order' => 0]],
            ],
        ]);
    }

    private function export(User $user): array
    {
        $response = app(UserDataExportService::class)->json($user);
        ob_start();
        $response->sendContent();

        return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    }
}
