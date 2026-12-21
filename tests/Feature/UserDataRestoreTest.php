<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\RetirementPlan;
use App\Models\SocialIdentity;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserModule;
use App\Models\UserSetting;
use App\Services\UserDataExportService;
use App\Services\UserDataRestorer;
use App\Support\UserDataManifest;
use App\Support\UserDataRestoreRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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
        $this->assertEquals(15, RetirementPlan::query()->where('user_id', $to->id)->sole()->retirement_tax_rate_pct);

        $transfer = Transaction::query()->where('user_id', $to->id)->where('payee', 'Transfer out')->sole();
        $this->assertSame('Transfer in', Transaction::query()->findOrFail($transfer->transfer_id)->payee);
    }

    public function test_every_section_is_written_after_the_sections_it_points_at(): void
    {
        $order = $this->restorer()->order(UserDataManifest::sections(User::factory()->create()));

        $this->assertLessThan(array_search('transactions', $order), array_search('accounts', $order));
        $this->assertLessThan(array_search('insurance-scenarios', $order), array_search('insurance-policy-plans', $order));
        $this->assertLessThan(array_search('follow-ups', $order), array_search('debt-plans', $order));
        $this->assertNotContains('bank-connections', $order);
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
