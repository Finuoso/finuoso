<?php

namespace App\Help;

use App\Support\CurrentUser;
use RuntimeException;

/**
 * Every help topic the app carries.
 *
 * App\Explain\ExplainRegistry's shape with one difference: there is no TYPES
 * map, because a topic is a file rather than a class and a second list of
 * filenames beside the directory holding them is a list that goes stale. The
 * directory *is* the registry; the key is the basename.
 *
 * Parsed once per process and memoized. The corpus is a few dozen small files
 * and Markdown rendering is not free, but it is nowhere near worth a cache with
 * an invalidation story — and a cache here would be the guidance snapshot's trap
 * again, where a container-scoped memo dies in production but not in tests.
 */
class HelpRegistry
{
    /** @var array<string, HelpTopic>|null */
    private ?array $topics = null;

    public function __construct(
        private readonly HelpParser $parser,
        private readonly string $path,
    ) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    public function has(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    public function get(string $key): HelpTopic
    {
        return $this->all()[$key]
            ?? throw new RuntimeException("There is no help topic [{$key}].");
    }

    /**
     * Every topic, keyed and ordered by key.
     *
     * Complete on purpose, exactly as the guidance, widget and explain
     * registries are: a page rendered before Accounts was turned off can still
     * hold a link, and asking for it must 404 rather than fatal on an unguarded
     * lookup. See the note below on why nothing filters this at all.
     *
     * @return array<string, HelpTopic>
     */
    public function all(): array
    {
        if ($this->topics !== null) {
            return $this->topics;
        }

        $topics = [];

        foreach (glob(rtrim($this->path, '/').'/*.md') ?: [] as $file) {
            $key = basename($file, '.md');
            $topics[$key] = $this->parser->parse($key, (string) file_get_contents($file));
        }

        ksort($topics);

        return $this->topics = $topics;
    }

    /**
     * The topic about the app page with this route name, or null.
     *
     * What the account menu's Help opens, so a reader on the budget planner
     * lands on the planner's article rather than on the shelf of chapters. A
     * topic claims its pages in frontmatter (`pages: [budget.index,
     * budget.manage]`), which keeps adding a topic one file. Not a call to action
     * read backwards: `getting-started` sends the reader to the planner, and is
     * not what the planner is about.
     *
     * HelpRegistryTest holds a page to one claimant, so first match is the only
     * match; a route nobody claims answers null and the menu falls back to the
     * index.
     */
    public function forPage(string $routeName): ?HelpTopic
    {
        foreach ($this->all() as $topic) {
            if (in_array($routeName, $topic->pages, true)) {
                return $topic;
            }
        }

        return null;
    }

    /**
     * Help is **not** filtered by whether the ledger is on, and that is a
     * deliberate departure from ExplainRegistry::available().
     *
     * That filter exists so a figure computed from a ledger the user cannot see
     * is not offered for explanation, and so a link does not 404. Neither applies
     * to prose: a topic about the transaction ledger is exactly what somebody
     * reads while deciding whether to turn it on, and hiding it answers the
     * question with silence.
     *
     * There is therefore no available(); every consumer reads all(). If a topic
     * ever genuinely must be withheld, add the filter then, with the reason.
     */

    /**
     * The chapters, in HelpCategory declaration order, with empty ones dropped —
     * a chapter with nothing in it is a card that asks the reader to wonder what
     * is missing. Each chapter's topics are in reading order (see sort()).
     *
     * @param  array<string, HelpTopic>|null  $topics
     * @return list<array{category: HelpCategory, topics: list<HelpTopic>}>
     */
    public function byCategory(?array $topics = null): array
    {
        $topics ??= $this->all();
        $sections = [];

        foreach (HelpCategory::cases() as $category) {
            $shelf = $this->sort(array_filter(
                $topics,
                fn (HelpTopic $topic) => $topic->category === $category,
            ));

            if ($shelf !== []) {
                $sections[] = ['category' => $category, 'topics' => $shelf];
            }
        }

        return $sections;
    }

    /**
     * One chapter, laid out for its page.
     *
     * `overview` is the topic whose key is the chapter's own slug
     * (`getting-started.md`, `bringing-data-in.md`) — the chapter's "start
     * here", drawn above everything else rather than as one row among many.
     * `topics` are the rest in reading order; `groups` pulls out topics that
     * share a frontmatter `group`, which are siblings of one kind (six source
     * apps, five line-item kinds) and read better as a grid of names than as a
     * stack of near-identical rows. Groups keep the order their first member
     * sorts in.
     *
     * Null for a chapter with no topics, so the page can 404 exactly where the
     * index would have dropped the card.
     *
     * @return array{overview: HelpTopic|null, topics: list<HelpTopic>, groups: array<string, list<HelpTopic>>}|null
     */
    public function chapter(HelpCategory $category): ?array
    {
        $shelf = $this->sort(array_filter(
            $this->all(),
            fn (HelpTopic $topic) => $topic->category === $category,
        ));

        if ($shelf === []) {
            return null;
        }

        $chapter = ['overview' => null, 'topics' => [], 'groups' => []];

        foreach ($shelf as $topic) {
            if ($topic->key === $category->value) {
                $chapter['overview'] = $topic;
            } elseif ($topic->group !== null) {
                $chapter['groups'][$topic->group][] = $topic;
            } else {
                $chapter['topics'][] = $topic;
            }
        }

        return $chapter;
    }

    /**
     * Reading order: a topic's frontmatter `order`, then its key. Alphabetical
     * alone put "Adding the years before you arrived" at the head of Budgeting,
     * ahead of the planner it assumes you have already met.
     *
     * @param  array<string, HelpTopic>  $topics
     * @return list<HelpTopic>
     */
    private function sort(array $topics): array
    {
        usort($topics, fn (HelpTopic $a, HelpTopic $b) => [$a->order, $a->key] <=> [$b->order, $b->key]);

        return $topics;
    }
}
