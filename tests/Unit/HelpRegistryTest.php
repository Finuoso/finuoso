<?php

namespace Tests\Unit;

use App\Enums\InsuranceLineItemKind;
use App\Guidance\GuidanceRegistry;
use App\Help\HelpCategory;
use App\Help\HelpParser;
use App\Help\HelpRegistry;
use App\Help\HelpTopic;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * The corpus's own invariants — the ExplainInvariantTest role for help.
 *
 * A help topic is prose in a file rather than a class, which is exactly why it
 * needs this: nothing else in the toolchain would notice a topic whose `related`
 * names an article somebody renamed, or whose `cta_route` names a route that has
 * since moved. Both fail as a broken link in front of a reader, and both are
 * caught here for the price of one pass over the directory.
 */
class HelpRegistryTest extends TestCase
{
    private function registry(): HelpRegistry
    {
        return $this->app->make(HelpRegistry::class);
    }

    public function test_every_topic_in_the_corpus_parses(): void
    {
        $topics = $this->registry()->all();

        $this->assertNotEmpty($topics, 'The help corpus is empty.');

        foreach ($topics as $key => $topic) {
            $this->assertInstanceOf(HelpTopic::class, $topic);
            $this->assertSame($key, $topic->key);
            $this->assertNotSame('', trim($topic->title), "[{$key}] has an empty title.");
            $this->assertNotSame('', trim($topic->summary), "[{$key}] has an empty summary.");
            $this->assertNotSame('', trim($topic->body), "[{$key}] has an empty body.");
        }
    }

    public function test_every_related_key_resolves_and_is_not_itself(): void
    {
        $topics = $this->registry()->all();

        foreach ($topics as $key => $topic) {
            foreach ($topic->related as $related) {
                $this->assertArrayHasKey($related, $topics, "[{$key}] relates to unknown topic [{$related}].");
                $this->assertNotSame($key, $related, "[{$key}] relates to itself.");
            }
        }
    }

    /**
     * Every inline /help/… link in the prose resolves.
     *
     * `related` is checked above, but an article's body is hand-written Markdown
     * and most cross-references live there rather than in frontmatter. A renamed
     * topic breaks those silently — the link renders, and 404s when pressed.
     */
    public function test_every_inline_help_link_in_the_prose_resolves(): void
    {
        $topics = $this->registry()->all();

        foreach ($topics as $key => $topic) {
            preg_match_all('~/help/([a-z0-9-]+)~', $topic->body, $matches);

            foreach (array_unique($matches[1]) as $linked) {
                $this->assertArrayHasKey($linked, $topics, "[{$key}] links to unknown topic [{$linked}].");
            }
        }
    }

    public function test_every_cta_names_a_real_route(): void
    {
        foreach ($this->registry()->all() as $key => $topic) {
            if ($topic->cta === null) {
                continue;
            }

            $this->assertTrue(
                Route::has($topic->cta['route']),
                "[{$key}] has a cta_route naming no route: {$topic->cta['route']}",
            );
        }
    }

    /**
     * Every page a topic claims is a real route, and no page is claimed twice.
     *
     * A stale name fails quietly — the menu's Help just falls back to the index
     * on that page — and two claimants would make forPage() answer by filename
     * order, which nobody chose. Both are cheaper to refuse here.
     */
    public function test_every_claimed_page_is_a_real_route_claimed_once(): void
    {
        $claimed = [];

        foreach ($this->registry()->all() as $key => $topic) {
            foreach ($topic->pages as $page) {
                $this->assertTrue(Route::has($page), "[{$key}] claims a page naming no route: {$page}");
                $this->assertStringStartsNotWith('help.', $page, "[{$key}] claims a help page, which opens help already.");
                $this->assertArrayNotHasKey($page, $claimed, "[{$key}] and [".($claimed[$page] ?? '')."] both claim {$page}.");

                $claimed[$page] = $key;
            }
        }

        $this->assertNotEmpty($claimed, 'No topic claims any page, so the menu Help always opens the index.');
    }

    public function test_for_page_answers_the_claiming_topic_or_null(): void
    {
        $this->assertSame('budget-planner', $this->registry()->forPage('budget.index')?->key);
        $this->assertSame('debt-advisor', $this->registry()->forPage('debt-advisor.analyzer')?->key);
        $this->assertNull($this->registry()->forPage('settings.appearance'));
        $this->assertNull($this->registry()->forPage('not.a.route'));
    }

    public function test_the_parser_reads_a_pages_list(): void
    {
        $topic = (new HelpParser)->parse('x', "---\ntitle: T\nsummary: S\ncategory: reference\npages: [budget.index, budget.manage]\n---\nBody.");

        $this->assertSame(['budget.index', 'budget.manage'], $topic->pages);
    }

    /**
     * Every guidance rule's helpKey() must resolve.
     *
     * This is the one that earns its keep: a rule's link is rendered onto three
     * surfaces and a stale key would 404 from all of them, with nothing in the
     * PHP suite rendering those surfaces for every rule.
     */
    public function test_every_guidance_help_key_resolves(): void
    {
        $registry = $this->registry();
        $rules = $this->app->make(GuidanceRegistry::class)->all();

        $linked = 0;

        foreach ($rules as $key => $rule) {
            $helpKey = $rule->helpKey();

            if ($helpKey === null) {
                continue;
            }

            $linked++;
            $this->assertTrue($registry->has($helpKey), "Rule [{$key}] names unknown help topic [{$helpKey}].");
        }

        $this->assertGreaterThan(0, $linked, 'No guidance rule names a help topic.');
    }

    /** Every line-item kind's own topic exists — the wizard builds its key by convention. */
    public function test_every_insurance_kind_has_a_topic(): void
    {
        $registry = $this->registry();

        foreach (InsuranceLineItemKind::cases() as $kind) {
            $key = 'insurance-kind-'.str_replace('_', '-', $kind->value);
            $this->assertTrue($registry->has($key), "No help topic [{$key}] for kind [{$kind->value}].");
        }
    }

    public function test_a_topic_may_only_use_a_declared_category(): void
    {
        $declared = array_map(fn (HelpCategory $c) => $c->value, HelpCategory::cases());

        foreach ($this->registry()->all() as $topic) {
            $this->assertContains($topic->category->value, $declared);
        }
    }

    public function test_the_parser_rejects_a_file_with_no_frontmatter(): void
    {
        $this->expectException(RuntimeException::class);

        (new HelpParser)->parse('broken', "# Just a heading\n\nNo frontmatter here.");
    }

    public function test_the_parser_rejects_an_unknown_frontmatter_key(): void
    {
        $this->expectException(RuntimeException::class);

        (new HelpParser)->parse('broken', "---\ntitle: A\nsummary: B\ncategory: reference\nsubtitle: nope\n---\nBody.");
    }

    public function test_the_parser_rejects_an_unknown_category(): void
    {
        $this->expectException(RuntimeException::class);

        (new HelpParser)->parse('broken', "---\ntitle: A\nsummary: B\ncategory: nonsense\n---\nBody.");
    }

    public function test_the_parser_rejects_half_a_cta(): void
    {
        $this->expectException(RuntimeException::class);

        (new HelpParser)->parse('broken', "---\ntitle: A\nsummary: B\ncategory: reference\ncta: Go\n---\nBody.");
    }

    public function test_the_parser_reads_a_bracketed_related_list(): void
    {
        $topic = (new HelpParser)->parse(
            'sample',
            "---\ntitle: A\nsummary: B\ncategory: reference\nrelated: [one, two]\n---\nBody text.",
        );

        $this->assertSame(['one', 'two'], $topic->related);
        $this->assertStringContainsString('Body text.', $topic->body);
    }

    /**
     * Raw HTML in a topic renders as text.
     *
     * The corpus is in-repo so nothing hostile can reach it, but the body is the
     * one string in this app assigned to innerHTML, and a test is cheaper than
     * remembering why that is safe.
     */
    public function test_raw_html_in_a_body_is_escaped(): void
    {
        $topic = (new HelpParser)->parse(
            'sample',
            "---\ntitle: A\nsummary: B\ncategory: reference\n---\n<script>alert(1)</script>",
        );

        $this->assertStringNotContainsString('<script>', $topic->body);
    }

    public function test_by_category_drops_empty_shelves_and_keeps_enum_order(): void
    {
        $sections = $this->registry()->byCategory($this->registry()->all());

        $order = array_map(fn (array $s) => $s['category'], $sections);
        $expected = array_values(array_filter(HelpCategory::cases(), fn ($c) => in_array($c, $order, true)));

        $this->assertSame($expected, $order);

        foreach ($sections as $section) {
            $this->assertNotEmpty($section['topics']);
        }
    }

    public function test_the_parser_rejects_an_order_that_is_not_a_whole_number(): void
    {
        $this->expectException(RuntimeException::class);

        (new HelpParser)->parse('broken', "---\ntitle: A\nsummary: B\ncategory: reference\norder: first\n---\nBody.");
    }

    /**
     * A chapter's layout: the topic named for the chapter leads, grouped
     * siblings come out as their own list, and everything sorts by `order`
     * before key. An empty chapter is null, which is what the page 404s on.
     */
    public function test_a_chapter_splits_its_overview_rows_and_groups_in_reading_order(): void
    {
        $dir = sys_get_temp_dir().'/help-chapter-'.uniqid();
        mkdir($dir);

        $files = [
            'budgeting' => "category: budgeting\n",
            'zeta' => "category: budgeting\norder: 1\n",
            'alpha' => "category: budgeting\n",
            'kind-b' => "category: budgeting\ngroup: Kinds\norder: 21\n",
            'kind-a' => "category: budgeting\ngroup: Kinds\norder: 20\n",
        ];

        foreach ($files as $key => $front) {
            file_put_contents("{$dir}/{$key}.md", "---\ntitle: {$key}\nsummary: S\n{$front}---\nBody.");
        }

        try {
            $registry = new HelpRegistry(new HelpParser, $dir);
            $chapter = $registry->chapter(HelpCategory::Budgeting);
            $keys = fn (array $topics) => array_map(fn (HelpTopic $t) => $t->key, $topics);

            $this->assertSame('budgeting', $chapter['overview']->key);
            $this->assertSame(['zeta', 'alpha'], $keys($chapter['topics']));
            $this->assertSame(['Kinds'], array_keys($chapter['groups']));
            $this->assertSame(['kind-a', 'kind-b'], $keys($chapter['groups']['Kinds']));
            $this->assertNull($registry->chapter(HelpCategory::Reference));
        } finally {
            array_map('unlink', glob("{$dir}/*.md"));
            rmdir($dir);
        }
    }
}
