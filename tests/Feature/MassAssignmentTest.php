<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The mass-assignment rule, which the hosting operator's hardening checklist carried as a
 * *code-review* item for months — a thing every future contributor had to
 * remember rather than something the code enforced.
 *
 * The shape of the hole was: every domain model listed `user_id` in `$fillable`,
 * so one future `Model::create($request->all())` anywhere in the app would let a
 * caller choose whose row it wrote. Nothing in the app did that, which is why it
 * stayed open — it was safe *by convention*, and a convention is exactly what a
 * published source tree turns into a two-minute search.
 */
class MassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_domain_model_lets_a_caller_choose_its_owner(): void
    {
        // Stated over every model rather than the handful that existed when this
        // was written, so a model added next year is covered by construction —
        // the predicate-not-roster rule.
        $offenders = [];

        foreach ((new \DirectoryIterator(app_path('Models'))) as $file) {
            if ($file->isDot() || $file->getExtension() !== 'php') {
                continue;
            }

            $model = new ('App\\Models\\'.$file->getBasename('.php'));

            if (! Schema::hasColumn($model->getTable(), 'user_id')) {
                continue;
            }

            if (in_array('user_id', $model->getFillable(), true)) {
                $offenders[] = $file->getBasename('.php');
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_an_operators_judgement_about_an_account_is_not_fillable(): void
    {
        // users.suspended_at and users.is_admin are both an operator's judgement
        // *about* an account rather than a property the account may state about
        // itself, so nothing arriving in a request may set or clear either. The
        // User model's #[Fillable] attribute already names only two columns;
        // this fails if somebody widens it, which is the cheap moment to notice.
        $user = User::factory()->create();

        $user->fill(['suspended_at' => now(), 'is_admin' => true]);
        $user->save();

        $this->assertNull($user->fresh()->suspended_at);
        $this->assertFalse($user->fresh()->is_admin);
    }

    public function test_an_accounts_address_is_not_fillable(): void
    {
        // An address is where password resets go. It is set once at creation,
        // by the three creators' forceCreate, and after that only by
        // App\Services\EmailChanger once the new inbox has confirmed it (the
        // email-change rule in docs/user-accounts.md). A fill() carrying it is
        // the careless controller of tomorrow, and must change nothing.
        $user = User::factory()->create(['email' => 'pat@example.com']);

        $user->fill(['name' => 'Pat', 'email' => 'attacker@example.com']);
        $user->save();

        $this->assertSame('pat@example.com', $user->fresh()->email);
        $this->assertSame('Pat', $user->fresh()->name);
    }

    public function test_a_posted_user_id_is_ignored_rather_than_obeyed(): void
    {
        // The attack the rule exists to stop, expressed as the thing an attacker
        // would actually send. Not through a controller, because no controller
        // does this today — the point is that one written carelessly tomorrow
        // still cannot reach another account.
        $owner = $this->signIn();
        $victim = User::factory()->create();

        $category = Category::create([
            'user_id' => $victim->id,
            'name' => 'Injected',
            'group_name' => 'Food',
            'cash_flow' => 1,
            'show_as' => 0,
            'sort_order' => 0,
        ]);

        $this->assertSame($owner->id, $category->user_id);
    }

    public function test_an_update_cannot_move_a_row_to_another_account_either(): void
    {
        $owner = $this->signIn();
        $victim = User::factory()->create();
        $goal = SavingsGoal::factory()->create(['user_id' => $owner->id]);

        $goal->update(['user_id' => $victim->id, 'name' => 'Renamed']);

        $this->assertSame($owner->id, $goal->fresh()->user_id);
        $this->assertSame('Renamed', $goal->fresh()->name, 'The rest of the payload must still apply.');
    }

    public function test_a_row_created_with_no_owner_at_all_is_refused_loudly(): void
    {
        // The failure mode the removal could have introduced, pinned because it
        // turns out to be already covered. With `user_id` unfillable the column
        // can only be set by the boot hook or an explicit forceFill, so a writer
        // with neither a session nor an owner would write a row belonging to
        // nobody — except that CurrentUser::id() throws rather than answering
        // null. Asserting it here is what stops somebody adding a second guard
        // in BelongsToUser that can never fire.
        $this->expectException(AuthenticationException::class);

        Category::create([
            'name' => 'Ownerless',
            'group_name' => 'Food',
            'cash_flow' => 1,
            'show_as' => 0,
            'sort_order' => 0,
        ]);
    }

    public function test_a_trusted_writer_may_still_name_the_owner_explicitly(): void
    {
        // forceFill is the other of the two ways, and it has to keep working: the
        // invite-time category installer, the social-identity writer and both CSV
        // importers all write for somebody who is not the current session.
        $stranger = User::factory()->create();

        $category = new Category([
            'name' => 'For someone else',
            'group_name' => 'Food',
            'cash_flow' => 1,
            'show_as' => 0,
            'sort_order' => 0,
        ]);
        $category->forceFill(['user_id' => $stranger->id])->save();

        $this->assertSame($stranger->id, $category->fresh()->user_id);
    }
}
