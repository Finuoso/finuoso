<?php

namespace App\Guidance;

/**
 * An answer a nudge can carry out where it stands: "Use $189.50/mo", "Add it"
 * (the act-in-place rule in docs/guidance-framework.md).
 *
 * What to *say* about it, like Nudge itself, and nothing about how: the write is
 * the rule's act(), reached through GuidanceActionController.
 *
 * `token` names exactly what the button promised, the record and the figure in
 * it ("debt:12:189.50"). The controller asks the rule again and refuses unless
 * its answer still carries the same token, so a page left open over a sync can
 * never write a figure nobody was shown.
 *
 * `confirmText` null means the button acts at once, which is only for something
 * the reader can undo on the next screen. Anything that changes a figure a
 * projection reads must say what it will do first.
 *
 * `replacesCta` is for a nudge whose link has nothing to add beside the button.
 * The link still exists for the surfaces that cannot act: the digest and the
 * client API.
 */
final readonly class NudgeAction
{
    public function __construct(
        public string $token,
        public string $label,
        public ?string $confirmTitle = null,
        public ?string $confirmText = null,
        public bool $replacesCta = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'label' => $this->label,
            'confirm_title' => $this->confirmTitle,
            'confirm_text' => $this->confirmText,
            'replaces_cta' => $this->replacesCta,
        ];
    }

    /** From a cached snapshot. Null for anything unreadable: the nudge then keeps only its link. */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_string($data['token'] ?? null) || ! is_string($data['label'] ?? null)) {
            return null;
        }

        return new self(
            token: $data['token'],
            label: $data['label'],
            confirmTitle: is_string($data['confirm_title'] ?? null) ? $data['confirm_title'] : null,
            confirmText: is_string($data['confirm_text'] ?? null) ? $data['confirm_text'] : null,
            replacesCta: (bool) ($data['replaces_cta'] ?? false),
        );
    }
}
