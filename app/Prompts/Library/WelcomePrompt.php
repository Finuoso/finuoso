<?php

namespace App\Prompts\Library;

use App\Models\Category;
use App\Models\User;
use App\Prompts\Prompt;
use App\Prompts\PromptMessage;

/**
 * Points a new account that went round the first-run setup at Getting started.
 *
 * It does not greet. A new account lands on the setup, whose first screen is
 * the welcome, and finishing it answers this one (StarterSetupController),
 * since the arrival banner says what comes next. So it is met only by someone
 * who made their categories another way.
 *
 * Silent until there are categories: set-up-categories is guidance, never
 * dismissible, and already says that much on the same page.
 *
 * Only for an account younger than `welcome_days`, so an account that predates
 * the feature is not treated as a newcomer.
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

        return $user->created_at !== null
            && $user->created_at->greaterThanOrEqualTo($cutoff)
            && Category::forUser()->exists()
                ? ''
                : null;
    }

    public function message(User $user): PromptMessage
    {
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
