<?php

namespace App\Services;

use App\Models\RetirementAccount;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\MonteCarloOutcome;
use App\Support\RandomSource;
use App\Support\RetirementCourse;
use App\Support\ReturnSequence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * "How often does this actually work?" — one course run a thousand times
 * against simulated markets, reduced to a percentile fan and a success rate.
 *
 * This replaced the Overview's best/worst-case band, which drew two ordinary
 * fixed-rate paths at expected ± spread. That band was not merely imprecise: at
 * a Moderate profile it held a rate three points below expectation for forty
 * straight years, which compounds to roughly a tenth of the middle and describes
 * a future with essentially no probability at all. It was also the widest thing
 * on the chart. A percentile needs simulated return *sequences*, and this is
 * that build.
 *
 * **Why it is a button and not a toggle.** Everything else the retirement chart
 * draws is affine in both sliders, so RetirementProjector::basis() ships
 * coefficients and the browser recomposes a curve on every drag with no round
 * trip. A percentile of a distribution of paths is not a path, and is not affine
 * in anything — the fan is a fixed set of *values*, valid only for the
 * contribution and spend it was run at. So it cannot follow a handle, and the
 * honest interaction is an explicit run whose result clears the moment an input
 * moves. See the Monte Carlo rule in docs/retirement-rules.md.
 *
 * **The engine is not a second one.** Each path is RetirementProjector
 * ::simulate() — the same month-by-month walk that has always been the oracle
 * RetirementDrawdownTest pins basis() against — handed a ReturnSequence. Every
 * milestone handler therefore works unchanged, because a handler only ever sees
 * ProjectionState and cannot tell what is driving it. Nothing here reimplements
 * any arithmetic, which is the property worth protecting if this is ever
 * optimized: the moment a fast path is written for simulation, simulate() stops
 * being an independently-readable reference and the oracle stops proving
 * anything.
 *
 * **Determinism is a feature.** The seed comes from a hash of the inputs, so the
 * same question always gets the same answer. A reader who runs twice and is told
 * 84% and then 86% has learned that the number is noise, and will not trust
 * either.
 */
class RetirementMonteCarlo
{
    /**
     * Bump when MonteCarloOutcome's stored shape changes, or when the
     * arithmetic behind it does.
     *
     * The cache store is the database in every environment and deploy.sh
     * flushes nothing, so a warm entry outlives the release that wrote it. The
     * key also carries an input fingerprint, which handles the user *changing*
     * something; this handles the app changing under a user who did not.
     */
    private const CACHE_VERSION = 'v2';

    public function __construct(private readonly RetirementProjector $projector) {}

    /**
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    public function run(
        RetirementCourse $course,
        Collection $accounts,
        float $monthlyContribution,
        float $annualSpend,
        int $firstYear,
    ): MonteCarloOutcome {
        $key = $this->cacheKey($course, $accounts, $monthlyContribution, $annualSpend);

        $stored = Cache::get($key);

        if (($cached = MonteCarloOutcome::fromArray($stored)) !== null) {
            return $cached;
        }

        $outcome = $this->compute($course, $accounts, $monthlyContribution, $annualSpend, $firstYear);

        Cache::put($key, $outcome->toArray(), (int) config('finuoso.retirement.monte_carlo.cache_ttl'));

        return $outcome;
    }

    /**
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    private function compute(
        RetirementCourse $course,
        Collection $accounts,
        float $monthlyContribution,
        float $annualSpend,
        int $firstYear,
    ): MonteCarloOutcome {
        $trials = max(2, (int) config('finuoso.retirement.monte_carlo.trials'));

        // Trials come in antithetic pairs, so an odd request rounds down to an
        // even count rather than leaving one path unmirrored — an unpaired draw
        // is exactly the sampling error the pairing exists to cancel.
        $pairs = intdiv($trials, 2);
        $trials = $pairs * 2;

        $random = new RandomSource($this->seed($course, $accounts, $monthlyContribution, $annualSpend));
        $months = $course->assumptions->horizonMonths;

        /** @var list<list<float>> one row per path, one column per year */
        $paths = [];
        $survived = 0;
        $depletionYears = [];

        for ($p = 0; $p < $pairs; $p++) {
            $drawn = ReturnSequence::draw(
                $random,
                $months,
                $course->assumptions->monthsToRetirement,
                $course->volatility,
                $course->drawdownVolatility,
            );

            foreach ([$drawn, $drawn->antithesis()] as $sequence) {
                $walk = $this->projector->simulate(
                    $accounts,
                    $course->assumptions,
                    $monthlyContribution,
                    $annualSpend,
                    $course->timeline,
                    $sequence,
                );

                $paths[] = $walk['years'];

                if ($walk['depleted_month'] === null) {
                    $survived++;

                    continue;
                }

                // intdiv rather than round: a pot that runs dry in month 7 ran
                // dry in the first year, not in the nearest one.
                $depletionYears[] = $firstYear + intdiv($walk['depleted_month'], 12);
            }
        }

        // Sorted once per year rather than once per percentile — three reads of
        // one sorted column, not three sorts of the same numbers.
        $years = count($paths[0] ?? []);
        $p10 = $p50 = $p90 = [];

        for ($k = 0; $k < $years; $k++) {
            $column = [];

            foreach ($paths as $path) {
                $column[] = $path[$k] ?? 0.0;
            }

            sort($column);

            $p10[] = round($this->percentile($column, 0.10), 2);
            $p50[] = round($this->percentile($column, 0.50), 2);
            $p90[] = round($this->percentile($column, 0.90), 2);
        }

        sort($depletionYears);

        return new MonteCarloOutcome(
            p10: $p10,
            p50: $p50,
            p90: $p90,
            successRate: $trials === 0 ? 0.0 : round($survived / $trials, 4),
            trials: $trials,
            // Null unless a majority actually ran dry: a "median depletion year"
            // quoted when 70% of futures never deplete would be naming the
            // typical outcome as a failure it is not.
            medianDepletionYear: $this->depletionQuantile($depletionYears, $trials, 0.50),
            // The year the worst tenth had run dry by. Null when fewer than a
            // tenth of futures deplete at all, on the same reasoning.
            earlyDepletionYear: $this->depletionQuantile($depletionYears, $trials, 0.10),
        );
    }

    /**
     * Linear interpolation between the two order statistics that straddle the
     * rank — the same definition numpy and every spreadsheet use, so a figure
     * checked by hand against a small sample agrees.
     *
     * @param  list<float>  $sorted
     */
    private function percentile(array $sorted, float $q): float
    {
        $n = count($sorted);

        if ($n === 0) {
            return 0.0;
        }

        if ($n === 1) {
            return $sorted[0];
        }

        $rank = $q * ($n - 1);
        $low = (int) floor($rank);
        $high = (int) ceil($rank);

        if ($low === $high) {
            return $sorted[$low];
        }

        return $sorted[$low] + ($sorted[$high] - $sorted[$low]) * ($rank - $low);
    }

    /**
     * The year by which `$q` of *all* futures had run dry, or null if fewer than
     * that share ever did.
     *
     * The quantile is taken over every trial rather than over the depleting ones
     * alone, which is what makes the null meaningful: with 30% of futures
     * depleting, the 50th percentile of all futures never depletes, and the
     * honest answer is "the typical future does not run out" rather than the
     * median of the failures.
     *
     * @param  list<int>  $sortedYears
     */
    private function depletionQuantile(array $sortedYears, int $trials, float $q): ?int
    {
        if ($trials === 0 || count($sortedYears) <= $q * $trials) {
            return null;
        }

        $index = min(count($sortedYears) - 1, max(0, (int) floor($q * $trials)));

        return $sortedYears[$index];
    }

    /**
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    private function cacheKey(
        RetirementCourse $course,
        Collection $accounts,
        float $monthlyContribution,
        float $annualSpend,
    ): string {
        return 'retirement-mc:'.self::CACHE_VERSION.':'.CurrentUser::id().':'
            .$this->fingerprint($course, $accounts, $monthlyContribution, $annualSpend);
    }

    /**
     * A seed derived from the same fingerprint the cache key uses.
     *
     * Two consequences worth having. The same question always gets the same fan,
     * even after the cache entry has expired — so a reader who comes back
     * tomorrow is not told a different story. And two different questions get
     * unrelated streams rather than the same draws applied to different
     * assumptions, which would correlate their answers in a way nothing on the
     * page would explain.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    private function seed(
        RetirementCourse $course,
        Collection $accounts,
        float $monthlyContribution,
        float $annualSpend,
    ): int {
        $digest = $this->fingerprint($course, $accounts, $monthlyContribution, $annualSpend);

        // 15 hex digits — 60 bits — so the value is positive on a 64-bit int
        // and hexdec() never promotes to float.
        return (int) hexdec(substr($digest, 0, 15));
    }

    /**
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    private function fingerprint(
        RetirementCourse $course,
        Collection $accounts,
        float $monthlyContribution,
        float $annualSpend,
    ): string {
        $tuples = $accounts->values()->map(fn (RetirementAccount $account): array => [
            (float) $account->balance,
            $account->resolvedReturn(),
            $account->mix?->shorthand(),
            (float) $account->monthly_contribution,
            (float) $account->employer_match_monthly,
            (float) $account->employer_match_rate_pct,
            $account->tax_treatment?->value,
        ])->all();

        return hash('sha256', (string) json_encode([
            $course->fingerprint($tuples),
            Money::plain($monthlyContribution),
            Money::plain($annualSpend),
            config('finuoso.retirement.monte_carlo.trials'),
        ]));
    }
}
