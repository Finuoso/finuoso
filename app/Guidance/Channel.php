<?php

namespace App\Guidance;

/**
 * Where a nudge is allowed to speak.
 *
 * Email is declared but never sent in v1 — deliberately, so a rule can state its
 * intent from the day it is written and the sending half is purely additive when
 * it arrives. That half is real deploy surface: this app has no Laravel scheduler
 * at all, so it needs one before it needs a mailable. ROADMAP.md carries the list.
 * GuidanceEvaluator filters on InApp and nothing reads Email yet; adding a channel
 * must not silently start sending.
 */
enum Channel: string
{
    case InApp = 'in_app';
    case Email = 'email';
}
