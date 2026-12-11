<?php

namespace Tests\Feature;

use App\Help\HelpRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_index_links_every_chapter_that_has_topics(): void
    {
        $this->signIn();

        $response = $this->get('/help')->assertOk();

        foreach ($this->app->make(HelpRegistry::class)->byCategory() as $section) {
            $response->assertSee(route('help.chapter', $section['category']), false)
                ->assertSee($section['category']->label(), false);
        }
    }

    /** No topic is stranded: every one is reachable from its chapter's page. */
    public function test_every_topic_is_linked_from_its_chapter(): void
    {
        $this->signIn();

        foreach ($this->app->make(HelpRegistry::class)->byCategory() as $section) {
            $response = $this->get(route('help.chapter', $section['category']))->assertOk();

            foreach ($section['topics'] as $topic) {
                $response->assertSee(route('help.show', $topic->key), false);
            }
        }
    }

    public function test_a_chapter_leads_with_its_overview_and_grids_its_groups(): void
    {
        $this->signIn();

        $this->get('/help/chapter/bringing-data-in')
            ->assertOk()
            ->assertSee('Start here')
            ->assertSee('From another app')
            ->assertSeeInOrder(['Importing a transaction file', 'Importing a year of totals']);
    }

    public function test_an_unknown_chapter_is_a_404(): void
    {
        $this->signIn();

        $this->get('/help/chapter/not-a-chapter')->assertNotFound();
    }

    public function test_a_topic_links_back_to_its_chapter(): void
    {
        $this->signIn();

        $this->get('/help/import-ledger-csv')
            ->assertOk()
            ->assertSee(route('help.chapter', 'bringing-data-in'), false);
    }

    public function test_a_trail_under_the_header_leads_back_up(): void
    {
        $this->signIn();

        // A topic: the shelf, then its chapter, between the header and the
        // article, and not the topic itself, which is the title.
        $this->get('/help/import-ledger-csv')
            ->assertOk()
            ->assertSeeInOrder([
                '<h1>Importing a transaction file</h1>',
                'class="help-trail"',
                'href="'.route('help.index').'">Help</a>',
                'href="'.route('help.chapter', 'bringing-data-in').'">Bringing your data in</a>',
                '</nav>',
                'help-article',
            ], false);

        $this->get('/help/chapter/budgeting')
            ->assertOk()
            ->assertSeeInOrder(['<h1>', 'class="help-trail"', 'href="'.route('help.index').'">Help</a>', '</nav>', 'card-subordinate'], false);

        // The index is the top: nothing above it to lead back to.
        $this->get('/help')->assertOk()->assertDontSee('help-trail', false);

        // The window keeps it; help-popout.js keeps its links in the window.
        $this->get('/help/import-ledger-csv?popout=1')->assertOk()->assertSee('class="help-trail"', false);
    }

    public function test_the_contents_panel_lists_every_topic_and_marks_the_page(): void
    {
        $this->signIn();
        $registry = app(HelpRegistry::class);

        $topic = $this->get('/help/import-ledger-csv')
            ->assertOk()
            ->assertSee('id="helpLayout"', false)
            ->assertSee('data-view-pref="help.show_contents"', false)
            // Closed until the reader asks for it.
            ->assertDontSee('help-layout show-contents', false);

        $this->assertDoesNotMatchRegularExpression('/data-view-pref-class="show-contents"\s+checked/', $topic->getContent());
        $this->assertCurrent(route('help.show', 'import-ledger-csv'), $topic->getContent());

        foreach ($registry->all() as $key => $_) {
            $topic->assertSee('href="'.route('help.show', $key).'"', false);
        }

        // A chapter page marks the chapter, since no topic is the page.
        $this->assertCurrent(route('help.chapter', 'budgeting'), $this->get('/help/chapter/budgeting')->assertOk()->getContent());

        // The index is the contents already.
        $this->get('/help')->assertOk()->assertDontSee('helpLayout', false)->assertDontSee('help.show_contents', false);

        // Asked for once, open on every help page from then on, toggle checked.
        $this->putJson(route('settings.view-preference.update'), ['key' => 'help.show_contents', 'value' => true])
            ->assertSuccessful();

        $open = $this->get('/help/retirement')
            ->assertOk()
            ->assertSee('class="help-layout show-contents"', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/data-view-pref-class="show-contents"\s+checked/', $open);
    }

    /** The contents panel's link to $url is the one marked as the page being read. */
    private function assertCurrent(string $url, string $html): void
    {
        $this->assertMatchesRegularExpression('/href="'.preg_quote($url, '/').'"\s+aria-current="page"/', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'), 'exactly one entry is current');
    }

    public function test_a_topic_renders_as_a_page(): void
    {
        $this->signIn();

        $this->get('/help/getting-started')
            ->assertOk()
            ->assertSee('Getting started')
            // The rendered Markdown, not the raw source.
            ->assertSee('<h2', false);
    }

    public function test_getting_started_leads_to_the_setup_and_every_link_on_it_resolves(): void
    {
        $this->signIn();

        $html = $this->get('/help/getting-started')->assertOk()
            ->assertSee('href="'.route('budget.setup.start').'"', false)
            ->assertSee('Set up step by step')
            ->getContent();

        preg_match_all('#href="(?:'.preg_quote(url('/'), '#').')?(/help/[a-z0-9-]+)"#', $html, $links);
        $this->assertNotEmpty($links[1]);
        foreach (array_unique($links[1]) as $link) {
            $this->get($link)->assertOk();
        }

        // The dashboard's help link still lands here.
        $this->get(route('help.for', 'dashboard'))->assertRedirect(route('help.show', 'getting-started'));
    }

    public function test_a_topic_renders_as_json_for_the_modal(): void
    {
        $this->signIn();

        $this->getJson('/help/getting-started')
            ->assertOk()
            ->assertJsonStructure(['key', 'title', 'summary', 'category', 'body', 'url', 'related']);
    }

    public function test_an_unknown_topic_is_a_404_on_both_surfaces(): void
    {
        $this->signIn();

        $this->get('/help/not-a-topic')->assertNotFound();
        $this->getJson('/help/not-a-topic')->assertNotFound();
    }

    public function test_help_requires_signing_in(): void
    {
        $this->get('/help')->assertRedirect('/login');
        $this->get('/help/getting-started')->assertRedirect('/login');
    }

    /**
     * Turning the ledger off withholds no documentation.
     *
     * The opposite of ExplainRegistry's rule, and deliberately so: a topic about
     * the transaction ledger is what somebody reads while deciding whether to
     * turn it on. See the note in HelpRegistry.
     */
    public function test_no_topic_is_withheld_when_accounts_are_off(): void
    {
        $user = $this->signIn();

        $user->settings()->create(['accounts_enabled' => false]);
        $user->refresh()->setRelation('settings', $user->settings()->first());

        $this->get('/help/chapter/bringing-data-in')->assertOk()->assertSee('Importing a transaction file');
        $this->get('/help/import-ledger-csv')
            ->assertOk()
            // And it says so, rather than leaving the reader to discover the
            // importer is missing when they go looking for it.
            ->assertSee('Settings → General', false);
    }

    /** Every help page offers to pop out, and none does so from inside the window. */
    public function test_every_help_page_offers_the_pop_out_and_the_window_does_not(): void
    {
        $this->signIn();

        foreach (['/help', '/help/chapter/budgeting', '/help/budget-planner'] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('data-help-popout', false)
                ->assertSee('target="finuoso-help"', false)
                ->assertSee('popout=1', false);

            $this->get($url.'?popout=1')
                ->assertOk()
                ->assertDontSee('data-help-popout', false);
        }
    }

    /** The window is the page and nothing else: no navbar, no footer, no dialogs. */
    public function test_the_pop_out_window_draws_no_chrome(): void
    {
        $this->signIn();

        $this->get('/help/budget-planner')
            ->assertSee('navbar', false)
            ->assertSee('app-footer', false);

        $this->get('/help/budget-planner?popout=1')
            ->assertOk()
            ->assertSee('class="help-popout"', false)
            ->assertSee('The budget planner')
            ->assertDontSee('navbar', false)
            ->assertDontSee('app-footer', false)
            ->assertDontSee('id="helpModal"', false);
    }

    /**
     * The button carries the topic's call to action, which is where the
     * launching tab goes once the reader has browsed around help — and carries
     * nothing on a topic without one, so the tab goes back instead.
     */
    public function test_the_pop_out_button_carries_the_topics_call_to_action(): void
    {
        $this->signIn();

        $this->get('/help/budget-planner')
            ->assertSee('data-popout-return="'.route('budget.index').'"', false);

        $this->get('/help/bringing-data-in')
            ->assertSee('data-help-popout', false)
            ->assertDontSee('data-popout-return', false);
    }

    public function test_the_modal_payload_is_unchanged_by_pop_out(): void
    {
        $this->signIn();

        $this->getJson('/help/budget-planner?popout=1')
            ->assertOk()
            ->assertJsonPath('key', 'budget-planner');
    }

    /** The menu's Help opens on the topic about the page the reader is on. */
    public function test_the_menu_help_is_aimed_at_the_current_page(): void
    {
        $this->signIn();

        $this->get('/savings-goals')
            ->assertOk()
            ->assertSee(route('help.for', 'savings-goals.index'), false);

        // On help itself it is the index, not a resolver that would answer the same.
        $this->get('/help/budget-planner')
            ->assertSee('href="'.route('help.index').'">Help</a>', false)
            ->assertDontSee(route('help.for', 'help.show'), false);
    }

    public function test_help_for_a_page_lands_on_its_topic_or_the_index(): void
    {
        $this->signIn();

        $this->get(route('help.for', 'budget.index'))->assertRedirect(route('help.show', 'budget-planner'));
        $this->get(route('help.for', 'health-insurance.care'))->assertRedirect(route('help.show', 'health-insurance-care-estimate'));
        // Nothing written about it yet, or not a page at all: the shelf of chapters.
        $this->get(route('help.for', 'settings.appearance'))->assertRedirect(route('help.index'));
        $this->get(route('help.for', 'no.such.page'))->assertRedirect(route('help.index'));
    }
}
