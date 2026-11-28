<?php

namespace App\Explain\Explainers;

use App\Enums\CostShareRule;
use App\Enums\HealthUsageLevel;
use App\Explain\ExplainContext;
use App\Explain\Explainer;
use App\Explain\Explanation;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Explain\ExplanationRowRole;
use App\Models\HealthComparison;
use App\Modules\HealthInsuranceModule;
use App\Services\HealthPlanCostCalculator;
use App\Support\Data\IrsHealthLimits;
use App\Support\HealthCoverageChoice;
use App\Support\HealthEnrollment;

/**
 * What the household would pay toward its own care under one coverage choice
 * — one plan for everyone, or a mix — at one level — the "care" figure under each total on the health-insurance Overview.
 *
 * A **Receipt**, one row per care need: what that need cost the household once
 * the plan's deductible, copays, coinsurance and out-of-pocket maximum had
 * their say, in the order the year's claims were adjudicated. The rows are
 * HealthPlanEstimate::$lines, the calculator's own per-need totals, read back
 * and never recomputed — so the cap that stops the later claims shows up as
 * smaller rows, not as a correction somebody has to trust.
 *
 * The net cost beside it gets no link: the breakdown card it sits on already
 * is that receipt, premiums and tax savings and all (explain-rules.md, "What
 * does not get a link").
 */
class HealthCareCostExplainer extends Explainer
{
    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public function __construct(private HealthPlanCostCalculator $calculator) {}

    public function key(): string
    {
        return 'health.care-cost';
    }

    public function module(): ?string
    {
        return HealthInsuranceModule::KEY;
    }

    public function title(): string
    {
        return 'What you would pay toward care';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Receipt;
    }

    public function rules(): array
    {
        return [
            'comparison' => ['nullable', 'integer'],
            'plan' => ['nullable', 'integer'],
            'level' => ['nullable', 'in:low,medium,high'],
        ];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        // forUser(): another user's id simply matches nothing and reads as
        // "nothing to explain", which the controller turns into a 404.
        $comparisonId = $context->int('comparison');
        $comparison = HealthComparison::forUser()
            ->when($comparisonId !== null, fn ($q) => $q->whereKey($comparisonId))
            ->orderByDesc('plan_year')->orderBy('name')
            ->with(['plans', 'members.needs.prices', 'coverageOptions.assignments'])
            ->first();

        // "plan" names a coverage choice: a plan's id for everyone on it, a
        // stored mix's id negated (HealthCoverageChoice).
        $choices = $comparison === null ? [] : HealthCoverageChoice::forComparison($comparison);
        $choice = $choices[$context->int('plan') ?? array_key_first($choices) ?? 0] ?? null;

        if ($comparison === null || $choice === null) {
            return null;
        }

        $level = HealthUsageLevel::tryFrom((string) $context->string('level')) ?? HealthUsageLevel::Medium;
        $needs = $comparison->members->flatMap(fn ($member) => $member->needs->each->setRelation('member', $member))->values();
        $estimate = $this->calculator->estimateChoice(
            $comparison, $choice, $needs, $level, IrsHealthLimits::forYear($comparison->plan_year),
        );
        $planFor = fn (int $memberId) => collect($choice->enrollments)->first(fn (HealthEnrollment $e) => $e->covers($memberId))?->plan;
        $split = count($choice->enrollments) > 1;

        $rows = [];
        foreach ($estimate->lines as $line) {
            $plan = $planFor($line->memberId);
            $share = $plan->costShares()->for($line->service);
            $rows[] = new ExplanationRow(
                label: $line->member.' · '.$line->name,
                value: $this->money($line->paid),
                role: ExplanationRowRole::Add,
                amount: $line->paid,
                note: $line->count.' × '.$this->money($line->unitCost).' billed'.($split ? ' under '.$plan->name : '').' — '
                    .($share->rule === CostShareRule::NotCovered
                        ? 'not covered by the plan, so paid in full.'
                        : lcfirst($share->describe((float) $plan->coinsurance_pct)).'.'),
            );
        }

        if ($rows === []) {
            return null;
        }

        foreach ([
            [$estimate->deductibleMetMonth, 'A deductible was met in'],
            [$estimate->oopMaxMetMonth, 'The out-of-pocket maximum was reached in'],
        ] as [$month, $phrase]) {
            if ($month !== null) {
                $rows[] = new ExplanationRow(label: $phrase.' '.self::MONTHS[$month], value: '', role: ExplanationRowRole::Plain);
            }
        }

        $answer = $estimate->careCost();

        return (new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Your share of care under '.$choice->name.' in a '.strtolower($level->label()).' year',
            answer: $this->money($answer),
            answerAmount: $answer,
            summary: 'We spread each kind of care evenly across '.$comparison->plan_year.', run every visit and fill through '
                .($split ? 'the rules of the plan each person is on' : $choice->name.'\'s rules').' in date order, and add up what you would pay for each.',
            rows: $rows,
            movesThis: 'More care, or care priced higher, raises it until the out-of-pocket maximum stops it; a lower deductible or copay lowers it.',
            caveats: [
                'Order matters for "deductible, then copay" care: a prescription filled before the deductible is met costs its full price, one filled after costs the copay.',
                'Care the plan does not cover — dental, vision, anything marked not covered — is paid in full and never counts toward the maximum.',
                'Before any HSA, FSA or HRA pays it back; those are on the breakdown card.',
            ],
            inputs: ['comparison' => $comparison->id, 'plan' => $choice->id, 'level' => $level->value],
        ))->folded();
    }
}
