<?php

namespace App\Services;

use App\Guidance\Channel;
use App\Models\User;
use App\Models\UserPrompt;
use App\Prompts\Prompt;
use App\Prompts\PromptMessage;
use App\Prompts\PromptRegistry;

/**
 * The whole of a sign-in prompt's life: which one is due, recording that it was
 * shown, and what the user said back. See docs/prompt-rules.md.
 *
 * Deliberately not GuidanceEvaluator: no snapshot, no cache, no memo. It runs
 * once per sign-in, on one page, and asks a handful of cheap occurrence()
 * questions — the cost guidance's three cache layers exist to avoid is not here.
 */
class PromptInbox
{
    /** Set by App\Listeners\QueueSignInPrompt, pulled by the next full page render. */
    public const SESSION_KEY = 'prompts.pending';

    public function __construct(private PromptRegistry $registry) {}

    public static function enabled(): bool
    {
        return (bool) config('finuoso.prompts.enabled');
    }

    /**
     * The one prompt to show now, recorded as shown, or null.
     *
     * A prompt is skipped while answered for this occurrence or held back by
     * "Remind me later". One that was shown and simply walked past is *not*
     * skipped: ignoring a card is not an answer, so it returns at the next
     * sign-in — which is the only moment it can, so it cannot nag.
     *
     * @return array{prompt: Prompt, message: PromptMessage}|null
     */
    public function deliver(User $user): ?array
    {
        $rows = UserPrompt::forUser()->get()
            ->keyBy(fn (UserPrompt $row) => $row->key.'|'.$row->occurrence);

        foreach ($this->registry->available() as $key => $prompt) {
            if (! in_array(Channel::InApp, $prompt->channels(), true)) {
                continue;
            }

            $occurrence = $prompt->occurrence($user);

            if ($occurrence === null) {
                continue;
            }

            $row = $rows->get($key.'|'.$occurrence);

            if ($row !== null && ($row->isAnswered() || $row->isHeldBack())) {
                continue;
            }

            $row ??= new UserPrompt(['key' => $key, 'occurrence' => $occurrence]);
            $row->shown_at = now();
            $row->shown_count++;
            $row->save();

            return ['prompt' => $prompt, 'message' => $prompt->message($user)];
        }

        return null;
    }

    /**
     * Record an answer — acted, dismissed or later — against the occurrence due
     * now, or null when none is (the season ended between render and click).
     */
    public function answer(User $user, string $key, string $action): ?UserPrompt
    {
        $prompt = $this->registry->get($key);
        $occurrence = $prompt->occurrence($user);

        if ($occurrence === null) {
            return null;
        }

        $row = UserPrompt::forUser()->firstOrNew(['key' => $key, 'occurrence' => $occurrence]);

        if ($action === 'later') {
            $row->remind_at = now()->addDays($prompt->remindDays());
        } else {
            $row->answer = $action === 'acted' ? UserPrompt::ANSWER_ACTED : UserPrompt::ANSWER_DISMISSED;
            $row->answered_at = now();
            $row->remind_at = null;
        }

        $row->save();

        return $row;
    }
}
