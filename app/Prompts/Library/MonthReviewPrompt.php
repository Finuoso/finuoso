<?php

namespace App\Prompts\Library;

use App\Guidance\Channel;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Prompts\Prompt;
use App\Prompts\PromptMessage;
use App\Support\UserClock;
use Carbon\Carbon;

/**
 * A month has closed and is tracked: offer the budget review walk-through.
 *
 * An occasion, not a condition, by docs/prompt-rules.md's test: reviewing a
 * month writes nothing, so nothing in the data could ever say it has been
 * done, and a guidance rule would have no way to go quiet. The occurrence is
 * the month ('2026-10'), so each month is offered once and answering October
 * says nothing about November.
 *
 * Only once the month is tracked, since an untracked month has nothing to
 * walk through, and that gap is TrackLastMonthRule's to raise.
 */
class MonthReviewPrompt extends Prompt
{
    public function key(): string
    {
        return 'month-review';
    }

    public function occurrence(User $user): ?string
    {
        $month = $this->month();

        return TrackingEntry::forUser()->where('year', $month->year)->where('month', $month->month)->exists()
            ? $month->format('Y-m')
            : null;
    }

    public function message(User $user): PromptMessage
    {
        $month = $this->month();
        $name = $month->format('F');

        return new PromptMessage(
            title: "{$name} is tracked. Review it?",
            body: "A few short screens: how {$name} went, where the year is running over, and what it means for next year's budget. Nothing is changed by walking through.",
            ctaLabel: "Walk through {$name}",
            ctaUrl: route('reports.budget.walkthrough', ['year' => $month->year, 'month' => $month->month]),
        );
    }

    /** In the digest too: a month to review is the occasion most worth a quiet reader's inbox. */
    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    /** After the welcome, which a new account should meet first. */
    public function priority(): int
    {
        return 50;
    }

    /** The month that has most recently closed. */
    private function month(): Carbon
    {
        return UserClock::today()->startOfMonth()->subMonth();
    }
}
