<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Every account's address is stored lowercase (docs/user-accounts.md). Fortify
 * lowercases what is typed at /login and on Forgot password and SQLite compares
 * case-sensitively, so a row stored as typed is a row no password sign-in finds.
 */
class UserEmailCaseTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_08_000001_lowercase_user_emails.php';

    public function test_the_model_stores_any_address_lowercase_and_trimmed(): void
    {
        $created = User::factory()->create(['email' => '  Pat@Example.COM ']);
        $this->assertSame('pat@example.com', $created->fresh()->email);

        $created->forceFill(['email' => 'Lee@Example.com'])->save();
        $this->assertSame('lee@example.com', $created->fresh()->email);
    }

    public function test_the_migration_lowercases_rows_written_as_typed(): void
    {
        // DB::table, because the model would lowercase them on the way in.
        $id = DB::table('users')->insertGetId([
            'name' => 'Pat', 'email' => 'Pat@Example.com', 'password' => Hash::make('x'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('password_reset_tokens')->insert(['email' => 'Pat@Example.com', 'token' => 'hash', 'created_at' => now()]);
        $untouched = User::factory()->create(['email' => 'lee@example.com']);

        (require database_path(self::MIGRATION))->up();

        $this->assertSame('pat@example.com', DB::table('users')->where('id', $id)->value('email'));
        $this->assertSame(0, DB::table('password_reset_tokens')->count(), 'its link names a spelling no row has now');
        $this->assertSame('lee@example.com', $untouched->fresh()->email);
    }

    public function test_the_migration_leaves_a_pair_that_would_collide(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('MySQL\'s case-insensitive unique index cannot hold such a pair.');
        }

        $lower = User::factory()->create(['email' => 'pat@example.com']);
        $typed = DB::table('users')->insertGetId([
            'name' => 'Pat', 'email' => 'Pat@Example.com', 'password' => Hash::make('x'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path(self::MIGRATION))->up();

        $this->assertSame('pat@example.com', $lower->fresh()->email);
        $this->assertSame('Pat@Example.com', DB::table('users')->where('id', $typed)->value('email'));
    }

    public function test_console_commands_find_an_account_however_its_address_is_typed(): void
    {
        $user = User::factory()->create(['email' => 'pat@example.com']);

        $this->artisan('finuoso:set-password', ['email' => ' Pat@Example.com'])
            ->expectsQuestion('New password (min 8 characters)', 'correct-horse')
            ->expectsQuestion('Confirm password', 'correct-horse')
            ->assertSuccessful();
        $this->assertTrue(Hash::check('correct-horse', $user->fresh()->password));

        $this->artisan('finuoso:suspend', ['email' => 'PAT@example.com', '--force' => true])->assertSuccessful();
        $this->assertNotNull($user->fresh()->suspended_at);
    }
}
