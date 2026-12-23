<?php

namespace App\Guidance;

/**
 * One thing to tell the user, returned by a rule that currently applies.
 *
 * Readonly and free of any model: a rule hands back what to *say*, and the two
 * surfaces decide how to draw it. That is what lets the same nudge render as a
 * banner on the landing page and as a row in the Next Steps widget without
 * either knowing anything about the other.
 *
 * `key` repeats the rule's key rather than being derivable from context, because
 * the surfaces round-trip it to GuidanceController (dismiss / snooze / done) and
 * the evaluator uses it to reunite a nudge with its stored row.
 *
 * `action` is an answer the reader can give without leaving the page (the
 * act-in-place rule), beside the link rather than instead of it: the digest and
 * the client API draw only the link.
 *
 * `context` is whatever the rule wants to remember about *this* firing — the
 * month it named, the count it quoted. It is persisted onto the user_nudges row
 * so a later change can ask what a nudge said when it was shown, and so the
 * deferred email digest has something to render from. Nothing reads it today.
 */
final readonly class Nudge
{
    /** @param array<string, mixed> $context */
    public function __construct(
        public string $key,
        public string $title,
        public string $body,
        public string $ctaLabel,
        public string $ctaUrl,
        public Severity $severity = Severity::Info,
        public array $context = [],
        public ?NudgeAction $action = null,
    ) {}
}
