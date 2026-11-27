<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsInsuranceContext;
use App\Models\InsuranceScenario;
use App\Services\InsuranceNeedsProjector;
use Illuminate\View\View;

class LifeInsuranceController extends Controller
{
    use BuildsInsuranceContext;

    /**
     * The overview: Outlook, the coverage chart, what makes up the need, and how
     * every policy plan measures against it. Read-only — the line items are
     * edited on needs(), the plans on the policy-plans page.
     */
    public function index(InsuranceNeedsProjector $projector, ?InsuranceScenario $scenario = null): View
    {
        return view('insurance.index', $this->insuranceContext($projector, $this->ownedScenario($scenario)));
    }

    /**
     * The drill-down: the year-by-year grid and the line-item editing that goes
     * with it. Always scenario-scoped, so unlike index() there is no
     * fall-back-to-the-first-scenario case.
     */
    public function needs(InsuranceNeedsProjector $projector, InsuranceScenario $scenario): View
    {
        return view('insurance.needs', $this->insuranceContext($projector, $this->ownedScenario($scenario)));
    }
}
