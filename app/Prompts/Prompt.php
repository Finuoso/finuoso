<?php

namespace App\Prompts;

use App\Models\User;

/**
 * One sign-in prompt: a message the app says *once* — per account, or per
 * occurrence of something that comes round again — and then lets go of.
 *
 * The line against App\Guidance\GuidanceRule is the design. A guidance rule is a
 * **condition** about the user's data, worked out again on every evaluation, and
 * it speaks for as long as the condition holds. A prompt is an **occasion**: a
 * new account, a new release, the season for planning next year. Nothing in the
 * data says when it has been handled, so the delivery row (user_prompts) is its
 * state, and an answer is final for that occurrence. See docs/prompt-rules.md.
 *
 * Adding one is a class in Library/ and a line in PromptRegistry::TYPES — the
 * bar the widget, guidance and explain registries all meet.
 */
abstract class Prompt
{
    abstract public function key(): string;

    /**
     * Which occurrence of this prompt is due for this user now, or null when
     * none is.
     *
     * The one question every prompt answers, and the whole of its eligibility:
     * '' for a once-in-an-account's-life prompt, a year ('2027') for a seasonal
     * one, a version for a release one — at most 20 characters, the column's
     * width. Keep it cheap: it is asked of every available prompt at each
     * sign-in, before anything has been shown.
     */
    abstract public function occurrence(User $user): ?string;

    abstract public function message(User $user): PromptMessage;

    /** Lower speaks first; only one prompt is shown per sign-in. */
    public function priority(): int
    {
        return 100;
    }

    /**
     * True for a prompt with nothing to say without the ledger — filtered by
     * PromptRegistry::available(), never by removing the key (the accounts-off
     * rule's unguarded-lookup trap).
     */
    public function requiresAccounts(): bool
    {
        return false;
    }

    /** The optional tool this belongs to, or null for the core (docs/module-rules.md). */
    public function module(): ?string
    {
        return null;
    }

    /** How long "Remind me later" holds this back, in days. */
    public function remindDays(): int
    {
        return (int) config('finuoso.prompts.remind_days');
    }
}
