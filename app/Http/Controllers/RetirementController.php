<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsRetirementContext;
use App\Http\Controllers\Concerns\ValidatesAllocations;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Services\RetirementAxis;
use App\Services\RetirementMonteCarlo;
use App\Services\RetirementProjector;
use App\Services\RetirementSpendEstimator;
use App\Services\RetirementStrategyApplier;
use App\Support\CurrentUser;
use App\Support\Glidepath;
use App\Support\MarketAssumptions;
use App\Support\NumericInput;
use App\Support\RetirementSpendDerivation;
use App\Support\UserClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class RetirementController extends Controller
{
    use BuildsRetirementContext, ValidatesAllocations;

    /**
     * The step both simulation handles are rounded to before the engine runs.
     *
     * Coarse enough that one caller's reachable key space is small, fine enough
     * that a reader dragging a slider still sees the fan move: at $25 a
     * contribution handle covering $0–$5,000 has 200 positions, which is about
     * what the axis grid offers anyway. Spend is stepped wider because it is
     * read monthly but spent annually, so $50 here is $600 of yearly spend —
     * still below the resolution the percentile fan can honestly distinguish.
     *
     * See simulation() for why this is applied to the input rather than to the
     * cache key.
     */
    private const SIMULATION_CONTRIBUTION_STEP = 25.0;

    private const SIMULATION_SPEND_STEP = 50.0;

    /**
     * The Overview: where the situation stands and what the strategies would do
     * about it. Read-only apart from the situation form itself.
     */
    public function index(RetirementProjector $projector, RetirementAxis $axis): View
    {
        return view('retirement.index', $this->retirementContext($projector, $axis));
    }

    /**
     * The Accounts tab. Split off the Overview when the planner became three
     * tabs: the accounts are *inputs*, and mixing a table you edit into the
     * page you read the answer from is what the debt advisor's tabs rule
     * separates for the same reason.
     */
    public function accounts(RetirementProjector $projector, RetirementAxis $axis): View
    {
        return view('retirement.accounts', $this->retirementContext($projector, $axis) + [
            // Only the account modal's picker needs these, and only this tab
            // carries that modal — the same scope the controller validates
            // against, so the two cannot disagree about what is on offer.
            'categories' => Category::forUser()->moneyOut()->ordered()->get(),
        ]);
    }

    public function updatePlan(Request $request): RedirectResponse
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['target_amount']));

        $validator = Validator::make($request->all(), [
            'birth_date' => ['required', 'date', 'before:'.UserClock::today()->toDateString()],
            'target_retirement_age' => ['required', 'integer', 'min:30', 'max:100'],
            // Above the retirement age, or the horizon ends before the money
            // starts coming out and the drawdown half has nothing to draw.
            'life_expectancy' => ['required', 'integer', 'min:40', 'max:120', 'gt:target_retirement_age'],
            // Nullable, and blank is the *ordinary* answer: left empty, the
            // target is the pot the drawdown needs, worked out from what the
            // user plans to spend. A figure here is them overriding that with
            // one of their own. See the derived-target rule.
            'target_amount' => ['nullable', 'numeric', 'gt:0', 'max:99999999999'],
            'spend_growth_pct' => ['required', 'numeric', 'min:0', 'max:20'],
            // `sometimes`, so a caller posting the older form keeps the rate
            // the plan has (15% for a new one). See the retirement-tax rule.
            'retirement_tax_rate_pct' => ['sometimes', 'numeric', 'min:0', 'max:60'],
            // Blank is the ordinary answer and means "no change at
            // retirement" — see RetirementPlan::drawdownMix.
        ] + $this->allocationRules('post_retirement_allocation'), [
            'birth_date.before' => 'The birth date must be a date before today.',
            'life_expectancy.gt' => 'Plan for living past the age you retire at.',
        ]);

        $validator->after(fn ($validator) => $this->checkAllocationSum(
            $validator,
            $request->input('post_retirement_allocation'),
            'post_retirement_allocation',
            'The after-retirement stocks, bonds and cash shares must add up to 100%.',
        ));

        $validated = $validator->validate();

        // The "Use recommended" button is a second submit on the same form, so
        // that clearing an override costs no round trip and cannot be confused
        // with typing a zero — which validation refuses anyway.
        $validated['target_amount'] = $request->input('target_source') === 'derived'
            ? null
            : ($validated['target_amount'] ?? null);

        $validated = $this->normalizedAllocation($validated, 'post_retirement_allocation');

        RetirementPlan::query()->updateOrCreate(
            ['user_id' => CurrentUser::id()],
            $validated,
        );

        return redirect()->route('retirement.index')->with('status', 'Plan saved.');
    }

    /**
     * Commit the modeling chart — **both** sliders, in one write.
     *
     * The chart composes one curve out of two handles, so a reader drags them
     * together until it looks right. It used to carry two buttons and two
     * forms, and each committed half the picture: saving the contribution
     * reloaded the page, which reset the spend handle to the stored figure and
     * silently discarded the other half of what had just been decided. One
     * curve, one commit.
     *
     * **Each half is written only if it actually changed, and that is a
     * correctness rule rather than an optimization.** Committing a spend clears
     * `spend_derivation` — deliberately, per the spend rule — so re-writing an
     * unchanged spend would destroy the guided worksheet's working every time
     * somebody nudged only the contribution slider, which is the same class of
     * silent loss this method exists to fix, arrived at from the other side.
     * The contribution half is skipped for a quieter reason: spreadContribution()
     * hands its rounding remainder to the last account, so re-splitting an
     * unchanged total can shuffle a cent between accounts for no reason.
     *
     * Contributions live on the accounts, not on the situation, so that half is
     * a split rather than a single write — through the same
     * RetirementStrategyApplier::spreadContribution() an applied strategy uses,
     * so the figure lands the same way whichever surface committed it.
     *
     * **The guided worksheet rides this commit rather than having one of its
     * own.** It used to post its own PUT and redirect, which reset the
     * contribution handle and threw away the other half of the exploration —
     * the very defect this method exists to fix, surviving in a third door. It
     * now stages its rows onto this form, and they arrive here under the field
     * names it already used. When they are present the **posted total is
     * ignored** and the figure is the rows' own sum, which is the estimator's
     * standing rule: a page that miscounts cannot write a figure its own rows
     * disagree with.
     */
    public function updateModel(
        Request $request,
        RetirementStrategyApplier $applier,
        RetirementSpendEstimator $estimator,
    ): RedirectResponse {
        $request->merge(NumericInput::sanitizeFields(
            $request->all(),
            ['monthly_contribution', 'retirement_spend_monthly'],
        ));

        $validated = $request->validate([
            // Nullable rather than required: a user with no accounts has no
            // contribution handle to post, and the form omits the field.
            'monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'retirement_spend_monthly' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            // The staged worksheet, absent on an ordinary slider commit. Field
            // names and rules are the guided modal's own, carried over verbatim
            // from the endpoint it used to post to, so FormData serializes its
            // rows and Laravel validates them with no bespoke parsing at either
            // end — the reason they were shaped this way in the first place.
            'rows' => ['nullable', 'array', 'min:1'],
            'rows.*.group' => ['required', 'string', 'max:120'],
            'rows.*.planned' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'source' => ['required_with:rows', 'string', 'max:16'],
            'source_year' => ['nullable', 'integer', 'min:1900', 'max:2200'],
            // Same bounds as updatePlan's own rule: the worksheet's inflation
            // box is a second door onto that one field, not a second field.
            'spend_growth_pct' => ['required_with:rows', 'numeric', 'min:0', 'max:20'],
        ]);

        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return redirect()->route('retirement.index')
                ->withErrors(['retirement_spend_monthly' => 'Set your situation before saving this.']);
        }

        $accounts = RetirementAccount::forUser()->orderBy('name')->get();
        // ?? null rather than a bare lookup: a `nullable` field that was never
        // posted at all is absent from validated(), which is exactly the
        // no-accounts case the rule is nullable for.
        $contribution = ($validated['monthly_contribution'] ?? null) === null
            ? null
            : round((float) $validated['monthly_contribution'], 2);

        if ($contribution !== null && $accounts->isEmpty()) {
            return redirect()->route('retirement.accounts')
                ->withErrors(['monthly_contribution' => 'Add an account before setting a contribution.']);
        }

        $estimate = $this->stagedEstimate($validated);

        // The rows win over the handle. They are the same figure — the browser
        // pushes their sum onto the slider before this is posted — but reading
        // the derivation's own total means the stored figure is the one its
        // rows add up to even if the two ever drift, and total() is the single
        // definition of that sum rather than a second one written out here.
        $spend = $estimate === null
            ? round((float) $validated['retirement_spend_monthly'], 2)
            : $estimate['derivation']->total();

        $changes = $this->modelChanges($plan, $accounts, $contribution, $spend, $estimate !== null);

        if (! $changes['contribution']['changed'] && ! $changes['spend']['changed']) {
            return redirect()->route('retirement.index')->with('status', 'Nothing to change.');
        }

        $targets = $changes['contribution']['changed'] && $contribution !== null
            ? $applier->spreadContribution($contribution, $accounts)
            : [];

        DB::transaction(function () use ($accounts, $targets, $changes, $plan, $spend, $estimate, $estimator) {
            foreach ($accounts as $account) {
                if (isset($targets[$account->id])) {
                    $account->monthly_contribution = round($targets[$account->id], 2);
                    $account->save();
                }
            }

            if (! $changes['spend']['changed']) {
                return;
            }

            // A worksheet *replaces* the working; a bare handle move clears it.
            // Both go through one branch each so the derivation is never left
            // describing a figure it no longer explains — see the spend rule.
            if ($estimate !== null) {
                $estimator->commit(
                    $plan,
                    $estimate['source'],
                    $estimate['source_year'],
                    $estimate['rows'],
                    $estimate['growth'],
                );

                return;
            }

            $plan->forceFill([
                'retirement_spend_monthly' => $spend,
                'spend_derivation' => null,
            ])->save();
        });

        return redirect()->route('retirement.index')->with(
            'status',
            match (true) {
                $changes['contribution']['changed'] && $changes['spend']['changed'] => 'Contribution and retirement spending saved.',
                $changes['contribution']['changed'] => 'Contribution saved.',
                default => 'Retirement spending saved.',
            },
        );
    }

    /**
     * What "Save these settings" would do, for the confirm modal.
     *
     * Both halves, each saying whether it changes anything — the modal renders
     * an unchanged half as a muted line rather than hiding it, so the reader can
     * see that the handle they did not move is not about to move. The
     * contribution rows come from the same spreadContribution() the write makes,
     * so the modal previews the exact arithmetic that would run rather than an
     * approximation of it.
     *
     * A GET rather than a server-rendered preview because both sliders move
     * client-side with no page reload: the values the modal must preview are
     * wherever the handles are at the moment it opens, which is the same reason
     * the spend worksheet fetches its seed on show.bs.modal.
     */
    public function modelPreview(
        Request $request,
        RetirementStrategyApplier $applier,
    ): JsonResponse {
        $validated = $request->validate([
            'monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'retirement_spend_monthly' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            // The staged worksheet, summarized rather than sent: the rows
            // themselves are a POST body's worth of data and the modal needs
            // only two facts about them — that they exist, and what rate they
            // carry. The commit gets the rows.
            'spend_source' => ['nullable', 'string', 'in:worksheet'],
            'spend_growth_pct' => ['nullable', 'numeric', 'min:0', 'max:20'],
        ]);

        $plan = RetirementPlan::forUser()->first();
        $accounts = RetirementAccount::forUser()->orderBy('name')->get();
        $fromWorksheet = ($validated['spend_source'] ?? null) === 'worksheet';

        // ?? null rather than a bare lookup: a `nullable` field that was never
        // posted at all is absent from validated(), which is exactly the
        // no-accounts case the rule is nullable for.
        $contribution = ($validated['monthly_contribution'] ?? null) === null
            ? null
            : round((float) $validated['monthly_contribution'], 2);
        $spend = round((float) $validated['retirement_spend_monthly'], 2);

        $changes = $this->modelChanges($plan, $accounts, $contribution, $spend, $fromWorksheet);
        $targets = $contribution === null ? [] : $applier->spreadContribution($contribution, $accounts);
        $derivation = $plan?->spendDerivation();

        $storedGrowth = $plan === null ? null : round((float) $plan->spend_growth_pct, 4);
        $stagedGrowth = ($validated['spend_growth_pct'] ?? null) === null
            ? null
            : round((float) $validated['spend_growth_pct'], 4);

        return response()->json([
            'contribution' => $changes['contribution'] + [
                'rows' => $accounts->map(fn (RetirementAccount $account) => [
                    'name' => $account->name,
                    'current' => round((float) $account->monthly_contribution, 2),
                    'target' => round($targets[$account->id] ?? (float) $account->monthly_contribution, 2),
                ])->values(),
            ],
            'spend' => $changes['spend'] + [
                // Named rather than merely done: the commit clears the
                // worksheet's working, and a reader who spent ten minutes in it
                // deserves to be told before the button rather than after.
                // False when a worksheet is staged — that working is being
                // *replaced*, and warning about losing what is about to be
                // written would talk the reader out of the better figure.
                'clears_derivation' => ! $fromWorksheet
                    && $changes['spend']['changed']
                    && (bool) $derivation?->isDerived(),
                'source_year' => $derivation?->sourceYear,
                'from_worksheet' => $fromWorksheet,
                // The one thing the worksheet can change that neither slider
                // shows: the rate the curve is drawn at. It is stated here
                // because the chart cannot redraw for it — d[] carries the
                // growth, so a rate the reader has not committed yet is a rate
                // the browser cannot compose against. See the model-commit rule.
                'growth' => [
                    'changed' => $fromWorksheet
                        && $stagedGrowth !== null
                        && $storedGrowth !== null
                        && abs($stagedGrowth - $storedGrowth) >= 0.00005,
                    'from' => $storedGrowth,
                    'to' => $stagedGrowth,
                ],
            ],
        ]);
    }

    /**
     * One course run against a thousand simulated markets, at the figures the
     * two sliders are sitting on right now.
     *
     * The one thing on this chart that round-trips. Everything else is affine in
     * both sliders, so `basis()` ships coefficients and the browser recomposes a
     * curve on every drag; a percentile of a distribution of paths is not a path
     * and is not affine in anything, so the fan is a set of fixed values that
     * belong to exactly the contribution and spend it was asked for. That is why
     * it is a button whose answer clears when a handle moves, rather than a
     * toggle. See the Monte Carlo rule in docs/retirement-rules.md.
     *
     * An unknown course key 404s, and so does another user's strategy — not by a
     * second ownership check but because the courses are built from
     * `RetirementStrategy::forUser()` and a foreign key simply never appears in
     * the list.
     */
    public function simulation(
        Request $request,
        RetirementProjector $projector,
        RetirementAxis $axis,
        RetirementMonteCarlo $monteCarlo,
    ): JsonResponse {
        $validated = $request->validate([
            'course' => ['required', 'string', 'max:64'],
            // The same two rules modelPreview() uses, for the same reason: these
            // are handle positions, not stored figures.
            'monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'retirement_spend_monthly' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ]);

        $plan = RetirementPlan::forUser()->first();

        abort_if($plan === null, 404);

        $accounts = RetirementAccount::forUser()->orderBy('name')->get();
        $strategies = RetirementStrategy::forUser()->orderBy('name')->get();
        $milestones = RetirementMilestone::forUser()->orderBy('sort_order')->orderBy('id')->get();

        $today = UserClock::today();

        $course = $axis->course(
            $validated['course'],
            $plan,
            $accounts,
            $strategies,
            $milestones,
            $projector->monthsToRetirement($plan, $today),
            $projector->monthsToDeath($plan, $today),
            $today,
        );

        abort_if($course === null, 404);

        // Both handles are quantized before the engine sees them, and the
        // rounded figures are what get echoed back below.
        //
        // The UI already snaps to the axis grid and memoizes per course, so
        // this changes nothing a reader does. What it bounds is a *caller*: the
        // two rules above are bare `numeric`, so walking cents would be a fresh
        // thousand-walk recompute and a fresh `cache` row per value — and that
        // table is MySQL here, and one /settings/status counts. At this step one
        // user's whole reachable key space is small.
        //
        // Done here rather than inside MonteCarloOutcome's cache key on
        // purpose: quantizing the key would answer a question that was not
        // asked, and the outcome carries no record of what it was run at.
        // Rounding the *input* keeps "what was asked" and "what was answered"
        // one sentence. It also stabilizes the fan across a small drag, since
        // the seed derives from the same fingerprint — which is the behaviour
        // the Monte Carlo rule's determinism paragraph wants.
        $contribution = self::quantize(
            ($validated['monthly_contribution'] ?? null) === null
                ? (float) $accounts->sum('monthly_contribution')
                : (float) $validated['monthly_contribution'],
            self::SIMULATION_CONTRIBUTION_STEP,
        );

        $spend = self::quantize(
            (float) $validated['retirement_spend_monthly'],
            self::SIMULATION_SPEND_STEP,
        );

        $outcome = $monteCarlo->run(
            $course,
            $accounts,
            $contribution,
            round($spend * 12, 2),
            $today->year,
        );

        return response()->json([
            'course' => $course->key,
            'label' => $course->label,
            'slot' => $course->slot,
            // Echoed back so the browser can drop a fan that landed after the
            // handles moved on, without having to remember what it asked for.
            'contribution' => $contribution,
            'spend' => $spend,
            // What the reader is told the fan was drawn from, in the same units
            // the situation form uses. One decimal: the current course reads σ
            // off an interpolation, and printing "10.31%" claims a precision
            // the curve it came from does not have.
            'volatility_pct' => round($course->volatility, 1),
            // The drawdown σ is its own number and always has been — a safer
            // allocation after retirement earns less and bounces less — but the
            // readout only ever quoted the first, which left the half of the fan
            // that matters most looking like it was drawn from the other.
            'drawdown_volatility_pct' => round($course->drawdownVolatility, 1),
            // What those σs were read off, when the course states it. Null is
            // the ordinary answer and means the figure came from the preset
            // curve instead, which the readout says in as many words rather than
            // leaving a derived number unattributed.
            'mix' => $course->mix?->shorthand(),
            'drawdown_mix' => $course->drawdownMix?->shorthand(),
            // Bundled, dated and cited rather than fetched — see the allocation
            // rule. asOf() exists precisely so a screen can say how old these
            // are instead of presenting them as timeless, and this is the screen
            // with the most reason to.
            'assumptions_as_of' => MarketAssumptions::asOf(),
            // Both sources, because a preset course rests on two assumptions and
            // the reader is owed both: the glide path decided *what mix* it
            // holds at their age, and the asset table decided what that mix
            // earns and how much it bounces. A course whose mix the user typed
            // themselves rests only on the second.
            'assumptions_source' => trim(MarketAssumptions::source().' '.Glidepath::source()),
            'final_age' => (int) $plan->life_expectancy,
        ] + $outcome->toArray());
    }

    /**
     * Which halves of the model a posted pair would actually move, compared at
     * the two decimal places both figures are stored to.
     *
     * One definition, read by the write and by its preview, so the modal cannot
     * describe a change the commit then declines to make.
     *
     * A **staged worksheet is itself a change to the spend half**, whatever the
     * total does. It rewrites the derivation, its `built_at` — which
     * `retirement-spend-stale` reads — and the inflation rate, so a reader who
     * only retyped the rate would otherwise be told there was nothing to save.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array<string, array<string, mixed>>
     */
    private function modelChanges(
        ?RetirementPlan $plan,
        Collection $accounts,
        ?float $contribution,
        float $spend,
        bool $estimateStaged = false,
    ): array {
        $currentContribution = round((float) $accounts->sum('monthly_contribution'), 2);
        $currentSpend = $plan?->retirement_spend_monthly === null
            ? null
            : round((float) $plan->retirement_spend_monthly, 2);

        return [
            'contribution' => [
                'changed' => $contribution !== null
                    && $accounts->isNotEmpty()
                    && abs($contribution - $currentContribution) >= 0.005,
                'from' => $currentContribution,
                'to' => $contribution,
            ],
            'spend' => [
                // A null stored spend is not a zero one, so anything posted
                // against it is a change — including $0, which is a statement.
                'changed' => $estimateStaged
                    || $currentSpend === null
                    || abs($spend - $currentSpend) >= 0.005,
                'from' => $currentSpend,
                'to' => $spend,
            ],
        ];
    }

    /**
     * The worksheet the model form is carrying, or null on a plain slider
     * commit.
     *
     * The derivation is built here rather than inside the transaction because
     * two callers need its total before anything is written: modelChanges(),
     * to decide whether the spend half moved, and the flash. `commit()` builds
     * an identical one from the same rows and remains the only writer.
     *
     * @param  array<string, mixed>  $validated
     * @return array{source: string, source_year: int|null, rows: list<array{group: string, planned: float}>, growth: float, derivation: RetirementSpendDerivation}|null
     */
    private function stagedEstimate(array $validated): ?array
    {
        $rows = $validated['rows'] ?? null;

        if (! is_array($rows) || $rows === []) {
            return null;
        }

        $normalized = array_map(fn (array $row) => [
            'group' => (string) $row['group'],
            'planned' => round((float) $row['planned'], 2),
        ], array_values($rows));

        $source = (string) ($validated['source'] ?? RetirementSpendDerivation::SOURCE_MANUAL);
        $sourceYear = ($validated['source_year'] ?? null) === null
            ? null
            : (int) $validated['source_year'];

        return [
            'source' => $source,
            'source_year' => $sourceYear,
            'rows' => $normalized,
            'growth' => (float) ($validated['spend_growth_pct'] ?? 0),
            'derivation' => RetirementSpendDerivation::make($source, $sourceYear, $normalized),
        ];
    }

    /**
     * The guided estimate's seeds, as JSON for the modal.
     *
     * A GET rather than data baked into the page, because the worksheet is a
     * dozen rows of arithmetic that most visits never open — and because it
     * reads tracked spend, which nothing else on this page needs.
     */
    public function spendEstimate(RetirementSpendEstimator $estimator): JsonResponse
    {
        return response()->json($estimator->seed(RetirementPlan::forUser()->first()));
    }

    /**
     * Round a figure to the nearest $step, never below zero.
     *
     * Both callers have already been validated `min:0`, so the clamp is belt
     * and braces rather than a second rule — but a negative contribution would
     * reach ProjectionState as a withdrawal, and that is worth not depending on
     * a validator two hundred lines away for.
     */
    private static function quantize(float $value, float $step): float
    {
        return round(max(0.0, round($value / $step) * $step), 2);
    }
}
