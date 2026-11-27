<?php

namespace App\Enactment;

use Illuminate\Support\Carbon;

/**
 * One thing the reader has to go and do in the world, before the records this
 * app just wrote are actually true.
 *
 * Model-free and readonly, the App\Guidance\Nudge shape and for the same
 * reason: a translator's job is to say *what to tell the user*, and the
 * surfaces decide how to draw it. It is not the stored row either — that is
 * App\Models\EnactmentItem, which this is written into once, at apply time.
 *
 * Two things it deliberately does not carry:
 *
 * - **No amount field.** Every figure it needs is already inside `title`, and a
 *   separate numeric column is an invitation to total these up or rank them,
 *   which is precisely the arithmetic the follow-ups doctrine forbids. See
 *   docs/enactment-rules.md.
 * - **No "who with" field.** That is `kind->whoWith()`, so improving the
 *   sentence improves it on follow-ups already written.
 */
final readonly class EnactmentAction
{
    public function __construct(
        public EnactmentKind $kind,
        /** The debt or account this is about, as it was named at apply time. */
        public string $subject,
        /** The imperative. What to do, with the figures already in it. */
        public string $title,
        /**
         * The honesty clause: what is *now untrue* until this is done. Not a
         * restatement of the title, and not encouragement — the reader is
         * being told what the app is currently assuming on their behalf.
         */
        public ?string $detail = null,
        /** Only where the app genuinely holds a date. Almost always null. */
        public ?Carbon $dueOn = null,
    ) {}
}
