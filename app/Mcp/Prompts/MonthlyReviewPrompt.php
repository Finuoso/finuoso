<?php

namespace App\Mcp\Prompts;

use App\Support\UserClock;
use App\Support\YearParam;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * One tracked month read the way Finuoso's own review walk-through reads it
 * (Month in Review, then Where to Focus), followed by what Finuoso suggests
 * next and what applied plans left to do.
 */
class MonthlyReviewPrompt extends GuidedPrompt
{
    public const SCOPES = ['read:budget'];

    protected string $name = 'monthly_review';

    protected string $title = 'Monthly review';

    protected string $description = <<<'MARKDOWN'
        Reviews one tracked month in Finuoso: how it compares with the budget, recent
        months and the same month last year, the spending lines furthest over budget for
        the year, and, where this connection can read them, Finuoso's suggested next steps,
        open follow-ups and savings goals.
    MARKDOWN;

    /** @return list<Argument> */
    public function arguments(): array
    {
        return [
            new Argument('year', 'The budget year. Defaults to the current year.'),
            new Argument('month', '1 to 12. Defaults to the latest month with tracking.'),
        ];
    }

    protected function steps(Request $request): string
    {
        $input = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:'.YearParam::max()],
            'month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = isset($input['year']) ? (int) $input['year'] : (int) UserClock::today()->year;
        $month = isset($input['month']) ? (int) $input['month'] : null;

        $which = $month === null
            ? "the latest month I have tracked in {$year}"
            : UserClock::today()->setDate($year, $month, 1)->format('F Y');
        $monthArgs = $month === null ? "year {$year}" : "year {$year} and month {$month}";

        $steps = [
            "Call `month_in_review` with {$monthArgs}. Tell me how the month compares with "
            .'its three yardsticks (a twelfth of the year\'s budget, my recent months, and the '
            .'same month last year), what was left over against each, and which lines were '
            .'furthest from them.',
            "Call `where_to_focus` with year {$year}. Name the spending lines furthest over "
            .'budget so far this year, in dollars, and what each remaining month can carry to '
            .'land on budget.',
        ];

        if ($this->holds($request, 'read:guidance')) {
            $steps[] = 'Call `next_steps` and list what Finuoso suggests I do next, then call '
                .'`follow_ups` and list anything still open from plans I applied.';
        }
        if ($this->holds($request, 'read:goals')) {
            $steps[] = 'Call `savings_goals` and say which goals are behind where they should be.';
        }

        return "Review {$which} with me, using Finuoso.\n\n"
            .collect($steps)->map(fn (string $step, int $i) => ($i + 1).'. '.$step)->implode("\n")
            ."\n\nEnd with a few sentences on how the month went overall.";
    }
}
