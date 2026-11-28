<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The row-quota rule: a ceiling on how many rows of one table one user owns.
 */
class RowQuotaTest extends TestCase
{
    use RefreshDatabase;

    private function limit(string $model, int $rows): void
    {
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), $model => $rows]);
    }

    public function test_the_ceiling_refuses_the_next_row(): void
    {
        $this->limit(SavingsGoal::class, 2);
        $user = $this->signIn();
        SavingsGoal::factory()->for($user)->count(2)->create();

        $this->expectException(ValidationException::class);
        SavingsGoal::factory()->for($user)->create();
    }

    public function test_the_ceiling_is_per_user(): void
    {
        $this->limit(SavingsGoal::class, 1);
        SavingsGoal::factory()->for(User::factory()->create())->create();

        $user = $this->signIn();
        SavingsGoal::factory()->for($user)->create();

        $this->assertSame(1, SavingsGoal::query()->where('user_id', $user->id)->count());
    }

    public function test_unlisted_models_take_the_default(): void
    {
        // Signed in first: the factory user's own user_modules rows are an
        // unlisted model too, and would spend the ceiling before the test starts.
        $user = $this->signIn();
        config()->set('finuoso.limits.rows.default', 1);
        Category::factory()->for($user)->create();

        $this->expectException(ValidationException::class);
        Category::factory()->for($user)->create();
    }

    public function test_a_refused_json_write_answers_422_with_a_sentence(): void
    {
        $this->limit(SavingsGoal::class, 0);
        $this->signIn();

        $this->postJson(route('savings-goals.store'), [
            'name' => 'Rainy day',
            'target_amount' => 1000,
            'current_amount' => 0,
            'start_date' => '2026-01-01',
        ])->assertStatus(422)
            ->assertJsonPath('errors.quota.0', fn (string $text) => str_contains($text, 'limit of 0 savings goals'));

        $this->assertSame(0, SavingsGoal::query()->count());
    }

    public function test_it_counts_once_per_request_not_once_per_row(): void
    {
        $user = $this->signIn();
        $counts = 0;
        DB::listen(function ($query) use (&$counts) {
            if (str_contains(strtolower($query->sql), 'count(*)') && str_contains($query->sql, 'savings_goals')) {
                $counts++;
            }
        });

        SavingsGoal::factory()->for($user)->count(5)->create();

        $this->assertSame(1, $counts);
    }

    public function test_a_child_model_counts_against_its_parents_owner(): void
    {
        $this->limit(BudgetItem::class, 1);
        $user = User::factory()->create();
        $budget = Budget::factory()->for($user)->create();

        // No one signed in: the owner comes from the parent, not the session.
        BudgetItem::factory()->for($budget)->create();

        $this->expectException(ValidationException::class);
        BudgetItem::factory()->for($budget)->create();
    }

    public function test_an_import_that_would_cross_the_ceiling_writes_nothing(): void
    {
        Storage::fake('local');
        $this->limit(Transaction::class, 1);
        $user = $this->signIn();
        $account = Account::factory()->for($user)->create();

        $this->post("/accounts/{$account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv',
                "Date,Description,Amount\n2026-03-01,Coffee,-4.50\n2026-03-02,Books,-12.00\n",
            ),
        ])->assertOk();
        $token = basename(Storage::files('imports/'.$user->id)[0], '.csv');

        $this->post("/accounts/{$account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [0 => ['import' => 1], 1 => ['import' => 1]],
        ])->assertSessionHasErrors('quota');

        $this->assertSame(0, Transaction::query()->count());
    }
}
