<?php

namespace App\Mcp\Tools;

use App\Explain\ExplainContext;
use App\Explain\ExplainRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

/**
 * "Show my math" for an assistant: how Finuoso reached one of its figures, so
 * the model cites Finuoso's working rather than inventing its own. Each answer
 * is the explainer's Explanation, the value object the page's modal draws
 * (docs/explain-rules.md) — it narrates a computed figure and never recomputes.
 *
 * **Only the keys that take no parameters.** The others identify their record
 * by id (an account, a scenario, a comparison and plan), and an assistant holds
 * names; they wait for a name lookup. `retirement.simulation` is excluded for
 * good: it runs the Monte Carlo, which stays off this server.
 *
 * Its keys span two areas, so the tool is listed under either scope and the
 * key asked for is checked against its own.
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
        'debt.payoff-order' => 'read:debts',
    ];

    protected string $name = 'explain_figure';

    protected string $title = 'Explain a figure';

    protected string $description = <<<'MARKDOWN'
        Returns how Finuoso calculated one of its figures: the answer, a one-line
        summary, the working as labelled rows, what would move the figure, its
        caveats and its sources. `key` names the figure: retirement.health (the
        retirement health score), retirement.required-pot, retirement.sustainable-spend,
        retirement.projected-pot, or debt.payoff-order (why the debts clear in their
        order). `explanation` is null when the user has not entered enough for the
        figure to exist.
    MARKDOWN;

    public static function scopes(): array
    {
        return array_values(array_unique(self::KEYS));
    }

    public function answer(Request $request): array
    {
        $key = $request->validate(['key' => ['required', Rule::in(array_keys(self::KEYS))]])['key'];

        if (! $request->user()->tokenCan(self::KEYS[$key])) {
            throw new ToolRefusal('This connection was not granted the '.self::KEYS[$key].' scope, so it may explain only: '.implode(', ', $this->grantedKeys($request)).'.');
        }

        $explainer = app(ExplainRegistry::class)->available()[$key] ?? null;
        $explanation = $explainer?->explain(new ExplainContext($request->user()));

        return ['explanation' => $explanation?->toArray()];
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
