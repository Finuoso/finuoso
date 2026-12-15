<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminUserRow;
use App\Support\RecentAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The bound on what an administrator may learn about another person.
 *
 * A cross-cutting invariant test in the MassAssignmentTest family: it pins a
 * rule stated in prose (App\Support\AdminUserRow, docs/status-reporting.md,
 * the hosting operator's hardening checklist) that nothing else enforces.
 *
 * Until /settings/users existed, `is_admin` read no other user's row anywhere —
 * every StatusReporter query is a count, a sum or a max. An operator lever over
 * an account cannot be built without naming the account, so that property had to
 * be narrowed rather than kept. This is the narrowing, held in place: identity
 * and account state, and nothing about what a person has.
 */
class AdminSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_allowlist_is_exactly_what_it_says(): void
    {
        // Read literally rather than scraped off the rendered table, so this
        // survives a view rewrite — which is the assertion that actually holds
        // the rule, since a template is where a column gets added casually.
        $this->assertSame([
            'id',
            'name',
            'email',
            'is_admin',
            'two_factor_confirmed',
            'created_at',
            'suspended_at',
            'session_count',
            'last_active_at',
        ], AdminUserRow::COLUMNS);
    }

    public function test_the_people_page_shows_nothing_of_another_users_money(): void
    {
        $stranger = User::factory()->create(['name' => 'Stranger', 'email' => 'stranger@example.test']);

        $account = Account::factory()->for($stranger)->create(['name' => 'Secret Brokerage']);
        $category = Category::factory()->for($stranger)->create(['name' => 'Divorce Lawyer']);
        Transaction::factory()->for($account)->create([
            'payee' => 'Very Private Payee',
            'amount' => -4242.42,
            'category_id' => $category->id,
        ]);
        DebtAccount::factory()->for($stranger)->create([
            'name' => 'Gambling Debt',
            'balance' => 91919.19,
        ]);
        SavingsGoal::factory()->for($stranger)->create([
            'name' => 'Escape Fund',
            'target_amount' => 76543.21,
        ]);

        $this->signInAsAdmin();
        RecentAuthentication::stamp();

        $response = $this->get(route('settings.users'))->assertOk();

        // Identity is the point of the page and must be there.
        $response->assertSee('Stranger');
        $response->assertSee('stranger@example.test');

        // Everything that describes their finances must not be — not the names
        // of the records, and not a single figure from them.
        foreach ([
            'Secret Brokerage',
            'Divorce Lawyer',
            'Very Private Payee',
            'Gambling Debt',
            'Escape Fund',
            '4242.42',
            '91919.19',
            '76543.21',
        ] as $secret) {
            $response->assertDontSee($secret);
        }
    }

    public function test_the_value_object_carries_exactly_the_allowlist(): void
    {
        // The structural half, and the one that actually bites: COLUMNS is only
        // a rule if the class cannot hold anything it does not name. Add a
        // property — an account count, a net worth, a "last budget edited" — and
        // this fails until the allowlist is widened deliberately, which is the
        // moment somebody has to read why it is narrow.
        $properties = collect((new \ReflectionClass(AdminUserRow::class))->getProperties(
            \ReflectionProperty::IS_PUBLIC,
        ))
            ->map(fn (\ReflectionProperty $p) => Str::snake($p->getName()))
            // Not a fact about the user at all: it is this deployment's answer
            // to "may I suspend them", computed for the button beside the row.
            ->reject(fn (string $name) => $name === 'blocked_because')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            collect(AdminUserRow::COLUMNS)->sort()->values()->all(),
            $properties,
        );
    }

    public function test_no_column_names_anything_financial(): void
    {
        // A blunt second net under the allowlist, for the shape of mistake the
        // rule is actually about — a count or a total sneaking in under a name
        // that reads innocuous in a diff.
        foreach (AdminUserRow::COLUMNS as $column) {
            foreach (['account', 'balance', 'budget', 'debt', 'goal', 'transaction', 'amount', 'total'] as $forbidden) {
                $this->assertStringNotContainsString(
                    $forbidden,
                    $column,
                    "AdminUserRow::COLUMNS names '{$column}', which looks financial. Read the class docblock."
                );
            }
        }
    }

    public function test_the_status_page_still_reads_no_user_rows(): void
    {
        // The older property, still true and worth keeping true: /settings/users
        // is the one deliberate departure, not the first of several.
        User::factory()->create(['name' => 'Nobody Special', 'email' => 'nobody@example.test']);

        $this->signInAsAdmin();

        $this->get(route('settings.status'))
            ->assertOk()
            ->assertDontSee('Nobody Special')
            ->assertDontSee('nobody@example.test');
    }
}
