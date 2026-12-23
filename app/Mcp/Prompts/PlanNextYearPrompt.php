<?php

namespace App\Mcp\Prompts;

use App\Support\UserClock;
use App\Support\YearParam;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * Next year's budget talked through from the reports that plan it: where this
 * year lands, the Next-Year Planner's suggestions and how well past budgets
 * predicted their years. Every report is read from the year before the one
 * being planned, as the Planner report itself is.
 *
 * It writes nothing and cannot: the budget is made in Finuoso's own wizard,
 * whose address the prompt carries so the conversation ends there.
 */
class PlanNextYearPrompt extends GuidedPrompt
{
    public const SCOPES = ['read:budget'];

    protected string $name = 'plan_next_year';

    protected string $title = 'Plan next year\'s budget';

    protected string $description = <<<'MARKDOWN'
        Talks through a budget for the coming year from Finuoso's reports: where the
        current year is heading and what it leaves over, the Next-Year Planner's suggested
        figure for each line and why, and how closely past budgets matched their years.
        Nothing is saved; the budget itself is made in Finuoso's planning wizard.
    MARKDOWN;

    /** @return list<Argument> */
    public function arguments(): array
    {
        return [
            new Argument('year', 'The year to plan. Defaults to next year.'),
        ];
    }

    protected function steps(Request $request): string
    {
        $input = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:1901', 'max:'.YearParam::max()],
        ]);
        $year = isset($input['year']) ? (int) $input['year'] : (int) UserClock::today()->year + 1;
        $from = $year - 1;
        $wizard = route('budget.plan.start', ['year' => $year]);

        return <<<TEXT
            Help me plan my {$year} budget, using Finuoso. Every report below is read from {$from}.

            1. Call `year_end_forecast` with year {$from}. Tell me where {$from} is heading and
               what it leaves over, and which lines are furthest from plan.
            2. Call `next_year_plan` with year {$from}. Go through its suggested figure for each
               line with the sentence that explains it, starting with the lines it flags.
            3. Call `plan_accuracy` with year {$from}. Tell me which lines have run over or under
               budget every year, so we know which suggestions to question.

            Then help me decide the figures I want to change. Finuoso saves a budget only through
            its own planning wizard, at {$wizard}; when we are done, point me there rather than
            treating the plan as saved.
            TEXT;
    }
}
