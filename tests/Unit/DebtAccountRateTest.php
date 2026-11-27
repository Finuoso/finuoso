<?php

namespace Tests\Unit;

use App\DebtPlanning\PlanContext;
use App\Models\DebtAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * DebtAccount::currentApr() — the promo-aware rate, and the agreement that
 * makes promoting it off PlanContext safe.
 *
 * The rule was PlanContext's until the savings page's debt source needed it and
 * had no business constructing a debt-planning context to ask. The last test
 * here is the one that matters: two surfaces answering "what does this debt cost
 * right now" differently out of one row is exactly what the promotion prevents.
 */
class DebtAccountRateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /** @param array<string, mixed> $attributes */
    private function debt(array $attributes): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create($attributes);
    }

    public function test_no_promo_reads_the_stored_rate(): void
    {
        $debt = $this->debt(['apr_pct' => 18.5, 'promo_apr_pct' => null, 'promo_ends_on' => null]);

        $this->assertSame(18.5, $debt->currentApr(Carbon::parse('2026-09-08')));
    }

    public function test_a_running_promo_reads_the_promotional_rate(): void
    {
        $debt = $this->debt([
            'apr_pct' => 26, 'promo_apr_pct' => 0, 'promo_ends_on' => '2027-01-01',
        ]);

        $this->assertSame(0.0, $debt->currentApr(Carbon::parse('2026-09-08')));
    }

    public function test_an_expired_promo_reads_the_go_to_rate(): void
    {
        $debt = $this->debt([
            'apr_pct' => 26, 'promo_apr_pct' => 0, 'promo_ends_on' => '2026-01-01',
        ]);

        $this->assertSame(26.0, $debt->currentApr(Carbon::parse('2026-09-08')));
    }

    /** The end date itself is still promotional — it expires the day after. */
    public function test_the_last_day_of_a_promo_is_still_promotional(): void
    {
        $debt = $this->debt([
            'apr_pct' => 26, 'promo_apr_pct' => 1.5, 'promo_ends_on' => '2026-09-08',
        ]);

        $this->assertSame(1.5, $debt->currentApr(Carbon::parse('2026-09-08')));
        $this->assertSame(26.0, $debt->currentApr(Carbon::parse('2026-09-09')));
    }

    /**
     * A promo rate with no end date is not a promo at all — hasPromo() requires
     * both columns, since a rate that never steps up is simply the rate.
     */
    public function test_a_promo_rate_without_an_end_date_is_not_a_promo(): void
    {
        $debt = $this->debt([
            'apr_pct' => 26, 'promo_apr_pct' => 0, 'promo_ends_on' => null,
        ]);

        $this->assertSame(26.0, $debt->currentApr(Carbon::parse('2026-09-08')));
    }

    /**
     * PlanContext still answers, and answers the same thing. It delegates now,
     * so this is the pin that the ordering call sites did not change behavior
     * when the rule moved.
     */
    public function test_plan_context_agrees_with_the_model(): void
    {
        $today = Carbon::parse('2026-09-08');
        $context = new PlanContext($today);

        foreach ([
            ['apr_pct' => 18.5, 'promo_apr_pct' => null, 'promo_ends_on' => null],
            ['apr_pct' => 26, 'promo_apr_pct' => 0, 'promo_ends_on' => '2027-01-01'],
            ['apr_pct' => 26, 'promo_apr_pct' => 0, 'promo_ends_on' => '2026-01-01'],
        ] as $attributes) {
            $debt = $this->debt($attributes);

            $this->assertSame($debt->currentApr($today), $context->currentApr($debt));
        }
    }
}
