<?php

namespace App\Services;

use App\Guidance\Channel;
use App\Guidance\GuidanceRegistry;
use App\Guidance\Nudge;
use App\Models\User;
use App\Models\UserNudge;
use App\Models\UserPrompt;
use App\Prompts\Prompt;
use App\Prompts\PromptRegistry;
use App\Support\UserClock;
use Carbon\CarbonInterface;

/**
 * What one user's email digest would say, and the record that it was said.
 *
 * The digest is a **channel, not a source**: it never decides anything the
 * in-app surfaces have not already decided. Guidance comes from the very
 * snapshot the banner draws (so the off switch, a dismissal and a snooze
 * silence the email too); prompts come from the same occurrence() and the
 * same delivery rows as the first-page card. All it adds is the opt-in — a
 * rule or prompt is in the digest only if its channels() list Email — and a
 * memory of what it has mailed, so it never repeats itself sooner than the
 * in-app surface would:
 *
 * - **a guidance rule** is mailed once per its cadence period (the span a
 *   dismissal holds: once a month for a monthly rule, once ever for a
 *   Cadence::Once one), read from user_nudges.emailed_at;
 * - **a prompt** is mailed once per occurrence (user_prompts.emailed_at), and
 *   mailing it is not an answer: the card still shows at the next sign-in.
 *
 * Runs in the console, so the caller signs the user in first (Auth::setUser),
 * the idiom every console command that reads a user's data follows. See
 * docs/prompt-rules.md.
 */
class DigestComposer
{
    public function __construct(
        private GuidanceEvaluator $guidance,
        private GuidanceRegistry $rules,
        private PromptRegistry $prompts,
    ) {}

    /**
     * Everything this digest would carry, prompts first (an occasion is the
     * reason to write at all), each list in its own priority order.
     *
     * @return list<array{source: 'prompt'|'guidance', key: string, occurrence: ?string, title: string, body: string, ctaLabel: string, ctaUrl: string}>
     */
    public function compose(User $user, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        return [...$this->prompts($user), ...$this->nudges($user, $now)];
    }

    /** Stamp what was mailed, so the next run does not mail it again. */
    public function record(User $user, array $items, ?CarbonInterface $now = null): void
    {
        $now ??= now();

        foreach ($items as $item) {
            if ($item['source'] === 'prompt') {
                // A new row is owner-stamped by BelongsToUser's creating hook,
                // from the user the caller signed in — never by this writer.
                $row = UserPrompt::query()->where('user_id', $user->id)
                    ->where('key', $item['key'])->where('occurrence', $item['occurrence'])->first()
                    ?? new UserPrompt(['key' => $item['key'], 'occurrence' => $item['occurrence']]);
                $row->emailed_at = $now;
                $row->save();

                continue;
            }

            // A nudge being shown always has its row already (the snapshot
            // stamps every nudge it shows), so this is an update, never an
            // insert that would have to invent a state.
            UserNudge::query()->where('user_id', $user->id)->where('key', $item['key'])
                ->update(['emailed_at' => $now]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function prompts(User $user): array
    {
        $rows = UserPrompt::query()->where('user_id', $user->id)->get()
            ->keyBy(fn (UserPrompt $row) => $row->key.'|'.$row->occurrence);

        $items = [];
        foreach ($this->prompts->available() as $key => $prompt) {
            /** @var Prompt $prompt */
            if (! in_array(Channel::Email, $prompt->channels(), true) || ($occurrence = $prompt->occurrence($user)) === null) {
                continue;
            }

            $row = $rows->get($key.'|'.$occurrence);
            if ($row !== null && ($row->isAnswered() || $row->isHeldBack() || $row->emailed_at !== null)) {
                continue;
            }

            $message = $prompt->message($user);
            $items[] = [
                'source' => 'prompt', 'key' => $key, 'occurrence' => $occurrence,
                'title' => $message->title, 'body' => $message->body,
                'ctaLabel' => $message->ctaLabel, 'ctaUrl' => $message->ctaUrl,
            ];
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function nudges(User $user, CarbonInterface $now): array
    {
        $rows = UserNudge::query()->where('user_id', $user->id)->get()->keyBy('key');

        return $this->guidance->snapshot($user)->showing()
            ->filter(function (Nudge $nudge) use ($rows, $now, $user) {
                $rule = $this->rules->get($nudge->key);
                $emailed = $rows->get($nudge->key)?->emailed_at;

                return in_array(Channel::Email, $rule->channels(), true)
                    && ($emailed === null || $rule->cadence()->allowsAgainSince($emailed, UserClock::local($now, $user)));
            })
            ->map(fn (Nudge $nudge) => [
                'source' => 'guidance', 'key' => $nudge->key, 'occurrence' => null,
                'title' => $nudge->title, 'body' => $nudge->body,
                'ctaLabel' => $nudge->ctaLabel, 'ctaUrl' => $nudge->ctaUrl,
            ])
            ->values()->all();
    }
}
