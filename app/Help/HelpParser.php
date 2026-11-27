<?php

namespace App\Help;

use App\Support\Markdown;
use RuntimeException;

/**
 * One Markdown file with frontmatter, turned into a HelpTopic.
 *
 * The frontmatter reader is hand-rolled rather than pulling symfony/yaml in.
 * Five keys, two of which are scalars and one a flat list, is not a YAML
 * problem, and a real parser would invite frontmatter to grow structure that the
 * registry then has to validate anyway. What it will not do is guess: an
 * unknown key, a missing required one, or a category that is not a
 * HelpCategory case throws, and HelpRegistryTest runs this over every file in
 * the corpus so the throw lands in CI rather than in front of a reader.
 */
class HelpParser
{
    /** Everything frontmatter may say. Anything else is a typo, and is treated as one. */
    private const KEYS = ['title', 'summary', 'category', 'group', 'order', 'related', 'cta', 'cta_route', 'cta_params', 'pages'];

    public function parse(string $key, string $raw): HelpTopic
    {
        [$front, $body] = $this->split($key, $raw);

        foreach (['title', 'summary', 'category'] as $required) {
            if (! isset($front[$required]) || $front[$required] === '') {
                throw new RuntimeException("Help topic [{$key}] is missing its `{$required}`.");
            }
        }

        $category = HelpCategory::tryFrom((string) $front['category'])
            ?? throw new RuntimeException("Help topic [{$key}] names an unknown category [{$front['category']}].");

        $order = $front['order'] ?? '';

        // An order that is not a whole number would sort as zero and silently
        // jump the topic to the head of its chapter.
        if ($order !== '' && ! ctype_digit($order)) {
            throw new RuntimeException("Help topic [{$key}] has an `order` that is not a whole number: {$order}");
        }

        return new HelpTopic(
            key: $key,
            title: (string) $front['title'],
            summary: (string) $front['summary'],
            category: $category,
            group: ($front['group'] ?? '') !== '' ? $front['group'] : null,
            order: $order === '' ? HelpTopic::DEFAULT_ORDER : (int) $order,
            body: $this->render($body),
            related: $this->list($front['related'] ?? ''),
            cta: $this->cta($key, $front),
            pages: $this->list($front['pages'] ?? ''),
        );
    }

    /** Markdown to HTML — see App\Support\Markdown for the options and why they are shared. */
    private function render(string $body): string
    {
        return Markdown::render($body);
    }

    /**
     * @return array{0: array<string, string>, 1: string}
     */
    private function split(string $key, string $raw): array
    {
        // A BOM survives a copy-paste out of an editor and would stop the
        // opening fence matching, which reads as "this file has no frontmatter"
        // — a confusing way to say "your file starts with an invisible byte".
        $raw = preg_replace('/^\x{FEFF}/u', '', $raw) ?? $raw;
        $raw = str_replace("\r\n", "\n", trim($raw));

        if (! str_starts_with($raw, "---\n")) {
            throw new RuntimeException("Help topic [{$key}] does not open with a `---` frontmatter block.");
        }

        $end = strpos($raw, "\n---", 4);

        if ($end === false) {
            throw new RuntimeException("Help topic [{$key}] has an unterminated frontmatter block.");
        }

        return [
            $this->frontmatter($key, substr($raw, 4, $end - 4)),
            substr($raw, $end + 4),
        ];
    }

    /** @return array<string, string> */
    private function frontmatter(string $key, string $block): array
    {
        $front = [];

        foreach (explode("\n", $block) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = explode(':', $line, 2);

            if (count($parts) !== 2) {
                throw new RuntimeException("Help topic [{$key}] has a frontmatter line that is not `name: value`: {$line}");
            }

            $name = trim($parts[0]);

            if (! in_array($name, self::KEYS, true)) {
                throw new RuntimeException("Help topic [{$key}] sets an unknown frontmatter key [{$name}].");
            }

            $front[$name] = trim(trim($parts[1]), '"\'');
        }

        return $front;
    }

    /**
     * A flat comma- or bracket-delimited list. `related: [a, b]` and
     * `related: a, b` both work, because both are what someone writes.
     *
     * @return list<string>
     */
    private function list(string $value): array
    {
        $value = trim($value, "[] \t");

        if ($value === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (string $item) => trim($item, " \t\"'"),
            explode(',', $value),
        ), fn (string $item) => $item !== ''));
    }

    /**
     * @param  array<string, string>  $front
     * @return array{label: string, route: string, params?: array<string, mixed>}|null
     */
    private function cta(string $key, array $front): ?array
    {
        $label = trim($front['cta'] ?? '');
        $route = trim($front['cta_route'] ?? '');

        if ($label === '' && $route === '') {
            return null;
        }

        // Half a CTA is a button with no destination or a destination with no
        // button. Both render as nothing, which is the failure that takes
        // longest to notice, so it is an error instead.
        if ($label === '' || $route === '') {
            throw new RuntimeException("Help topic [{$key}] needs both `cta` and `cta_route`, or neither.");
        }

        $cta = ['label' => $label, 'route' => $route];

        if (($params = $this->list($front['cta_params'] ?? '')) !== []) {
            $cta['params'] = $params;
        }

        return $cta;
    }
}
