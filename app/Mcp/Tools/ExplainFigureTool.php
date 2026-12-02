<?php

namespace App\Mcp\Tools;

use App\Explain\ExplainContext;
use App\Explain\ExplainRegistry;
use App\Models\HealthComparison;
use App\Models\InsuranceScenario;
use App\Models\RetirementAccount;
use App\Support\HealthCoverageChoice;
use App\Support\UnknownName;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

/**
 * "Show my math" for an assistant: how Finuoso reached one of its figures, so
 * the model cites Finuoso's working rather than inventing its own. Each answer
 * is the explainer's Explanation, the value object the page's modal draws
 * (docs/explain-rules.md) — it narrates a computed figure and never recomputes.
 *
 * **A record is named, never numbered.** Three explainers take one by id (an
 * account, a scenario, a comparison and its plan); an assistant holds names, so
 * this tool looks each up among the user's own and hands the explainer the id
 * its rules() expect, and an unknown name answers with the names there are.
 * Left unnamed, the explainer's own default applies, which is the page's.
 * `retirement.simulation` is excluded for good: it runs the Monte Carlo, which
 * stays off this server.
 *
 * Its keys span three areas, so the tool is listed under any of their scopes
 * and the key asked for is checked against its own.
 */
class ExplainFigureTool extends ReadTool
{
    public const SCOPE = 'read:retirement';

    /** key => the scope that covers the figure it explains */
    public const KEYS = [
        'retirement.health' => 'read:retirement',
        'retirement.required-pot' => 'read:retirement',
        'retirement.sustainable-spend' => 'read:retirement',
        'retirement.projected-pot' => 'read:retirement',
        'retirement.allocation' => 'read:retirement',
        'debt.payoff-order' => 'read:debts',
        'insurance.needed' => 'read:insurance',
        'health.care-cost' => 'read:insurance',
    ];

    protected string $name = 'explain_figure';

    protected string $title = 'Explain a figure';

    protected string $description = <<<'MARKDOWN'
        Returns how Finuoso calculated one of its figures: the answer, a one-line
        summary, the working as labelled rows, what would move the figure, its
        caveats and its sources. `key` names the figure:
        - retirement.health (the retirement health score), retirement.required-pot,
          retirement.sustainable-spend, retirement.projected-pot;
        - retirement.allocation: the stocks/bonds/cash mix of the whole portfolio, or
          of the retirement account named in `account`;
        - debt.payoff-order: why the debts clear in their order;
        - insurance.needed: the life-insurance need in `year` for the scenario named in
          `scenario`;
        - health.care-cost: what the plan (or stored coverage option) named in `plan`
          costs at a `level` of care, in the comparison named in `comparison`.
        A record left unnamed is the one Finuoso's own page opens on. `explanation` is
        null when the user has not entered enough for the figure to exist.
    MARKDOWN;

    public static function scopes(): array
    {
        return array_values(array_unique(self::KEYS));
    }

    public function answer(Request $request): array
    {
        $input = $request->validate([
            'key' => ['required', Rule::in(array_keys(self::KEYS))],
            'account' => ['nullable', 'string', 'max:255'],
            'scenario' => ['nullable', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2200'],
            'comparison' => ['nullable', 'string', 'max:255'],
            'plan' => ['nullable', 'string', 'max:255'],
            'level' => ['nullable', 'in:low,medium,high'],
        ]);
        $key = $input['key'];

        if (! $request->user()->tokenCan(self::KEYS[$key])) {
            throw new ToolRefusal('This connection was not granted the '.self::KEYS[$key].' scope, so it may explain only: '.implode(', ', $this->grantedKeys($request)).'.');
        }

        $registry = app(ExplainRegistry::class);
        $explainer = $registry->available()[$key] ?? null;

        if ($explainer === null) {
            throw new ToolRefusal('That figure belongs to a part of Finuoso the user has turned off.');
        }

        $explanation = $explainer->explain(new ExplainContext($request->user(), $this->ids($key, $input)));

        return ['explanation' => $explanation?->toArray()];
    }

    /**
     * The names asked for, as the ids the explainer's rules() take.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function ids(string $key, array $input): array
    {
        return match ($key) {
            'retirement.allocation' => [
                'account' => $this->named(RetirementAccount::forUser()->orderBy('name')->get(), $input['account'] ?? null, 'retirement account')?->id,
            ],
            'insurance.needed' => [
                'scenario' => $this->named(InsuranceScenario::forUser()->orderBy('name')->get(), $input['scenario'] ?? null, 'scenario')?->id,
                'year' => $input['year'] ?? null,
            ],
            'health.care-cost' => $this->healthIds($input),
            default => [],
        };
    }

    /**
     * A plan is named within its comparison; a stored coverage option is a
     * choice too, keyed negatively (HealthCoverageChoice), and named the same way.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function healthIds(array $input): array
    {
        // The explainer's own default, needed here too: a plan is only a name
        // within a comparison, so the comparison is resolved even when unnamed.
        $comparisons = HealthComparison::forUser()->orderByDesc('plan_year')->orderBy('name')->get();
        $comparison = $this->named($comparisons, $input['comparison'] ?? null, 'comparison') ?? $comparisons->first();

        $plan = null;
        if ($comparison !== null && ($input['plan'] ?? null) !== null) {
            $comparison->load(['plans', 'members', 'coverageOptions.assignments']);
            $choices = collect(HealthCoverageChoice::forComparison($comparison));
            $plan = $choices->search(fn (HealthCoverageChoice $c) => mb_strtolower($c->name) === mb_strtolower($input['plan']));

            if ($plan === false) {
                throw new UnknownName('plan', $input['plan'], $choices->map(fn ($c) => $c->name)->values()->all());
            }
        }

        return ['comparison' => $comparison?->id, 'plan' => $plan, 'level' => $input['level'] ?? null];
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $records
     * @return T|null
     */
    private function named(Collection $records, ?string $name, string $kind)
    {
        if ($name === null || $name === '') {
            return null;
        }

        return $records->first(fn ($r) => mb_strtolower($r->name) === mb_strtolower($name))
            ?? throw new UnknownName($kind, $name, $records->pluck('name')->all());
    }

    /** @return list<string> the keys this connection may ask for */
    private function grantedKeys(Request $request): array
    {
        return array_keys(array_filter(self::KEYS, fn (string $scope) => $request->user()->tokenCan($scope)));
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->enum(array_keys(self::KEYS))->required(),
            'account' => $schema->string()->description('retirement.allocation: a retirement account\'s name.'),
            'scenario' => $schema->string()->description('insurance.needed: a life-insurance scenario\'s name.'),
            'year' => $schema->integer()->description('insurance.needed: the year of death to explain; default this year.'),
            'comparison' => $schema->string()->description('health.care-cost: a health comparison\'s name.'),
            'plan' => $schema->string()->description('health.care-cost: a plan or coverage option\'s name.'),
            'level' => $schema->string()->enum(['low', 'medium', 'high'])->description('health.care-cost: the level of care; default medium.'),
        ];
    }

    /** @return array<string, mixed> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'explanation' => $schema->object([
                'key' => $schema->string(),
                'kind' => $schema->string(),
                'title' => $schema->string(),
                'answer_label' => $schema->string(),
                'answer' => $schema->string(),
                'summary' => $schema->string(),
                'working_heading' => $schema->string()->nullable(),
                'rows' => $schema->array()->items($schema->object()),
                'moves_this' => $schema->string(),
                'rule_line' => $schema->string()->nullable(),
                'caveats' => $schema->array()->items($schema->string()),
                'sources' => $schema->array()->items($schema->string()),
                'as_of' => $schema->string()->nullable(),
            ])->nullable(),
        ];
    }
}
