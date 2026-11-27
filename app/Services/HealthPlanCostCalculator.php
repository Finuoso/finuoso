<?php

namespace App\Services;

use App\Enums\CostShareRule;
use App\Enums\FsaKind;
use App\Enums\HealthCoverageTier;
use App\Enums\HealthPremiumPeriod;
use App\Enums\HealthUsageLevel;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthPlan;
use App\Support\CostShare;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthAccountLimits;
use App\Support\HealthComparisonResult;
use App\Support\HealthCoverageChoice;
use App\Support\HealthEnrollment;
use App\Support\HealthNeedCost;
use App\Support\HealthPlanChecks;
use App\Support\HealthPlanEstimate;
use App\Support\HealthPreparedChoice;
use App\Support\HealthPreparedYear;
use Illuminate\Support\Collection;

/**
 * What each plan in a health comparison costs the household over a plan year,
 * at a low, a likely and a bad level of care and in the worst case — and each
 * coverage choice, which is one or more plans each covering some of the
 * household, costed as the sum of those plans' years.
 *
 * Query-free: the comparison arrives with its plans, members and needs (and the
 * needs' per-plan prices) already loaded, which is what lets the unit tests
 * build every case in memory. Read docs/health-insurance-rules.md before
 * changing any of the arithmetic; each step records a simpler version that the
 * spreadsheet this replaced got wrong.
 *
 * **Claims are adjudicated in calendar order.** Each need's yearly count is
 * spread evenly over the year, centered in its slot — one visit falls mid-year,
 * two in spring and autumn, twelve once a month — and within a month by person
 * and then by need. Order is what makes "deductible, then copay" honest: the
 * prescription filled in February before the deductible is met costs its full
 * price, the one filled in October after a surgery costs the copay. An annual
 * formula cannot say which is which.
 */
class HealthPlanCostCalculator
{
    public const FICA_PCT = 7.65;

    /**
     * Every coverage choice — each plan for everyone, then each stored mix —
     * at each level and in the worst case. See the coverage-option rule in
     * docs/health-insurance-rules.md.
     */
    public function compare(HealthComparison $comparison): HealthComparisonResult
    {
        $members = $comparison->members;
        $needs = $members->flatMap(fn ($member) => $member->needs->each->setRelation('member', $member))->values();
        $limits = IrsHealthLimits::forYear($comparison->plan_year);
        $choices = HealthCoverageChoice::forComparison($comparison);

        $estimates = [];
        $warnings = [];

        foreach ($choices as $id => $choice) {
            $prepared = $this->prepareChoice($comparison, $choice, $needs);
            foreach (HealthUsageLevel::cases() as $level) {
                $estimates[$id][$level->value] = $this->runChoice($prepared, $level, $limits);
            }
            $estimates[$id]['worst'] = $this->runChoice($prepared, null, $limits);
            $warnings[$id] = collect($choice->enrollments)->flatMap(
                fn (HealthEnrollment $e) => HealthPlanChecks::for($comparison, $e->plan, count($e->members), $limits)
            )->values()->all();
        }

        return HealthComparisonResult::make($choices, $estimates, $warnings, $members->count(), $limits);
    }

    /**
     * One coverage choice at one level: each enrollment run over its own
     * people's needs, then added up.
     *
     * @param  Collection<int, HealthCareNeed>  $needs  every person's, each with `member` and `prices` loaded
     */
    public function estimateChoice(HealthComparison $comparison, HealthCoverageChoice $choice, Collection $needs, ?HealthUsageLevel $level, ?HealthAccountLimits $limits): HealthPlanEstimate
    {
        return $this->runChoice($this->prepareChoice($comparison, $choice, $needs), $level, $limits);
    }

    /**
     * The reading half for a choice: each enrollment prepared on the needs of
     * the people on it, at its own tier.
     *
     * @param  Collection<int, HealthCareNeed>  $needs
     */
    public function prepareChoice(HealthComparison $comparison, HealthCoverageChoice $choice, Collection $needs): HealthPreparedChoice
    {
        $parts = [];
        foreach ($choice->enrollments as $enrollment) {
            $ids = array_flip($enrollment->memberIds());
            $theirs = $needs->filter(fn (HealthCareNeed $need) => isset($ids[$need->member_id]))->values();
            $parts[] = [
                'year' => $this->prepare($comparison, $enrollment->plan, $theirs, $enrollment->tier),
                'members' => count($enrollment->members),
            ];
        }

        return new HealthPreparedChoice($choice->id, $parts, (bool) $comparison->hsa_catch_up);
    }

    /**
     * The arithmetic half for a choice: each enrollment run as its own plan
     * year, then summed. Two things cross enrollments (the accounts rule): an
     * FSA pays the whole family's costs, so one plan's unspent FSA money goes
     * on the other plan's people before it is forfeited; and when either
     * spouse has family HDHP coverage the two share one family HSA limit, so
     * the tax two HSAs save together is capped at it. Two self-only HDHPs keep
     * a self-only limit each, which run() already applied.
     *
     * @param  array<int, float>  $prices  need id => billed amount, as run() takes it
     */
    public function runChoice(HealthPreparedChoice $choice, ?HealthUsageLevel $level, ?HealthAccountLimits $limits, array $prices = []): HealthPlanEstimate
    {
        $estimates = array_map(
            fn (array $part) => $this->run($part['year'], $part['members'], $level, $limits, $prices),
            $choice->parts,
        );
        $estimates = $this->shareFsas($choice, $estimates);

        return HealthPlanEstimate::combine($choice->choiceId, $estimates, $this->sharedHsaLimitLost($choice, $estimates, $limits));
    }

    /**
     * An FSA pays the whole family's costs, not only its own plan's people,
     * so money one enrollment's FSA would otherwise carry over or forfeit
     * goes on what the others' people still owe — a healthcare FSA on any of
     * it, a limited-purpose one on dental and vision alone. Taken in plan
     * order, each cost paid once.
     *
     * @param  list<HealthPlanEstimate>  $estimates
     * @return list<HealthPlanEstimate>
     */
    private function shareFsas(HealthPreparedChoice $choice, array $estimates): array
    {
        if (count($estimates) < 2) {
            return $estimates;
        }

        $owed = array_map(fn (HealthPlanEstimate $e) => $e->unreimbursed(), $estimates);
        $owedDentalVision = array_map(fn (HealthPlanEstimate $e, int $i) => min($e->outsideDentalVision, $owed[$i]), $estimates, array_keys($estimates));

        foreach ($choice->parts as $p => $part) {
            $year = $part['year'];
            $unspent = $estimates[$p]->fsaCarried + $estimates[$p]->fsaForfeitedEmployer + $estimates[$p]->fsaForfeitedEmployee;
            if ($year->fsaKind === FsaKind::None || $unspent < 0.005) {
                continue;
            }

            $spent = 0.0;
            foreach (array_keys($estimates) as $i) {
                if ($i === $p || $unspent - $spent < 0.005) {
                    continue;
                }
                $pays = min($unspent - $spent, $year->fsaKind === FsaKind::Limited ? $owedDentalVision[$i] : $owed[$i]);
                $spent += $pays;
                $owed[$i] -= $pays;
                $owedDentalVision[$i] = min(max(0.0, $owedDentalVision[$i] - $pays), $owed[$i]);
            }

            if ($spent > 0.005) {
                $estimates[$p] = $estimates[$p]->withFsaSpent($spent, $year->fsaCarryover);
            }
        }

        return $estimates;
    }

    /**
     * What two HSAs together saved past the family limit, as tax not saved.
     * The excess comes off the last enrollments first, each at the rate its
     * own contribution saved.
     *
     * @param  list<HealthPlanEstimate>  $estimates  in the same order as $choice->parts
     */
    private function sharedHsaLimitLost(HealthPreparedChoice $choice, array $estimates, ?HealthAccountLimits $limits): float
    {
        if ($limits === null || count($estimates) < 2) {
            return 0.0;
        }

        $withHsa = array_keys(array_filter($choice->parts, fn (array $part) => $part['year']->hsaEligible
            && ($part['year']->hsaEmployee > 0 || $part['year']->hsaEmployer > 0)));
        $family = collect($withHsa)->contains(fn (int $i) => $choice->parts[$i]['members'] >= 2);
        if (count($withHsa) < 2 || ! $family) {
            return 0.0;
        }

        $employer = array_sum(array_map(fn (int $i) => $choice->parts[$i]['year']->hsaEmployer, $withHsa));
        $room = max(0.0, $limits->hsaLimit(true, $choice->hsaCatchUp) - $employer);
        $excess = array_sum(array_map(fn (int $i) => $estimates[$i]->hsaTaxAdvantaged, $withHsa)) - $room;

        $lost = 0.0;
        foreach (array_reverse($withHsa) as $i) {
            if ($excess <= 0.005) {
                break;
            }
            $year = $choice->parts[$i]['year'];
            $over = min($excess, $estimates[$i]->hsaTaxAdvantaged);
            $lost += $over * ($year->hsaViaPayroll ? $year->payrollRate : $year->incomeRate);
            $excess -= $over;
        }

        return round($lost, 2);
    }

    /**
     * One plan at one level. A null level is the worst case: the household
     * reaches the plan's out-of-pocket maximum, and its care outside the plan is
     * read from the High column (it has no maximum to reach).
     *
     * @param  Collection<int, HealthCareNeed>  $needs  each with `member` and `prices` loaded
     */
    public function estimate(
        HealthComparison $comparison,
        HealthPlan $plan,
        Collection $needs,
        int $memberCount,
        ?HealthUsageLevel $level,
        ?HealthAccountLimits $limits,
    ): HealthPlanEstimate {
        return $this->run($this->prepare($comparison, $plan, $needs), $memberCount, $level, $limits);
    }

    /**
     * The reading half of an estimate: the needs in claim order with their
     * price and cost-sharing under this plan, and the plan's and comparison's
     * figures as plain values. An Eloquent attribute read is slow enough to
     * matter at the hundreds of estimates the charts run and the thousands the
     * simulation does, and none of this changes while only counts do.
     *
     * The premium is the tier these people put the plan on — every member of
     * the comparison unless $tier says otherwise — plus its spousal surcharge
     * when that tier covers an adult beside the subscriber (the tier rule).
     *
     * @param  Collection<int, HealthCareNeed>  $needs  each with `member` and `prices` loaded
     */
    public function prepare(HealthComparison $comparison, HealthPlan $plan, Collection $needs, ?HealthCoverageTier $tier = null): HealthPreparedYear
    {
        // Unloaded members read as nobody, which is the first tier — the
        // plan's one premium for a plan entered without tiers.
        $tier ??= HealthCoverageTier::for($plan, $comparison->relationLoaded('members') ? $comparison->members : []);
        $perPeriod = $tier->premiumFor($plan) + ($tier->coversSpouse() ? (float) $plan->spousal_surcharge_per_period : 0.0);

        $benefits = $plan->costShares();
        $headline = CostShare::make(CostShareRule::DeductibleThenCoinsurance);

        // One key per need rather than four comparators, which would read
        // each attribute again on every comparison.
        $ordered = $needs->sortBy(fn (HealthCareNeed $need) => [
            $need->member->sort_order, $need->member_id, $need->sort_order, $need->id,
        ])->values()->all();

        $facts = array_map(fn (HealthCareNeed $need) => [
            'price' => $need->priceFor($plan),
            'share' => $need->onHeadlineTerms ? $headline : $benefits->for($need->service),
            'member' => $need->member_id,
            'id' => $need->id,
            'memberName' => $need->member->name,
            'name' => $need->name,
            'service' => $need->service,
        ], $ordered);

        $fsaKind = $plan->fsa_kind ?? FsaKind::None;

        return new HealthPreparedYear(
            planId: $plan->id,
            needs: $ordered,
            facts: $facts,
            premiums: $perPeriod * ($plan->premium_period ?? HealthPremiumPeriod::Paycheck)->perYear($comparison->pay_periods),
            premiumPreTax: (bool) $plan->premium_pre_tax,
            deductibleIndividual: (float) $plan->deductible_individual,
            deductibleFamily: (float) $plan->deductible_family,
            deductibleEmbedded: (bool) $plan->deductible_embedded,
            deductibleEmbeddedIndividual: $plan->embeddedDeductible(),
            oopMaxIndividual: (float) $plan->oop_max_individual,
            oopMaxFamily: (float) $plan->oop_max_family,
            coinsurancePct: (float) $plan->coinsurance_pct,
            hra: (float) $plan->hra_amount,
            fsaKind: $fsaKind,
            fsaElection: $fsaKind === FsaKind::None ? 0.0 : (float) $plan->fsa_election,
            fsaEmployer: $fsaKind === FsaKind::None ? 0.0 : (float) $plan->fsa_employer,
            fsaCarryover: (float) $plan->fsa_carryover,
            hsaEligible: (bool) $plan->hsa_eligible,
            // A plan that cannot carry an HSA carries none, whatever was typed
            // — validation refuses that, this is the floor.
            hsaEmployee: $plan->hsa_eligible ? (float) $plan->hsa_employee : 0.0,
            hsaEmployer: $plan->hsa_eligible ? (float) $plan->hsa_employer : 0.0,
            hsaViaPayroll: (bool) $plan->hsa_via_payroll,
            hsaCatchUp: (bool) $comparison->hsa_catch_up,
            payrollRate: $this->payrollRate($comparison),
            incomeRate: ((float) $comparison->federal_rate_pct + (float) $comparison->state_rate_pct) / 100,
        );
    }

    /**
     * The arithmetic half: one prepared year at one level, its counts read off
     * the needs as they stand now. A null level is the worst case: the
     * household reaches the plan's out-of-pocket maximum, and its care outside
     * the plan is read from the High column (it has no maximum to reach).
     *
     * @param  array<int, float>  $prices  need id => billed amount, in place of what prepare() read — the break-even chart's one bill, re-priced at every point
     */
    public function run(HealthPreparedYear $year, int $memberCount, ?HealthUsageLevel $level, ?HealthAccountLimits $limits, array $prices = []): HealthPlanEstimate
    {
        $family = $memberCount >= 2;
        $claims = $this->adjudicate($year, $family, $level ?? HealthUsageLevel::High, $prices);

        $medicalOop = $level === null
            ? ($family ? $year->oopMaxFamily : $year->oopMaxIndividual)
            : $claims['medical'];

        $payrollRate = $year->payrollRate;
        $premiums = $year->premiums;
        $premiumTaxSavings = $year->premiumPreTax ? $premiums * $payrollRate : 0.0;

        // The HRA is employer money and pays first, against covered care only.
        $hra = min($year->hra, $medicalOop);

        // The FSA: pooled election and employer money, spent on whatever it is
        // allowed to pay that the HRA did not. Unspent money carries over up to
        // the plan's allowance and the rest is forfeited — employer money first,
        // since the employer's dollar was never the household's to lose.
        $fsaElection = $year->fsaElection;
        $fsaEmployer = $year->fsaEmployer;
        $fsaEligible = match ($year->fsaKind) {
            FsaKind::General => ($medicalOop - $hra) + $claims['outside'],
            FsaKind::Limited => $claims['dental_vision'],
            FsaKind::None => 0.0,
        };
        $fsaPool = $fsaElection + $fsaEmployer;
        $fsaUsed = min($fsaPool, max(0.0, $fsaEligible));
        $fsaUnspent = $fsaPool - $fsaUsed;
        $fsaCarried = min($fsaUnspent, $year->fsaCarryover);
        $fsaForfeited = $fsaUnspent - $fsaCarried;
        $fsaForfeitedEmployer = min($fsaForfeited, $fsaEmployer);
        $fsaForfeitedEmployee = $fsaForfeited - $fsaForfeitedEmployer;
        $fsaTaxAdvantaged = $limits?->fsaMax === null ? $fsaElection : min($fsaElection, $limits->fsaMax);

        // The HSA: the employer's contribution is money in hand; the
        // household's own contribution saves tax up to what the limit leaves
        // after the employer's share.
        $hsaEmployee = $year->hsaEmployee;
        $hsaEmployer = $year->hsaEmployer;
        $hsaRoom = $limits === null
            ? INF
            : max(0.0, $limits->hsaLimit($family, $year->hsaCatchUp) - $hsaEmployer);
        $hsaTaxAdvantaged = min($hsaEmployee, $hsaRoom);
        $hsaRate = $year->hsaViaPayroll ? $payrollRate : $year->incomeRate;

        $contributionTaxSavings = $hsaTaxAdvantaged * $hsaRate + $fsaTaxAdvantaged * $payrollRate;

        $stillToPay = max(0.0, $medicalOop + $claims['outside'] - $hra - $fsaUsed);
        $hsaCarriedForward = max(0.0, $hsaEmployee + $hsaEmployer - $stillToPay);

        return HealthPlanEstimate::make(
            planId: $year->planId,
            level: $level,
            family: $family,
            premiums: $premiums,
            premiumTaxSavings: $premiumTaxSavings,
            medicalOop: $medicalOop,
            outsidePlan: $claims['outside'],
            outsideDentalVision: $claims['dental_vision'],
            hraReimbursed: $hra,
            fsaUsed: $fsaUsed,
            fsaCarried: $fsaCarried,
            fsaForfeitedEmployer: $fsaForfeitedEmployer,
            fsaForfeitedEmployee: $fsaForfeitedEmployee,
            employerFsa: $fsaEmployer - $fsaForfeitedEmployer,
            employerHsa: $hsaEmployer,
            hsaEmployee: $hsaEmployee,
            hsaCarriedForward: $hsaCarriedForward,
            contributionTaxSavings: $contributionTaxSavings,
            deductibleMetMonth: $level === null ? null : $claims['deductible_month'],
            oopMaxMetMonth: $level === null ? null : $claims['oop_month'],
            lines: $level === null ? [] : $claims['lines'],
            hsaTaxAdvantaged: $hsaTaxAdvantaged,
        );
    }

    /**
     * Federal and state income tax, plus FICA where it applies — what a dollar
     * taken out of a paycheck before tax saves. Payroll-deducted premiums, FSA
     * elections and payroll HSA contributions all escape FICA as well as income
     * tax; the spreadsheet counted the federal rate alone.
     */
    public function payrollRate(HealthComparison $comparison): float
    {
        return ((float) $comparison->federal_rate_pct
            + (float) $comparison->state_rate_pct
            + ($comparison->fica_applies ? self::FICA_PCT : 0.0)) / 100;
    }

    /**
     * The month a claim of a need counted $count times falls in (0 = January):
     * evenly spread and centered in its slot.
     */
    public static function monthOf(int $claim, int $count): int
    {
        return min(11, (int) floor(($claim + 0.5) * 12 / $count));
    }

    /**
     * Walk the year's claims in order, splitting each between the plan and the
     * household.
     *
     * @param  Collection<int, HealthCareNeed>  $needs
     * @return array{medical: float, outside: float, dental_vision: float, deductible_month: ?int, oop_month: ?int, lines: list<HealthNeedCost>}
     */
    private function adjudicate(HealthPreparedYear $year, bool $family, HealthUsageLevel $level, array $prices): array
    {
        $coinsurancePct = $year->coinsurancePct;
        $dedInd = $year->deductibleIndividual;
        $dedFam = $year->deductibleFamily;
        $oopInd = $year->oopMaxIndividual;
        $oopFam = $year->oopMaxFamily;
        $embedded = $year->deductibleEmbedded;
        // Self-only coverage and a person inside family coverage can carry
        // different per-person deductibles; the second is the embedded one.
        $dedEmb = $year->deductibleEmbeddedIndividual;
        $facts = $year->facts;
        foreach ($year->needs as $position => $need) {
            $facts[$position]['count'] = $need->countFor($level);
            if (isset($prices[$facts[$position]['id']])) {
                $facts[$position]['price'] = $prices[$facts[$position]['id']];
            }
        }

        // Every claim, bucketed by month. Positions are visited in order, so
        // each month's list is already in need order and the buckets read in
        // turn are the claims sorted by (month, position) — no comparison
        // sort, which the break-even chart's longer years made the slowest
        // step here.
        $months = array_fill(0, 12, []);
        foreach ($facts as $position => $fact) {
            for ($k = 0; $k < $fact['count']; $k++) {
                $months[self::monthOf($k, $fact['count'])][] = $position;
            }
        }
        $claims = [];
        foreach ($months as $month => $positions) {
            foreach ($positions as $position) {
                $claims[] = [$month, $position];
            }
        }

        $memberDed = [];
        $memberOop = [];
        $famDed = 0.0;
        $famOop = 0.0;
        $medical = 0.0;
        $outside = 0.0;
        $dentalVision = 0.0;
        $deductibleMonth = null;
        $oopMonth = null;
        $paidByNeed = [];

        foreach ($claims as [$month, $position]) {
            ['price' => $billed, 'share' => $share, 'member' => $m, 'service' => $service] = $facts[$position];
            $memberDed[$m] ??= 0.0;
            $memberOop[$m] ??= 0.0;

            if ($share->rule === CostShareRule::NotCovered) {
                $outside += $billed;
                if (! $service->coveredByMedicalPlan()) {
                    $dentalVision += $billed;
                }
                $paidByNeed[$position] = ($paidByNeed[$position] ?? 0.0) + $billed;

                continue;
            }

            $remainingDed = max(0.0, match (true) {
                ! $family => $dedInd - $memberDed[$m],
                $embedded => min($dedEmb - $memberDed[$m], $dedFam - $famDed),
                default => $dedFam - $famDed,
            });
            $remainingOop = max(0.0, $family
                ? min($oopInd - $memberOop[$m], $oopFam - $famOop)
                : $oopInd - $memberOop[$m]);

            $toDeductible = $share->rule->hitsDeductible() ? min($billed, $remainingDed) : 0.0;
            $afterDeductible = $billed - $toDeductible;
            $owed = $toDeductible + match ($share->rule) {
                CostShareRule::NoCharge => 0.0,
                CostShareRule::Copay, CostShareRule::DeductibleThenCopay => $afterDeductible > 0 ? min((float) $share->copay, $afterDeductible) : 0.0,
                CostShareRule::Coinsurance, CostShareRule::DeductibleThenCoinsurance => $afterDeductible * $share->coinsuranceRate($coinsurancePct),
            };

            $paid = round(min($owed, $remainingOop), 2);
            $credited = min($toDeductible, $paid);

            $memberDed[$m] += $credited;
            $famDed += $credited;
            $memberOop[$m] += $paid;
            $famOop += $paid;
            $medical += $paid;
            $paidByNeed[$position] = ($paidByNeed[$position] ?? 0.0) + $paid;

            // The first month a deductible is met — this person's own (in a
            // household of one, or when it is embedded) or the family's.
            $deductibleMet = (! $family && $memberDed[$m] >= $dedInd - 0.005)
                || ($family && $embedded && $memberDed[$m] >= $dedEmb - 0.005)
                || ($family && $famDed >= $dedFam - 0.005);
            if ($deductibleMonth === null && $credited > 0 && $deductibleMet) {
                $deductibleMonth = $month;
            }
            // Likewise the first month a maximum is reached; the per-person
            // maximum applies under family coverage too.
            $oopMet = $memberOop[$m] >= $oopInd - 0.005 || ($family && $famOop >= $oopFam - 0.005);
            if ($oopMonth === null && $paid > 0 && $oopMet) {
                $oopMonth = $month;
            }
        }

        $lines = [];
        foreach ($facts as $position => $fact) {
            ['count' => $count, 'price' => $price, 'share' => $share, 'member' => $m] = $fact;
            if ($count === 0) {
                continue;
            }
            $lines[] = HealthNeedCost::make(
                $fact['id'],
                $m,
                $fact['memberName'],
                $fact['name'],
                $fact['service'],
                $count,
                $price,
                $price * $count,
                $paidByNeed[$position] ?? 0.0,
                $share->rule !== CostShareRule::NotCovered,
            );
        }

        return [
            'medical' => round($medical, 2),
            'outside' => round($outside, 2),
            'dental_vision' => round($dentalVision, 2),
            'deductible_month' => $deductibleMonth,
            'oop_month' => $oopMonth,
            'lines' => $lines,
        ];
    }
}
