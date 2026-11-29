<?php

namespace App\Guidance;

/**
 * Where a nudge or a sign-in prompt is allowed to speak.
 *
 * InApp is the banner, the Next Steps widget and the page-carried nudge (or,
 * for a prompt, the first-page card). Email is the weekly digest
 * (finuoso:send-digest, App\Services\DigestComposer), which reads only rules
 * and prompts that list it, so declaring it is opting in. A channel that is
 * listed but has no sender must not exist: a third one (push, with the phone
 * app) is added together with what sends it, never ahead of it. See
 * docs/prompt-rules.md.
 */
enum Channel: string
{
    case InApp = 'in_app';
    case Email = 'email';
}
