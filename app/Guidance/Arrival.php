<?php

namespace App\Guidance;

use App\Services\GuidanceEvaluator;
use Illuminate\Http\Request;

/**
 * A reader who came from a nudge's button, and the work it sent them to.
 *
 * A nudge's call to action used to be a bare page URL, which left the reader
 * on the right page with no idea which row, which button, which section. A rule
 * that knows the record it is about builds its URL through url() instead, and
 * the page it lands on asks fromRequest() whether this visit is one of those —
 * if so it marks that record's own modal trigger, and resources/js/guidance-
 * arrival.js presses it. See the arrival rule in docs/guidance-framework.md.
 *
 * **The URL is a claim, and the snapshot is what it is checked against.** The
 * request's parameters must equal the ones in the cached nudge's own ctaUrl,
 * and that nudge's path must be the page being drawn. So the target is always
 * an id the rule itself picked for *this* user — a hand-edited URL naming
 * somebody else's debt matches nothing — and no text ever travels in the URL:
 * the note the page shows is the nudge's own title. Anything that does not
 * match is ignored rather than refused, since the worst case is a plain visit.
 *
 * A nudge about several records (three debts paid off) carries the key and no
 * target, and the page highlights the context's rows instead of opening one.
 */
final readonly class Arrival
{
    public const KEY = 'guidance';

    public const TARGET = 'target';

    public const FOCUS = 'focus';

    /**
     * @param  array<string, mixed>  $context  the nudge's own context
     */
    public function __construct(
        public string $key,
        public ?int $target,
        public ?string $focus,
        public string $title,
        public ?string $helpKey,
        public array $context = [],
    ) {}

    /**
     * A rule's call to action, carrying the record and section it is about.
     * The one place the parameter names are spelled.
     */
    public static function url(string $url, string $key, ?int $target = null, ?string $focus = null): string
    {
        $query = http_build_query(array_filter([
            self::KEY => $key,
            self::TARGET => $target,
            self::FOCUS => $focus,
        ], fn ($value) => $value !== null));

        return $url.(str_contains($url, '?') ? '&' : '?').$query;
    }

    /**
     * This visit's arrival, or null for an ordinary one.
     *
     * @param  list<string>  $focuses  the sections this page knows how to open
     */
    public static function fromRequest(Request $request, GuidanceEvaluator $evaluator, array $focuses): ?self
    {
        $key = $request->query(self::KEY);
        $user = $request->user();

        if (! is_string($key) || $user === null) {
            return null;
        }

        // Any outcome holding a nudge, not only a Showing one: the guidance page
        // draws the button for a snoozed or dismissed rule too, and pressing it
        // there should land the same way.
        $nudge = $evaluator->snapshot($user)->outcome($key)?->nudge;

        if ($nudge === null) {
            return null;
        }

        $claimed = self::parse($nudge->ctaUrl);

        if ($claimed === null
            || $claimed['path'] !== '/'.ltrim($request->path(), '/')
            || $claimed[self::KEY] !== $key
            || $claimed[self::TARGET] !== self::scalar($request->query(self::TARGET))
            || $claimed[self::FOCUS] !== self::scalar($request->query(self::FOCUS))
            || ($claimed[self::FOCUS] !== null && ! in_array($claimed[self::FOCUS], $focuses, true))) {
            return null;
        }

        return new self(
            key: $key,
            target: $claimed[self::TARGET] === null ? null : (int) $claimed[self::TARGET],
            focus: $claimed[self::FOCUS],
            title: $nudge->title,
            helpKey: app(GuidanceRegistry::class)->get($key)->helpKey(),
            context: $nudge->context,
        );
    }

    /** Whether this row's trigger is the one to press, for this section. */
    public function opens(int $id, string $focus): bool
    {
        return $this->target === $id && $this->focus === $focus;
    }

    /**
     * Whether a row is one of several the nudge named — the plural case, which
     * opens nothing and highlights instead.
     */
    public function highlights(int $id, string $contextKey): bool
    {
        return $this->target === null
            && in_array($id, (array) ($this->context[$contextKey] ?? []), true);
    }

    /** The help topic's pop-out address, for a link that must not leave the page. */
    public function helpUrl(): ?string
    {
        return $this->helpKey === null
            ? null
            : route('help.show', ['key' => $this->helpKey, 'popout' => 1]);
    }

    /**
     * The arrival parameters a URL carries, or null if it carries none.
     *
     * @return array{path: string, guidance: string, target: ?string, focus: ?string}|null
     */
    public static function parse(string $url): ?array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if (! is_string($query[self::KEY] ?? null)) {
            return null;
        }

        return [
            'path' => '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/'),
            self::KEY => $query[self::KEY],
            self::TARGET => self::scalar($query[self::TARGET] ?? null),
            self::FOCUS => self::scalar($query[self::FOCUS] ?? null),
        ];
    }

    private static function scalar(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
