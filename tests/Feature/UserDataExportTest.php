<?php

namespace Tests\Feature;

use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\DismissedSuggestion;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\EnactmentItem;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use App\Models\ImportLayout;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuranceYearOverride;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementStrategy;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Models\UserNudge;
use App\Support\RecentAuthentication;
use App\Support\UserDataManifest;
use App\Support\UserDataSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UserDataExportTest extends TestCase
{
    use RefreshDatabase;

    private function signedInRecently(): User
    {
        $user = $this->signIn();
        RecentAuthentication::stamp();

        return $user;
    }

    private function seedRecords(User $user): array
    {
        $category = Category::factory()->create(['user_id' => $user->id, 'name' => 'Groceries']);
        $account = Account::factory()->create(['user_id' => $user->id, 'name' => 'Everyday']);
        $transaction = Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'category_id' => $category->id,
            'payee' => 'Corner Shop',
            'amount' => -12.34,
        ]);
        $goal = SavingsGoal::factory()->create(['user_id' => $user->id, 'name' => 'New roof']);
        $budget = Budget::factory()->create(['user_id' => $user->id, 'category_id' => $category->id]);

        return compact('category', 'account', 'transaction', 'goal', 'budget');
    }

    public function test_the_manifest_covers_every_table_that_carries_a_user_id(): void
    {
        // The failure this exists for is one-directional and silent: a feature
        // added next year gets its own table, nobody remembers this file, and
        // that table simply never appears in anyone's export. Nothing else in
        // the app would notice.
        $user = $this->signIn();

        $exported = collect(UserDataManifest::queries($user))
            ->map(fn ($query) => $query->getModel()->getTable())
            ->values()
            ->all();

        $missing = [];

        foreach ((new \DirectoryIterator(app_path('Models'))) as $file) {
            if ($file->isDot() || $file->getExtension() !== 'php') {
                continue;
            }

            $class = 'App\\Models\\'.$file->getBasename('.php');
            $model = new $class;
            $table = $model->getTable();

            if (! Schema::hasColumn($table, 'user_id') || in_array($table, $exported, true)) {
                continue;
            }

            $missing[] = $table;
        }

        // Platform-level tables carry a user_id for provenance but are not the
        // user's own records: an invitation belongs to whoever accepted it (the
        // sender is nulled on delete, deliberately), and a release announcement
        // is a fact about a deploy. A pending email change is a 24-hour
        // confirmation link, a credential like a reset token, not a record.
        $notTheirs = ['invitations', 'release_announcements', 'status_snapshots', 'sessions', 'email_changes'];

        $this->assertSame([], array_values(array_diff($missing, $notTheirs)));
    }

    public function test_every_column_of_every_exported_table_is_classified(): void
    {
        // The manifest declares what each column becomes rather than reading
        // the schema, so a column added later is omitted until somebody decides
        // otherwise. This is what makes that decision unskippable, in both
        // directions: nothing unclassified, and nothing classified that the
        // table no longer has.
        $user = $this->signIn();

        foreach (UserDataManifest::sections($user) as $name => $section) {
            $schema = Schema::getColumnListing($section->table());
            $classified = $section->classified();

            $this->assertSame([], array_values(array_diff($schema, $classified)), "{$name} has columns nobody has classified");
            $this->assertSame([], array_values(array_diff($classified, $schema, UserDataSection::ALWAYS_OMITTED)), "{$name} classifies columns its table does not have");
        }
    }

    public function test_the_user_row_never_carries_a_credential_or_a_role(): void
    {
        // An export is a file that leaves the building, and one day it is a file
        // an importer reads back: is_admin in it would be privilege escalation
        // by upload.
        $user = $this->signIn();
        $fields = UserDataManifest::sections($user)['profile']->fields();

        foreach (['id', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'is_admin'] as $column) {
            $this->assertNotContains($column, $fields);
        }

        $this->assertContains('email', $fields);
    }

    public function test_no_database_id_reaches_the_export(): void
    {
        // Ids are a global counter, so one tells the reader how much the whole
        // platform holds, and they are no use to an import that has to create
        // new rows anyway. Every record here is given a distinctive id so that
        // any one of them leaking, as a key or buried in a JSON setting, is
        // visible.
        $user = $this->signedInRecently();
        $ids = $this->seedEveryLink($user);

        $payload = $this->exportJson();

        $leakedKeys = [];
        $leakedValues = [];

        $this->walk($payload['data'], function ($key, $value) use (&$leakedKeys, &$leakedValues, $ids) {
            // external_id is the bank's own number for the transaction, not
            // ours: it is the user's data, and what a future sync dedupes on.
            if (is_string($key) && $key !== 'external_id' && preg_match('/(^id$|_ids?$)/', $key)) {
                $leakedKeys[] = $key;
            }

            if (is_scalar($value) && ! is_bool($value) && in_array((string) $value, array_map('strval', $ids), true)) {
                $leakedValues[] = "{$key} = {$value}";
            }
        });

        $this->assertSame([], array_values(array_unique($leakedKeys)), 'An id-shaped key reached the export');
        $this->assertSame([], $leakedValues, 'A database id reached the export');
        $this->assertStringNotContainsString('App\\Models', json_encode($payload));
    }

    public function test_every_ref_resolves_to_a_record_in_the_same_file(): void
    {
        // Enough to rebuild the account means every join survives the trip:
        // each ref names a row that is actually in the section it should be.
        $user = $this->signedInRecently();
        $this->seedEveryLink($user);

        $data = $this->exportJson()['data'];
        $index = fn (string $section) => collect($data[$section])->keyBy('ref');

        $transactions = $index('transactions');
        $accounts = $index('accounts');
        $categories = $index('categories');
        $debts = $index('debts');

        // Plain foreign keys.
        $split = $data['transaction-splits'][0];
        $this->assertSame('Split parent', $transactions[$split['transaction']]['payee']);
        $this->assertSame('Groceries', $categories[$split['category']]['name']);
        $this->assertSame('Groceries', $categories[$data['budgets'][0]['category']]['name']);
        $this->assertSame($data['budgets'][0]['ref'], $data['budget-items'][0]['budget']);
        $this->assertSame('Groceries', $categories[$data['category-import-aliases'][0]['category']]['name']);
        $this->assertSame('Groceries', $categories[$data['category-rules'][0]['category']]['name']);
        $this->assertSame('Everyday', $accounts[$data['import-layouts'][0]['account']]['name']);
        $this->assertSame($data['debt-plans'][0]['ref'], $data['debt-plan-actions'][0]['plan']);
        $this->assertSame($data['insurance-line-items'][0]['ref'], $data['insurance-year-overrides'][0]['line_item']);
        $this->assertSame($data['insurance-policy-plans'][0]['ref'], $data['insurance-scenarios'][0]['policy_plan']);
        $this->assertSame($data['insured-people'][0]['ref'], $data['insurance-policies'][0]['insured']);
        $this->assertSame($data['retirement-strategies'][0]['ref'], $data['retirement-milestones'][0]['strategy']);

        // Transfer legs point at each other.
        $out = $transactions->firstWhere('payee', 'Transfer out');
        $in = $transactions->firstWhere('payee', 'Transfer in');
        $this->assertSame($in['ref'], $out['transfer']);
        $this->assertSame($out['ref'], $in['transfer']);

        // Ids that lived inside JSON and polymorphic pairs.
        $widgets = collect($data['dashboard-widgets'])->keyBy('type');
        $this->assertSame('Everyday', $accounts[$widgets['account-spotlight']['settings']['account']]['name']);
        $this->assertSame('Groceries', $categories[$widgets['category-spotlight']['settings']['category']]['name']);

        $debt = $debts->firstWhere('name', 'Visa');
        $this->assertSame('Everyday', $accounts[$debt['account']]['name']);
        $this->assertSame('Everyday', $accounts[$debt['charge_derivation']['account']]['name']);
        $this->assertSame([$debt['ref']], $data['savings-goals'][0]['target_derivation']['params']['debts']);

        $actions = collect($data['debt-plan-actions'])->keyBy('type');
        $this->assertSame($debt['ref'], $actions['rate_change']['params']['debt']);
        $this->assertSame($debt['ref'], $actions['balance_transfer']['params']['sources'][0]['debt']);
        $this->assertSame($debt['ref'], $actions['lump_sum']['params']['targets'][0]['debt']);

        $retirement = $index('retirement-accounts');
        $shift = $data['retirement-milestones'][0]['params'];
        $this->assertSame('401k', $retirement[$shift['from_account']]['name']);
        $this->assertSame('Bonds', $retirement[$shift['to_account']]['name']);

        $this->assertSame(['type' => 'debt_account', 'ref' => $debt['ref']], $data['insurance-line-items'][0]['linked']);
        $this->assertSame(['kind' => 'closeout', 'ref' => $debt['ref']], $data['follow-ups'][0]['source']);

        // Every row's own ref is unique within its section.
        foreach ($data as $section => $rows) {
            $refs = array_column($rows, 'ref');
            $this->assertSame(count($rows), count(array_unique($refs)), "{$section} repeats a ref");
        }
    }

    public function test_refs_are_the_same_from_one_export_to_the_next(): void
    {
        // Numbered in id order, so two exports of an unchanged account can be
        // diffed; a fresh random token per export could not be.
        $user = $this->signedInRecently();
        $this->seedEveryLink($user);

        $this->assertSame($this->exportJson()['data'], $this->exportJson()['data']);
    }

    public function test_an_imported_rows_fingerprint_is_kept_and_a_manual_rows_is_not(): void
    {
        // An imported row's fingerprint is frozen on the bank's payee and cannot
        // be worked out again after a rename, so dedupe needs it carried; a
        // manual row's is recomputed on every save and would only be noise.
        $user = $this->signedInRecently();
        $account = Account::factory()->create(['user_id' => $user->id]);
        $imported = Transaction::factory()->create([
            'user_id' => $user->id, 'account_id' => $account->id, 'payee' => 'Imported',
            'source' => TransactionSource::Import, 'imported_at' => now(),
        ]);
        Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'payee' => 'Typed']);

        $rows = collect($this->exportJson()['data']['transactions'])->keyBy('payee');

        $this->assertSame($imported->fresh()->fingerprint, $rows['Imported']['fingerprint']);
        $this->assertNull($rows['Typed']['fingerprint']);
    }

    public function test_the_json_export_carries_the_users_own_records(): void
    {
        $user = $this->signedInRecently();
        $this->seedRecords($user);

        $payload = $this->exportJson();

        $this->assertSame('finuoso-export', $payload['format']);
        $this->assertSame(1, $payload['format_version']);
        $this->assertSame($user->email, $payload['data']['profile'][0]['email']);
        $this->assertSame('Corner Shop', $payload['data']['transactions'][0]['payee']);
        $this->assertSame('New roof', $payload['data']['savings-goals'][0]['name']);
        $this->assertSame('Groceries', $payload['data']['categories'][0]['name']);
        $this->assertArrayNotHasKey('password', $payload['data']['profile'][0]);
        $this->assertArrayNotHasKey('id', $payload['data']['transactions'][0]);
        $this->assertSame('account-1', $payload['data']['transactions'][0]['account']);
        $this->assertSame('category-1', $payload['data']['transactions'][0]['category']);
    }

    public function test_the_json_export_renders_an_empty_section_as_an_empty_list(): void
    {
        // A brand-new account exports thirty empty sections, and the document has
        // to stay valid JSON rather than collapsing into a syntax error — the
        // body is assembled by hand so it never holds the whole archive at once.
        $user = $this->signedInRecently();

        $payload = json_decode(
            $this->streamed($this->get('/settings/data/export.json')->assertOk()),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame([], $payload['data']['transactions']);
        $this->assertCount(count(UserDataManifest::queries($user)), $payload['data']);
    }

    public function test_the_csv_archive_holds_one_readable_file_per_section(): void
    {
        $user = $this->signedInRecently();
        $this->seedRecords($user);

        $response = $this->get('/settings/data/export.zip')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'test-export-');
        file_put_contents($path, $this->streamed($response));

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $this->assertNotFalse($zip->locateName('README.txt'));

        foreach (array_keys(UserDataManifest::queries($user)) as $section) {
            $this->assertNotFalse($zip->locateName("{$section}.csv"), "{$section}.csv is missing from the archive");
        }

        $transactions = $zip->getFromName('transactions.csv');
        $this->assertStringContainsString('Corner Shop', $transactions);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $transactions, 'The BOM is what stops Excel mangling non-ASCII names.');

        $lines = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($transactions, 3))));
        $row = array_combine($lines[0], $lines[1]);
        $this->assertSame('ref', $lines[0][0]);
        $this->assertNotContains('id', $lines[0]);
        $this->assertNotContains('account_id', $lines[0]);
        $this->assertSame('account-1', $row['account']);
        $this->assertStringContainsString('ref', $zip->getFromName('README.txt'));

        $this->assertStringNotContainsString($user->password ?? 'no-password', $zip->getFromName('profile.csv'));

        $zip->close();
        unlink($path);
    }

    public function test_a_payee_that_looks_like_a_formula_is_neutralized(): void
    {
        // Imported bank text lands in these cells, and a CSV opened in Excel
        // executes a leading `=`. CsvWriter::sanitize is shared with every other
        // export for exactly this reason.
        $user = $this->signedInRecently();
        $account = Account::factory()->create(['user_id' => $user->id]);
        Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'payee' => '=cmd|calc',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'test-export-');
        file_put_contents($path, $this->streamed($this->get('/settings/data/export.zip')->assertOk()));

        $zip = new \ZipArchive;
        $zip->open($path);
        $this->assertStringNotContainsString(',=cmd|calc', $zip->getFromName('transactions.csv'));
        $zip->close();
        unlink($path);
    }

    public function test_an_export_never_reaches_another_users_records(): void
    {
        $stranger = User::factory()->create();
        Account::factory()->create(['user_id' => $stranger->id, 'name' => 'Not Yours']);
        Transaction::factory()->create([
            'user_id' => $stranger->id,
            'account_id' => Account::factory()->create(['user_id' => $stranger->id])->id,
            'payee' => 'Stranger Shop',
        ]);

        $this->signedInRecently();

        $body = $this->streamed($this->get('/settings/data/export.json')->assertOk());

        $this->assertStringNotContainsString('Not Yours', $body);
        $this->assertStringNotContainsString('Stranger Shop', $body);
        $this->assertStringNotContainsString($stranger->email, $body);
    }

    public function test_an_export_needs_a_recently_proved_factor(): void
    {
        // Same rule as passkey enrollment: this is the whole financial history in
        // one file, so a stolen idle session must not be able to ask for it.
        $user = $this->signIn();
        $user->forceFill(['password' => bcrypt('secret-password')])->save();

        $this->get('/settings/data/export.json')->assertRedirect(route('password.confirm'));
        $this->get('/settings/data/export.zip')->assertRedirect(route('password.confirm'));
    }

    public function test_a_passwordless_account_is_told_to_sign_in_rather_than_sent_to_a_form_it_cannot_use(): void
    {
        // A Google- or passkey-only account has a null password, so Fortify's
        // confirmation form can never be satisfied — the exact lockout
        // RecentAuthentication exists to avoid.
        $user = $this->signIn();
        $user->forceFill(['password' => null])->save();

        $this->get('/settings/data/export.json')
            ->assertRedirect(route('settings.data'))
            ->assertSessionHasErrors('data');
    }

    public function test_the_page_itself_is_reachable_without_a_fresh_factor(): void
    {
        // It is a tab in the strip. A tab that bounces you elsewhere is a dead
        // end — and were it guarded, the guard's own fallback would redirect to
        // the page that redirected it.
        $this->signIn();

        $this->get('/settings/data')->assertOk()->assertSee('Take a copy');
    }

    /**
     * One record of every kind that points at another, each on a distinctive
     * id, so a test can tell a leaked id from any ordinary number.
     *
     * @return list<int> every id handed out
     */
    private function seedEveryLink(User $user): array
    {
        $n = 70000;
        $id = function () use (&$n, &$ids) {
            return $ids[] = ++$n;
        };
        $ids = [];
        $mine = ['user_id' => $user->id];

        $category = Category::factory()->create($mine + ['id' => $id(), 'name' => 'Groceries']);
        $account = Account::factory()->create($mine + ['id' => $id(), 'name' => 'Everyday']);
        $savings = Account::factory()->create($mine + ['id' => $id(), 'name' => 'Savings']);

        $parent = Transaction::factory()->create($mine + ['id' => $id(), 'account_id' => $account->id, 'category_id' => $category->id, 'payee' => 'Split parent']);
        TransactionSplit::factory()->create(['id' => $id(), 'transaction_id' => $parent->id, 'category_id' => $category->id]);
        $out = Transaction::factory()->create($mine + ['id' => $id(), 'account_id' => $account->id, 'payee' => 'Transfer out', 'amount' => -50]);
        $in = Transaction::factory()->create($mine + ['id' => $id(), 'account_id' => $savings->id, 'payee' => 'Transfer in', 'amount' => 50, 'transfer_id' => $out->id]);
        $out->forceFill(['transfer_id' => $in->id])->save();

        $budget = Budget::factory()->create($mine + ['id' => $id(), 'category_id' => $category->id]);
        BudgetItem::factory()->create(['id' => $id(), 'budget_id' => $budget->id]);
        TrackingEntry::factory()->create($mine + ['id' => $id(), 'category_id' => $category->id]);
        (new CategoryAlias)->forceFill($mine + ['id' => $id(), 'category_id' => $category->id, 'alias' => 'Food', 'alias_key' => 'food', 'source' => 'file'])->save();
        CategoryRule::factory()->create($mine + ['id' => $id(), 'category_id' => $category->id]);
        (new DismissedSuggestion)->forceFill($mine + ['id' => $id(), 'category_id' => $category->id, 'merchant_key' => 'corner grocer', 'payee' => 'CORNER GROCER #12'])->save();
        (new ImportLayout)->forceFill($mine + ['id' => $id(), 'account_id' => $account->id, 'signature' => str_repeat('a', 64), 'headers' => ['Date', 'Amount'], 'mapping' => ['date' => 0, 'amount' => 1]])->save();

        DashboardWidget::factory()->create($mine + ['id' => $id(), 'type' => 'account-spotlight', 'settings' => ['account_id' => $account->id]]);
        DashboardWidget::factory()->create($mine + ['id' => $id(), 'type' => 'category-spotlight', 'settings' => ['category_id' => $category->id]]);

        $debt = DebtAccount::factory()->create($mine + [
            'id' => $id(), 'name' => 'Visa', 'account_id' => $account->id, 'category_id' => $category->id,
            'charge_derivation' => ['basis' => 100, 'pct' => 100, 'stat' => 'median', 'observed_on' => '2026-09-01', 'account_id' => $account->id, 'months' => []],
        ]);
        SavingsGoal::factory()->create($mine + [
            'id' => $id(), 'name' => 'Clear the Visa', 'target_source' => 'debt_balances',
            'target_derivation' => ['source' => 'debt_balances', 'params' => ['debt_ids' => [$debt->id]]],
        ]);

        $plan = (new DebtPlan)->forceFill($mine + ['id' => $id(), 'name' => 'Plan A', 'strategy' => 'avalanche', 'monthly_pool' => 500, 'extra_payment' => 0, 'rollover' => true]);
        $plan->save();
        foreach ([
            'rate_change' => ['debt_id' => $debt->id, 'apr_pct' => 9.9],
            'balance_transfer' => ['sources' => [['debt_id' => $debt->id, 'amount' => 100]], 'fee_pct' => 3, 'promo_months' => 12],
            'lump_sum' => ['targets' => [['debt_id' => $debt->id, 'amount' => 100]]],
        ] as $type => $params) {
            (new DebtPlanAction)->forceFill($mine + ['id' => $id(), 'plan_id' => $plan->id, 'type' => $type, 'params' => $params, 'sort_order' => 0])->save();
        }

        $strategy = RetirementStrategy::factory()->create($mine + ['id' => $id()]);
        $fromAccount = RetirementAccount::factory()->create($mine + ['id' => $id(), 'name' => '401k', 'category_id' => $category->id]);
        $toAccount = RetirementAccount::factory()->create($mine + ['id' => $id(), 'name' => 'Bonds']);
        RetirementMilestone::factory()->create($mine + [
            'id' => $id(), 'strategy_id' => $strategy->id, 'type' => 'allocation_shift',
            'params' => ['from_account_id' => $fromAccount->id, 'to_account_id' => $toAccount->id, 'percent' => 20],
        ]);

        $insured = InsuredPerson::factory()->create($mine + ['id' => $id()]);
        $policyPlan = InsurancePolicyPlan::factory()->create($mine + ['id' => $id()]);
        $scenario = InsuranceScenario::factory()->create($mine + ['id' => $id(), 'policy_plan_id' => $policyPlan->id, 'insured_id' => $insured->id]);
        $item = InsuranceLineItem::factory()->liability()->create($mine + ['id' => $id(), 'scenario_id' => $scenario->id, 'linked_type' => 'debt_account', 'linked_id' => $debt->id]);
        InsuranceYearOverride::factory()->create($mine + ['id' => $id(), 'line_item_id' => $item->id]);
        InsurancePolicy::factory()->create($mine + ['id' => $id(), 'plan_id' => $policyPlan->id, 'insured_id' => $insured->id]);

        $comparison = HealthComparison::factory()->create($mine + ['id' => $id()]);
        $member = HealthMember::factory()->create($mine + ['id' => $id(), 'comparison_id' => $comparison->id]);
        $healthPlan = HealthPlan::factory()->create($mine + ['id' => $id(), 'comparison_id' => $comparison->id, 'benefits' => ['specialist' => ['rule' => 'copay', 'copay' => 40]]]);
        $need = HealthCareNeed::factory()->create($mine + ['id' => $id(), 'member_id' => $member->id]);
        HealthNeedPrice::factory()->create($mine + ['id' => $id(), 'need_id' => $need->id, 'plan_id' => $healthPlan->id]);
        HealthScenario::factory()->create($mine + ['id' => $id(), 'comparison_id' => $comparison->id, 'member_id' => $member->id, 'chance_pct' => 10]);

        (new EnactmentItem)->forceFill($mine + [
            'id' => $id(), 'source_type' => EnactmentItem::SOURCE_CLOSEOUT, 'source_id' => $debt->id, 'source_label' => 'Visa',
            'kind' => 'pay_lump_sum', 'subject' => 'Visa', 'title' => 'Pay it off', 'sort_order' => 0, 'applied_at' => now(),
        ])->save();
        UserNudge::factory()->create($mine + ['id' => $id(), 'context' => ['debt_ids' => [$debt->id]]]);

        return $ids;
    }

    private function exportJson(): array
    {
        return json_decode(
            $this->streamed($this->get('/settings/data/export.json')->assertOk()),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * Visits every key/value pair at every depth, lists included.
     */
    private function walk(array $data, callable $visit): void
    {
        foreach ($data as $key => $value) {
            $visit($key, $value);

            if (is_array($value)) {
                $this->walk($value, $visit);
            }
        }
    }

    private function streamed($response): string
    {
        ob_start();
        $response->baseResponse->sendContent();

        return ob_get_clean();
    }
}
