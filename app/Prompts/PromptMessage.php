<?php

namespace App\Prompts;

/**
 * What a prompt says, free of any model — the App\Guidance\Nudge arrangement:
 * the prompt decides the words and the surface decides how to draw them, which
 * is what lets a later email or push channel render the same message.
 */
final readonly class PromptMessage
{
    /**
     * @param  array<string, string>  $answers  the buttons beside the link, each
     *                                          answer (later, dismiss) to its label
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $ctaLabel,
        public string $ctaUrl,
        public array $answers = ['later' => 'Remind me later', 'dismiss' => 'Dismiss'],
    ) {}
}
