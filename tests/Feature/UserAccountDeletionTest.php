<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\UserAccountDeleter;
use App\Support\RecentAuthentication;
use App\Support\UserDataManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UserAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function signedInRecently(?User $user = null): User
    {
        $user = $this->signIn($user);
        $user->forceFill(['password' => bcrypt('secret-password')])->save();
        RecentAuthentication::stamp();

        return $user;
    }

    private function seedRecords(User $user): void
    {
        $category = Category::factory()->create(['user_id' => $user->id]);
        $account = Account::factory()->create(['user_id' => $user->id]);
        Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'category_id' => $category->id,
        ]);
        SavingsGoal::factory()->create(['user_id' => $user->id]);
        Budget::factory()->create(['user_id' => $user->id, 'category_id' => $category->id]);
    }

    public function test_closing_an_account_leaves_no_row_behind_in_any_table(): void
    {
        // The cascades do most of this, but "most" is not the claim the screen
        // makes. Walking the manifest is what turns the claim into a test, and
        // it grows with the app rather than needing a new assertion per feature.
        $user = $this->signedInRecently();
        $this->seedRecords($user);

        $tables = collect(UserDataManifest::queries($user))
            ->map(fn ($query) => $query->getModel()->getTable())
            ->unique()
            ->reject(fn ($table) => $table === 'users')
            ->all();

        $this->delete('/settings/data', ['email' => $user->email])->assertRedirect(route('login'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);

        foreach ($tables as $table) {
            if (! Schema::hasColumn($table, 'user_id')) {
                continue;
            }

            $this->assertSame(
                0,
                DB::table($table)->where('user_id', $user->id)->count(),
                "{$table} still holds rows for the deleted account"
            );
        }
    }

    public function test_session_rows_go_too(): void
    {
        // sessions.user_id is a bare indexed column with no foreign key, so no
        // cascade reaches it. The rows carry an IP and a user agent, and a stale
        // one would also keep a signed-in browser alive against an account that
        // no longer exists.
        $user = $this->signedInRecently();

        DB::table('sessions')->insert([
            'id' => 'test-session-id',
            'user_id' => $user->id,
            'ip_address' => '198.51.100.7',
            'user_agent' => 'Test',
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->delete('/settings/data', ['email' => $user->email]);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_an_outstanding_password_reset_token_goes_too(): void
    {
        // Keyed by email rather than by id, so nothing cascades — and a surviving
        // token is a live link into an address that may be reused.
        $user = $this->signedInRecently();

        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => 'hashed-token',
            'created_at' => now(),
        ]);

        $this->delete('/settings/data', ['email' => $user->email]);

        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $user->email)->count());
    }

    public function test_parked_csv_uploads_go_too(): void
    {
        // A bank export is the rawest financial data the app ever holds, and it
        // is a file — no database delete touches it.
        Storage::fake();
        $user = $this->signedInRecently();
        Storage::put("imports/{$user->id}/abc.csv", 'Date,Payee,Amount');

        $this->delete('/settings/data', ['email' => $user->email]);

        Storage::assertDirectoryEmpty("imports/{$user->id}");
    }

    public function test_another_users_records_are_untouched(): void
    {
        $stranger = User::factory()->create();
        $strangerAccount = Account::factory()->create(['user_id' => $stranger->id]);

        $user = $this->signedInRecently();
        $this->seedRecords($user);

        $this->delete('/settings/data', ['email' => $user->email]);

        $this->assertDatabaseHas('users', ['id' => $stranger->id]);
        $this->assertDatabaseHas('accounts', ['id' => $strangerAccount->id]);
    }

    public function test_the_confirmation_has_to_be_the_accounts_own_address(): void
    {
        $user = $this->signedInRecently();

        $this->from('/settings/data')
            ->delete('/settings/data', ['email' => 'someone.else@example.test'])
            ->assertRedirect('/settings/data')
            ->assertSessionHasErrors('email');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_a_missing_confirmation_deletes_nothing(): void
    {
        $user = $this->signedInRecently();

        $this->from('/settings/data')->delete('/settings/data')->assertSessionHasErrors('email');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_the_only_administrator_cannot_close_their_account(): void
    {
        // is_admin gates manage-invitations, and this app has no public sign-up —
        // so an admin-less deployment cannot create another account by any route
        // short of the console.
        $user = $this->signedInRecently(User::factory()->create(['is_admin' => true]));

        $this->from('/settings/data')
            ->delete('/settings/data', ['email' => $user->email])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->get('/settings/data')->assertSee('only administrator');
    }

    public function test_an_administrator_with_a_colleague_may_close_theirs(): void
    {
        User::factory()->create(['is_admin' => true]);
        $user = $this->signedInRecently(User::factory()->create(['is_admin' => true]));

        $this->delete('/settings/data', ['email' => $user->email])->assertRedirect(route('login'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_the_service_refuses_even_when_called_directly(): void
    {
        // The controller checks too, but a guard that only exists in a controller
        // is one console command away from being skipped.
        $user = User::factory()->create(['is_admin' => true]);

        $this->expectException(\RuntimeException::class);

        app(UserAccountDeleter::class)->delete($user);
    }

    public function test_deleting_needs_a_recently_proved_factor(): void
    {
        $user = $this->signIn();
        $user->forceFill(['password' => bcrypt('secret-password')])->save();

        $this->delete('/settings/data', ['email' => $user->email])
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_the_step_up_redirect_returns_to_the_page_rather_than_the_action(): void
    {
        // Two reasons, both only visible when you drive it. `url.intended` is
        // always replayed as a GET, so resuming the DELETE would 405. And
        // resuming an *export* would work but not navigate — the archive would
        // land in the downloads folder while the reader was still looking at
        // "Confirm your password", which reads as nothing having happened.
        $user = $this->signIn();
        $user->forceFill(['password' => bcrypt('secret-password')])->save();

        $this->delete('/settings/data', ['email' => $user->email]);
        $this->assertSame(route('settings.data'), session('url.intended'));

        $this->get('/settings/data/export.zip');
        $this->assertSame(route('settings.data'), session('url.intended'));
    }

    public function test_the_session_is_signed_out_by_the_delete(): void
    {
        $user = $this->signedInRecently();

        $this->delete('/settings/data', ['email' => $user->email]);

        $this->assertGuest();
    }
}
