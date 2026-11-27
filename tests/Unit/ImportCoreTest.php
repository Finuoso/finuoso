<?php

namespace Tests\Unit;

use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Import\DuplicateDetector;
use App\Import\ImportCategoryResolver;
use App\Import\LedgerWriter;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/**
 * The source-agnostic half of the ledger importer, driven with no file at all —
 * which is the whole point of it: bank sync asks the same three questions of
 * rows that never were a CSV. The tier arithmetic itself stays pinned through
 * CsvImportServiceTest, which exercises these classes end to end.
 */
class ImportCoreTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create();
    }

    public function test_the_resolver_skips_the_name_tiers_when_the_source_names_no_categories(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $answer = ImportCategoryResolver::forUser($this->user->id, hasCategoryNames: false)
            ->resolve('Corner Shop', null, 'Groceries', -12.0);

        $this->assertNull($answer['category_id']);
        $this->assertNotSame('name', $answer['suggested_via']);
    }

    public function test_the_resolver_resolves_a_name_before_asking_the_rules(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        CategoryRule::factory()->for($this->user)->for($shopping)->create([
            'pattern' => 'MART', 'match_field' => RuleMatchField::Payee,
        ]);
        $resolver = ImportCategoryResolver::forUser($this->user->id, hasCategoryNames: true);

        $named = $resolver->resolve('MEGA MART', null, 'Groceries', -40.0);
        $ruled = $resolver->resolve('MEGA MART', null, '', -40.0);

        $this->assertSame([$groceries->id, 'name'], [$named['category_id'], $named['resolved_via']]);
        $this->assertSame([$shopping->id, 'rule'], [$ruled['category_id'], $ruled['resolved_via']]);
    }

    public function test_the_detector_catches_a_repeat_within_one_batch_and_ignores_an_unparsed_row(): void
    {
        $detector = new DuplicateDetector($this->account);
        $fingerprint = Transaction::fingerprintFor('2026-03-01', -5.0, 'Cafe');

        $this->assertFalse($detector->isExactDuplicate($fingerprint));
        $this->assertTrue($detector->isExactDuplicate($fingerprint));
        $this->assertFalse($detector->isExactDuplicate(null));
        $this->assertFalse($detector->isExactDuplicate(null));
    }

    public function test_the_writer_stamps_the_provenance_it_is_told(): void
    {
        $written = (new LedgerWriter)->write($this->account, [
            'a' => ['date' => '2026-03-01', 'payee' => 'Cafe', 'memo' => null, 'amount' => -5.0, 'category_id' => null, 'external_id' => 'TRN-1'],
        ], TransactionSource::Sync);

        $row = $written['a']->fresh();
        $this->assertSame($this->user->id, $row->user_id);
        $this->assertSame(TransactionSource::Sync, $row->source);
        $this->assertSame(TransactionStatus::Cleared, $row->status);
        $this->assertSame('TRN-1', $row->external_id);
        $this->assertNotNull($row->imported_at);
        $this->assertSame(Transaction::fingerprintFor('2026-03-01', -5.0, 'Cafe'), $row->fingerprint);
    }

    public function test_a_failing_after_each_hook_rolls_the_whole_batch_back(): void
    {
        $rows = [
            ['date' => '2026-03-01', 'payee' => 'One', 'memo' => null, 'amount' => -1.0, 'category_id' => null],
            ['date' => '2026-03-02', 'payee' => 'Two', 'memo' => null, 'amount' => -2.0, 'category_id' => null],
        ];

        try {
            (new LedgerWriter)->write($this->account, $rows, TransactionSource::Import, afterEach: function (Transaction $t, int $key) {
                if ($key === 1) {
                    throw new RuntimeException('boom');
                }
            });
            $this->fail('The hook should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_the_writer_refuses_a_batch_past_the_row_quota_before_writing_any_of_it(): void
    {
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), Transaction::class => 1]);
        $row = ['date' => '2026-03-01', 'payee' => 'One', 'memo' => null, 'amount' => -1.0, 'category_id' => null];

        try {
            (new LedgerWriter)->write($this->account, [$row, $row], TransactionSource::Import);
            $this->fail('The quota should have refused the batch.');
        } catch (ValidationException) {
        }

        $this->assertSame(0, Transaction::query()->count());
    }
}
