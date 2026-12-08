<?php

namespace App\Prompts\Library;

use App\Models\Category;
use App\Models\User;
use App\Prompts\Prompt;
use App\Prompts\PromptMessage;

/**
 * The greeting ROADMAP's onboarding entry says nothing gives: a new account is
 * told the shape of the app once, and pointed at Getting started rather than
 * walked through an overlay (that entry's own judgment of the honest version).
 *
 * Only for an account younger than `welcome_days`, so an account that predates
 * the feature is not greeted as a stranger at its next sign-in. Not a substitute
 * for set-up-categories, which is guidance — persistent and not dismissible —
 * because an account with no categories cannot do anything else.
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
        // An account with nothing in it yet is offered the first-run setup
        // itself; one that has started is pointed at the order to go on in.
        if (Category::forUser()->doesntExist()) {
            return new PromptMessage(
                title: 'Welcome to Finuoso',
                body: 'Underneath is a budget and a tracker; on top sit the planning tools, which read those figures rather than asking for them again. Setting up takes a few screens: your categories, your accounts, a first budget and which planning tools to turn on.',
                ctaLabel: 'Set up step by step',
                ctaUrl: route('budget.setup.start'),
            );
        }

        return new PromptMessage(
            title: 'Welcome to Finuoso',
            body: 'Underneath is a budget and a tracker; on top sit the planning tools, which read those figures rather than asking for them again. Getting started has the order to set it up in.',
            ctaLabel: 'Read Getting started',
            ctaUrl: route('help.show', 'getting-started'),
        );
    }

    /** First of all: a greeting that arrives after anything else is not one. */
    public function priority(): int
    {
        return 0;
    }
}
