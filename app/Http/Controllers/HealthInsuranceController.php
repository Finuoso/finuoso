<?php

namespace App\Http\Controllers;

use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Http\Controllers\Concerns\BuildsHealthContext;
use App\Models\HealthComparison;
use App\Services\HealthCostCurveSampler;
use App\Services\HealthPlanCostCalculator;
use App\Services\HealthScenarioRunner;
use App\Services\HealthTrackedSpendReader;
use App\Services\HealthYearSimulator;
use App\Support\HealthCurveQuery;
use App\Support\HealthOutlay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The three health-insurance tabs. The Overview answers which plan to pick and
 * is reachable with no comparison at all; Plans and Care estimate edit one, so
 * they require it. See the tabs rule in docs/health-insurance-rules.md.
 */
class HealthInsuranceController extends Controller
{
    use BuildsHealthContext;

    /**
     * The answer, and below it the two charts that explain it: the break-even
     * curve (how the answer moves as care grows — its default view; the rest
     * are fetched from curve()) and the multi-year outlay (how it moves once
     * the HSA has had years to grow).
     */
    public function index(HealthPlanCostCalculator $calculator, HealthCostCurveSampler $sampler, HealthScenarioRunner $runner, ?HealthComparison $comparison = null): View
    {
        $context = $this->healthContext($calculator, $comparison);
        $comparison = $context['comparison'];
        $result = $context['result'];
        $charted = $result !== null && ! $result->isEmpty();
        $curveQuery = $charted ? HealthCurveQuery::defaultFor($comparison) : null;

        return view('health-insurance.index', $context + [
            'curve' => $charted ? $sampler->curve($comparison, $result, $curveQuery) : null,
            'curveQuery' => $curveQuery,
            'scenarios' => $charted ? $runner->run($comparison, $result) : null,
            'outlay' => $charted ? HealthOutlay::project($comparison, $result) : null,
        ]);
    }

    /**
     * One break-even curve as JSON — the Overview renders only its default
     * and fetches the others as its controls ask for them. A person or need
     * from another comparison is a 404, as is a choice with nothing to draw.
     */
    public function curve(Request $request, HealthPlanCostCalculator $calculator, HealthCostCurveSampler $sampler, HealthComparison $comparison): JsonResponse
    {
        $this->ownedComparison($comparison);
        $input = $request->validate([
            'driver' => ['required', Rule::in([HealthCurveQuery::CARE, HealthCurveQuery::BILL, HealthCurveQuery::NEED])],
            'member' => ['nullable', 'integer'],
            'need' => ['nullable', 'integer', 'required_if:driver,'.HealthCurveQuery::NEED],
            'service' => ['nullable', Rule::in(array_map(fn (HealthService $service) => $service->value, HealthCurveQuery::BILL_SERVICES))],
            'base' => ['nullable', Rule::enum(HealthUsageLevel::class)],
        ]);

        $comparison->load(['plans', 'members.needs.prices', 'coverageOptions.assignments']);
        $member = isset($input['member']) ? (int) $input['member'] : null;
        abort_if($member !== null && ! $comparison->members->contains('id', $member), 404);
        abort_if(isset($input['need']) && ! $comparison->members->flatMap->needs->contains('id', (int) $input['need']), 404);

        $query = match ($input['driver']) {
            HealthCurveQuery::CARE => HealthCurveQuery::care($member),
            HealthCurveQuery::NEED => HealthCurveQuery::need((int) $input['need']),
            default => HealthCurveQuery::bill(
                isset($input['service']) ? HealthService::from($input['service']) : null,
                $member,
                isset($input['base']) ? HealthUsageLevel::from($input['base']) : null,
            ),
        };

        $curve = $sampler->curve($comparison, $calculator->compare($comparison), $query);
        abort_if($curve === null, 404);

        return response()->json($curve->toArray());
    }

    /**
     * The simulation, as JSON: asked for by the Overview's Run button rather
     * than drawn with the page, since a run is a thousand years of every plan.
     * The answer is cached against the comparison's fingerprint, so pressing
     * it again — or reloading — costs nothing until something changes.
     */
    public function simulation(HealthYearSimulator $simulator, HealthComparison $comparison): JsonResponse
    {
        $this->ownedComparison($comparison);
        $comparison->load(['plans', 'members.needs.prices', 'scenarios.member', 'coverageOptions.assignments']);
        $outcome = $simulator->run($comparison);
        abort_if($outcome === null, 404);

        return response()->json($outcome->toArray());
    }

    public function plans(HealthPlanCostCalculator $calculator, HealthComparison $comparison): View
    {
        return view('health-insurance.plans', $this->healthContext($calculator, $comparison));
    }

    public function care(HealthPlanCostCalculator $calculator, HealthTrackedSpendReader $tracked, HealthComparison $comparison): View
    {
        $context = $this->healthContext($calculator, $comparison);

        return view('health-insurance.care', $context + ['trackedSpend' => $tracked->for($context['comparison'])]);
    }
}
