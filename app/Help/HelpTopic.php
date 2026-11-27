<?php

namespace App\Help;

/**
 * One help article: what a thing is, why it exists, and what to do about it.
 *
 * The counterpart to App\Explain\Explanation, and the line between them is worth
 * stating because it is the whole reason this framework exists beside that one.
 * An explanation *narrates a figure that has already been computed* — it reads
 * the user's data and never teaches. A topic teaches and reads no data at all,
 * which is exactly why it can be a Markdown file rather than a class. See
 * docs/help-rules.md.
 *
 * Readonly and free of any model, the Nudge shape: a topic is what to *say*, and
 * the two surfaces (the modal and the full page) decide how to draw it.
 *
 * `body` is already-rendered HTML. It is rendered once at parse time rather than
 * in Blade because both surfaces want the same markup and one of them is JSON,
 * which has nowhere to run a Blade directive.
 */
final readonly class HelpTopic
{
    /** Where a topic that states no `order` sits in its chapter: after every one that does. */
    public const DEFAULT_ORDER = 100;

    /**
     * @param  list<string>  $related
     * @param  array{label: string, route: string, params?: array<string, mixed>}|null  $cta
     * @param  list<string>  $pages  Route names of the app pages this topic is *about* — where
     *                               the account menu's Help lands when it is opened from one
     *                               of them. See HelpRegistry::forPage().
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $summary,
        public HelpCategory $category,
        public string $body,
        public array $related = [],
        public ?array $cta = null,
        public ?string $group = null,
        public int $order = self::DEFAULT_ORDER,
        public array $pages = [],
    ) {}

    /**
     * The payload resources/js/help.js renders.
     *
     * `related` is deliberately *not* resolved here — the controller does that,
     * dropping anything the current user cannot reach, exactly as
     * ExplainController::related() does. A topic does not know who is reading it.
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'summary' => $this->summary,
            'category' => $this->category->value,
            'body' => $this->body,
            'url' => route('help.show', $this->key),
            'cta' => $this->ctaLink(),
        ];
    }

    /**
     * The topic's one call to action, resolved to a URL, or null.
     *
     * Resolved late rather than at parse time because route() needs a booted
     * router and the registry is happy to be built without one — and because a
     * frontmatter route naming something that does not exist must fail in
     * HelpRegistryTest with the topic's name attached, not in a view.
     *
     * @return array{label: string, url: string}|null
     */
    public function ctaLink(): ?array
    {
        if ($this->cta === null) {
            return null;
        }

        return [
            'label' => $this->cta['label'],
            'url' => route($this->cta['route'], $this->cta['params'] ?? []),
        ];
    }
}
