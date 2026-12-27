<?php

namespace App\Prompts\Library;

use App\Models\Category;
use App\Models\User;
use App\Prompts\Prompt;
use App\Prompts\PromptMessage;

/**
 * For a new account that is not on the first-run setup: go back to it, or, once
 * there are categories, on to Getting started.
 *
 * It does not greet. A new account lands on the setup, whose first screen is
 * the welcome, and no card is drawn there (the composer in AppServiceProvider);
 * finishing the setup answers this one (StarterSetupController). So it is met
 * only at a later sign-in, by someone who left the setup or went round it.
 *
 * Only for an account younger than `welcome_days`, so an account that predates
 * the feature is not treated as a newcomer. Not a substitute for
 * set-up-categories, which is guidance — persistent and not dismissible —
 * because an account with no categories cannot do anything else. That is also
 * why "Not now" is the only other answer an unfinished setup needs.
 */
class WelcomePrompt extends Prompt
{
    public function key(): string
    {
        return 'welcome';
    }

    public function occurrence(User $user): ?string
    {
        $cutoff = now()->subDays((int) config('finuoso.prompts.welcome_days'));

        return $user->created_at !== null && $user->created_at->greaterThanOrEqualTo($cutoff)
            ? ''
            : null;
    }

    public function message(User $user): PromptMessage
    {
        if (Category::forUser()->doesntExist()) {
            return new PromptMessage(
                title: 'Your setup is still waiting',
                body: 'It takes a few short screens.',
                ctaLabel: 'Start setup',
                ctaUrl: route('budget.setup.start'),
                answers: ['later' => 'Not now'],
            );
        }

        return new PromptMessage(
            title: 'New here?',
            body: 'See what to do next.',
            ctaLabel: 'Read Getting started',
            ctaUrl: route('help.show', 'getting-started'),
            answers: ['dismiss' => 'Dismiss'],
        );
    }

    /** First of all: finding your feet comes before anything the app has to offer. */
    public function priority(): int
    {
        return 0;
    }
}
