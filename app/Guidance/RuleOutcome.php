<?php

namespace App\Guidance;

use Carbon\CarbonInterface;

/**
 * What one rule had to say when the snapshot was taken.
 *
 * Readonly and model-free, exactly as Nudge is, and for the same reason: this is
 * what the guidance page reads, and it must not hand a surface something it can
 * write back through.
 *
 * `nudge` is present for Showing and Dismissed and null otherwise — a rule that
 * does not apply, or that has not been asked yet, produced nothing to say.
 * `until` is the date the suppression lifts: the snooze date for a snoozed row,
 * or the start of the next cadence period for a dismissed one. It is null when
 * nothing is holding the rule down, and also for a Cadence::Once answer, which
 * never expires on its own — the page distinguishes those two by the state, not
 * by the date.
 *
 * `reason` is the mirror of `answer` and belongs to RuleState::Waiting: where
 * `answer` is what the *user* said back, `reason` is why the *app* has not asked
 * — the fragment GuidanceRule::dormantReason() returned. Exactly one of the two
 * is ever set.
 */
final readonly class RuleOutcome
{
    /**
     * What the user said, for a Dismissed outcome. Held as plain strings declared
     * here rather than as UserNudge's constants, because this object is what a
     * cached payload rebuilds into and it must not reach for a model to do it.
     * "Snoozed" is not one of UserNudge's states anyway — a snoozed row is still
     * `open`, the delay living in its own column — so the three-way split the
     * page needs exists only at this level.
     */
    public const ANSWER_SNOOZED = 'snoozed';

    public const ANSWER_DISMISSED = 'dismissed';

    public const ANSWER_DONE = 'done';

    public function __construct(
        public string $key,
        public RuleState $state,
        public ?Nudge $nudge = null,
        public ?CarbonInterface $until = null,
        public ?string $answer = null,
        public ?string $reason = null,
    ) {}

    public function is(RuleState $state): bool
    {
        return $this->state === $state;
    }

    /**
     * How the suppression reads on the guidance page, without its date: the
     * chooser's own words, so the page names the answer the reader picked.
     */
    public function answerLabel(): string
    {
        return match ($this->answer) {
            self::ANSWER_SNOOZED => 'Not now',
            self::ANSWER_DONE => 'Marked done',
            default => 'Got it',
        };
    }

    /**
     * The whole sentence under a Dismissed row. A snooze is "back on" its date
     * because it does come back then if it still applies; an answer is only
     * "checked again from" its date, since its rule may have nothing to say by
     * then (the dismiss choice rule in docs/guidance-framework.md).
     */
    public function suppressionNote(): string
    {
        if ($this->until === null) {
            return $this->answerLabel().' — this one will not come back on its own.';
        }

        $date = $this->until->isoFormat('D MMM YYYY');

        return $this->answer === self::ANSWER_SNOOZED
            ? "Not now — back on {$date} if it still applies."
            : $this->answerLabel()." — checked again from {$date}.";
    }
}
