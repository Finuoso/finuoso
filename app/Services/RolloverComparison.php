<?php

namespace App\Services;

use App\Enums\RolloverScope;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The same debts at the same monthly amount under each of the three
 * finished-payment choices, so the reader sees what each one costs and what it
 * leaves them to save. Three ordinary projections of the current course, so the
 * row in force reads the same figures as the course card above it.
 *
 * Interest alone would always say "Every debt". The other half of the answer is
 * the cash a choice frees each month, which no other figure on the page shows.
 */
class RolloverComparison
{
    public function __construct(private DebtPlanProjector $projector) {}

    /**
     * Null with fewer than two debts: a finished payment has nowhere to go.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array{rate: float, leaves_loans: bool, high: list<string>, rows: list<array<string, mixed>>}|null
     */
    public function of(Collection $debts, DebtPlanSetting $settings, ?Carbon $today = null): ?array
    {
        if ($debts->count() < 2 || $debts->every(fn (DebtAccount $d) => $d->regular_payment_only)) {
            return null;
        }

        $rate = $settings->highInterestApr();

        return [
            'rate' => $rate,
            'leaves_loans' => $debts->contains('regular_payment_only', true),
            'high' => $debts->filter(fn (DebtAccount $d) => ! $d->regular_payment_only && $d->currentApr($today) >= $rate)->pluck('name')->values()->all(),
            'rows' => array_map(function (RolloverScope $scope) use ($debts, $settings, $rate, $today) {
                $course = $this->projector->project(null, $debts, (clone $settings)->choose($scope, $rate), $today);

                return [
                    'scope' => $scope,
                    'current' => $scope === $settings->scope(),
                    'high_cleared_date' => $course['high_cleared_date'],
                    'debt_free_date' => $course['debt_free_date'],
                    'held_balance' => $course['held_balance'],
                    'never_pays_off' => $course['never_pays_off'],
                    'total_interest' => $course['total_interest'],
                    'freed' => $this->freed($course),
                ];
            }, RolloverScope::cases()),
        ];
    }

    /**
     * What the choice leaves over each month and from when: the first month
     * something is left, then each later step up. Read at the month *after* a
     * payoff, since the payoff month itself is part-used.
     *
     * @param  array<string, mixed>  $course
     * @return list<array{date: string, amount: float}>
     */
    private function freed(array $course): array
    {
        $rows = $course['schedule'];
        $at = array_merge([0], array_map(fn (array $p) => (int) $p['month'], [...$course['payoffs'], ...$course['kept']]));
        sort($at);

        $steps = [];
        $last = 0.0;

        foreach (array_unique($at) as $index) {
            $idle = $rows[$index]['idle'] ?? 0.0;

            if ($idle > $last + 0.5) {
                $steps[] = ['date' => $rows[$index]['date'], 'amount' => $idle];
                $last = $idle;
            }
        }

        return $steps;
    }
}
