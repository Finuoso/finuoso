<?php

namespace Tests\Feature;

use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The account-number guardrail (resources/js/account-number-hint.js) warns under
 * any text field whose contents look like an account number, and fields opt
 * *out* rather than in. There is no JS test harness in this repo, so what is
 * pinned here is the markup contract the module reads — the same thing
 * TrackingTest does for the worksheet's data attributes.
 *
 * Both halves of the exclusion are load-bearing in opposite directions. A money
 * field that lost its `inputmode` would start warning users about their own
 * amounts; the recovery-code field that lost `data-allow-digits` would warn
 * every user signing in with one.
 */
class AccountNumberHintTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pages carrying money fields — the inline grid cells (`.currency-input`)
     * and the modal fields (`.money-input`) alike.
     */
    public static function moneyPages(): array
    {
        return [
            'budget planner' => ['/budget'],
            'tracking worksheet' => ['/tracking'],
            'debt advisor debts' => ['/debt-advisor/debts'],
        ];
    }

    /**
     * The guard excludes any field declaring an `inputmode`, on the grounds that
     * such a field is stating digits are its content. That is only true while
     * every money field actually declares one — this is what keeps it true.
     */
    #[DataProvider('moneyPages')]
    public function test_every_money_field_declares_an_inputmode(string $url): void
    {
        $user = $this->signIn();
        // The planner and the worksheet draw their money cells per category, so
        // an account with none renders two grids holding no fields at all.
        Category::factory()->for($user)->create(['name' => 'Groceries', 'group_name' => 'Food']);

        $html = $this->get($url)->assertOk()->getContent();

        preg_match_all('/<input\b[^>]*>/i', $html, $matches);

        $money = array_filter(
            $matches[0],
            fn (string $tag) => preg_match('/\b(money-input|currency-input)\b/', $tag) === 1
        );

        $this->assertNotEmpty($money, "No money fields found on {$url}; this test is no longer checking anything.");

        foreach ($money as $tag) {
            $this->assertMatchesRegularExpression(
                '/\binputmode=/',
                $tag,
                "A money field on {$url} declares no inputmode, so the account-number guard will warn on amounts typed into it: {$tag}"
            );
        }
    }

    /**
     * A recovery code is `type="text"` with no inputmode and may be all digits,
     * which makes it the one field in the app needing the explicit hatch.
     */
    public function test_the_recovery_code_field_opts_out_of_the_guard(): void
    {
        $user = $this->signIn();
        $user->forceFill([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        session()->put('login.id', $user->id);
        session()->put('login.remember', false);
        auth()->logout();

        $this->get('/two-factor-challenge')
            ->assertOk()
            ->assertSee('data-allow-digits', false);
    }
}
