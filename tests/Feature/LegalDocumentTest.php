<?php

namespace Tests\Feature;

use App\Http\Controllers\LegalController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The privacy policy and the terms. the hosting operator's hardening checklist listed publishing these
 * as a Tier 1 item — the cheapest one on the list, and content rather than code —
 * which is exactly why it had sat there: nothing failed while it was undone.
 */
class LegalDocumentTest extends TestCase
{
    use RefreshDatabase;

    public static function documents(): array
    {
        return [
            'privacy policy' => ['/privacy', 'Privacy policy'],
            'terms of service' => ['/terms', 'Terms of service'],
        ];
    }

    #[DataProvider('documents')]
    public function test_a_guest_can_read_it(string $path, string $heading): void
    {
        // The whole point of these living outside the help corpus: the moment
        // somebody most wants to read a privacy policy is while deciding whether
        // to accept an invitation, and every route under /help is behind `auth`.
        $this->get($path)->assertOk()->assertSee($heading);
    }

    #[DataProvider('documents')]
    public function test_a_signed_in_reader_gets_it_with_their_navigation(string $path, string $heading): void
    {
        $this->signIn();

        $this->get($path)
            ->assertOk()
            ->assertSee($heading)
            ->assertSee('Back to About');
    }

    public function test_an_unknown_document_is_not_served(): void
    {
        // The route is a single {document} segment near the top of the file, so
        // its constraint is what stops it shadowing anything else.
        $this->get('/licence')->assertNotFound();
        $this->get('/privacy/../terms')->assertNotFound();
    }

    public function test_the_about_links_point_at_them_with_no_configuration(): void
    {
        // The failure this guards against is the one that actually happened for
        // months: the About page has always rendered these links and always
        // skipped an empty URL, so an unconfigured deployment showed no privacy
        // policy and nothing said so.
        $this->signIn();

        $this->get('/settings/about')
            ->assertOk()
            ->assertSee('/privacy', false)
            ->assertSee('/terms', false);
    }

    public function test_the_footer_carries_them_on_the_sign_in_page_too(): void
    {
        // Where a prospective user is standing when they want to read them.
        $this->get('/login')
            ->assertOk()
            ->assertSee('/privacy', false)
            ->assertSee('/terms', false);
    }

    public function test_the_terms_say_this_is_not_financial_advice(): void
    {
        // The one thing these documents exist to state, on an app that draws a
        // forty-year retirement projection and a debt payoff order. Pinned so an
        // edit cannot quietly drop it.
        $this->get('/terms')
            ->assertOk()
            ->assertSee('not financial advice');
    }

    public function test_the_privacy_policy_states_what_deletion_does_not_remove(): void
    {
        // It has to agree with App\Services\UserAccountDeleter, which keeps the
        // sign-in log and leaves an accepted invitation with its sender nulled.
        $this->get('/privacy')
            ->assertOk()
            ->assertSee('sign-in security log')
            ->assertSee('Settings → Your data');
    }

    public function test_the_privacy_policy_gives_a_locked_out_reader_a_route(): void
    {
        // The gap this closes: every data right the policy names is routed to
        // Settings → Your data, which is behind authentication — so the reader
        // it failed was precisely the one most likely to need it, somebody
        // locked out or suspended.
        config()->set('finuoso.about.support_contact', 'help@example.test');

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('Getting in touch')
            ->assertSee('help@example.test')
            ->assertSee('cannot sign in');
    }

    public function test_an_unconfigured_instance_says_so_rather_than_leaving_a_gap(): void
    {
        // Blank is the default, the convention every operator-shaped setting
        // follows. A policy that reads "no support address has been configured"
        // is a policy whose operator will notice; a silent gap is not.
        config()->set('finuoso.about.support_contact', '');

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('No support address has been configured')
            ->assertDontSee('{{support}}', false);
    }

    #[DataProvider('documents')]
    public function test_each_document_names_the_operator_once_configured(string $path, string $heading): void
    {
        config()->set('finuoso.about.operator_name', 'Example Holdings, LLC');

        $this->get($path)
            ->assertOk()
            ->assertSee($heading)
            ->assertSee('This instance of Finuoso is run by')
            ->assertSee('Example Holdings, LLC')
            ->assertDontSee('{{operator}}', false);
    }

    #[DataProvider('documents')]
    public function test_an_unnamed_operator_is_said_rather_than_left_blank(string $path, string $heading): void
    {
        config()->set('finuoso.about.operator_name', '');

        $this->get($path)
            ->assertOk()
            ->assertSee($heading)
            ->assertSee('No operator has been named for this instance')
            ->assertDontSee('{{operator}}', false);
    }

    /** The policy as a reader sees it: tags, entities and line wrapping gone. */
    private function privacyText(): string
    {
        $html = $this->get('/privacy')->assertOk()->getContent();

        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
    }

    public function test_the_privacy_policy_describes_the_digest_as_the_code_sends_it(): void
    {
        // finuoso:send-digest waits `digest.quiet_days` (22) and runs weekly.
        // The policy said "has not signed in for a week" for the release the
        // digest shipped in, which was true of neither half. It states no
        // number, so the config can move without making it false again.
        $this->assertGreaterThanOrEqual(14, config('finuoso.digest.quiet_days'), '"several weeks" stops being true');

        $text = $this->privacyText();
        $this->assertStringContainsString('has not signed in for several weeks, and no more than once a week', $text);
        $this->assertStringNotContainsString('has not signed in for a week', $text);
    }

    public function test_the_privacy_policy_says_what_connecting_an_assistant_shares_and_keeps(): void
    {
        // The MCP server (docs/mcp-rules.md). Each sentence pinned here is a
        // fact about the code: read-only scopes on a consent screen, the
        // vendor's terms rather than ours past that, the rows ConnectedApps
        // lists, and the card that ends it.
        $text = $this->privacyText();

        foreach ([
            'AI assistants, if you connect one',
            'The connection is read-only',
            "handled under that company's own terms and privacy policy, not this one",
            'its sign-in tokens, with the time it last checked in',
            'Disconnect the assistant under Settings → Security → Connected apps and devices',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $text);
        }
    }

    #[DataProvider('documents')]
    public function test_the_date_is_the_documents_own_not_the_files(string $path, string $heading): void
    {
        // A build stamps every file with the moment it was copied, so a date read
        // from the file system announced a new policy with every release.
        $file = resource_path('legal/'.ltrim($path, '/').'.md');
        touch($file, now()->addYear()->getTimestamp());

        [$stated] = LegalController::split(ltrim($path, '/'), file_get_contents($file));

        $this->get($path)
            ->assertOk()
            ->assertSee('Last updated '.$stated->format('j F Y').'.')
            ->assertDontSee('<p>updated:', false);
    }

    public function test_a_document_without_its_date_is_refused(): void
    {
        $this->expectException(RuntimeException::class);

        LegalController::split('terms', "# Terms of service\n\nNo date here.\n");
    }

    public function test_the_terms_require_an_adult(): void
    {
        $this->get('/terms')->assertOk()->assertSee('at least 18 years old');
    }

    public function test_fees_and_governing_law_are_absent_until_the_instance_states_them(): void
    {
        config()->set('finuoso.about.fees', '');
        config()->set('finuoso.about.governing_law', '');

        $this->get('/terms')
            ->assertOk()
            ->assertDontSee('<h2>Fees</h2>', false)
            ->assertDontSee('Governing law')
            ->assertDontSee('{{', false);
    }

    public function test_an_unrecognized_fees_value_renders_nothing_rather_than_a_guess(): void
    {
        config()->set('finuoso.about.fees', 'freee');

        $this->get('/terms')->assertOk()->assertDontSee('<h2>Fees</h2>', false);
    }

    public function test_the_retired_grandfathered_preset_renders_nothing(): void
    {
        // Removed in 0.6: a free plan for good is one operator's promise, so it
        // is theirs to write in a fees.md (docs/upgrade-notes.md, 0.6.0).
        config()->set('finuoso.about.fees', 'grandfathered');

        $this->get('/terms')
            ->assertOk()
            ->assertDontSee('<h2>Fees</h2>', false)
            ->assertDontSee('keeps a free plan');
    }

    /** A directory of the operator's own sections, as FINUOSO_LEGAL_PATH would name it. */
    private function operatorWrites(array $files): void
    {
        $directory = sys_get_temp_dir().'/finuoso-legal-'.bin2hex(random_bytes(6));
        File::makeDirectory($directory);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

        foreach ($files as $name => $contents) {
            File::put("{$directory}/{$name}.md", $contents);
        }

        config()->set('finuoso.about.legal_path', $directory);
    }

    public function test_an_operators_own_fees_replace_the_preset(): void
    {
        config()->set('finuoso.about.fees', 'free');
        $this->operatorWrites(['fees' => "---\nupdated: 2031-02-03\n---\nIt costs **two coconuts** a month.\n"]);

        $this->get('/terms')
            ->assertOk()
            ->assertSee('<h2>Fees</h2>', false)
            ->assertSee('It costs <strong>two coconuts</strong> a month.', false)
            ->assertDontSee('Using this instance of Finuoso costs nothing')
            // Newer than the bundled text, so it is the date the page states.
            ->assertSee('Last updated 3 February 2031.');

        $this->get('/privacy')->assertOk()->assertDontSee('3 February 2031');
    }

    public function test_an_older_section_leaves_the_documents_own_date(): void
    {
        $this->operatorWrites(['fees' => "---\nupdated: 2020-01-01\n---\nFree.\n"]);
        [$stated] = LegalController::split('terms', file_get_contents(resource_path('legal/terms.md')));

        $this->get('/terms')->assertOk()->assertSee('Last updated '.$stated->format('j F Y').'.');
    }

    public function test_an_operator_says_how_the_server_is_run(): void
    {
        $this->get('/privacy')
            ->assertOk()
            ->assertSee('How this server is run')
            ->assertSee('The operator has not described how this server is run')
            ->assertDontSee('{{', false);

        // The file it did not write leaves the preset in charge of the fees.
        config()->set('finuoso.about.fees', 'free');
        $this->operatorWrites(['hosting' => "---\nupdated: 2026-01-01\n---\nIt sits in a cupboard.\n"]);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('It sits in a cupboard.')
            ->assertDontSee('The operator has not described');
        $this->get('/terms')->assertOk()->assertSee('Using this instance of Finuoso costs nothing');
    }

    public function test_a_missing_directory_or_an_undated_section_is_refused_rather_than_dropped(): void
    {
        // A mount left out of a deploy must not quietly take a promise with it.
        $this->withoutExceptionHandling();
        config()->set('finuoso.about.legal_path', '/nowhere/legal');

        try {
            $this->get('/terms');
            $this->fail('A missing directory was read as nothing written.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('/nowhere/legal', $e->getMessage());
        }

        $this->operatorWrites(['fees' => 'No date here.']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/fees.md must open with');
        $this->get('/terms');
    }

    #[DataProvider('documents')]
    public function test_the_bundled_text_promises_nothing_about_one_operators_server(string $path, string $heading): void
    {
        // They ship to every self-hoster, whose agreement with their users this
        // becomes. Each of these was in the text and true of one server only.
        $text = preg_replace('/\s+/u', ' ', file_get_contents(resource_path('legal'.$path.'.md')));

        foreach (['nightly', 'kept offsite', 'encrypted before they leave', 'alerted on', 'small service', 'a month', '$'] as $claim) {
            $this->assertStringNotContainsString($claim, $text, "{$heading} makes one operator's promise: {$claim}");
        }
    }

    public function test_a_free_instance_says_so(): void
    {
        config()->set('finuoso.about.fees', 'free');

        $this->get('/terms')
            ->assertOk()
            ->assertSee('Using this instance of Finuoso costs nothing')
            ->assertDontSee('Paid plans');
    }

    public function test_the_governing_law_names_the_configured_jurisdiction(): void
    {
        config()->set('finuoso.about.governing_law', 'the State of Illinois');

        $this->get('/terms')
            ->assertOk()
            ->assertSee('Governing law')
            ->assertSee('governed by the laws of the State of Illinois')
            ->assertSee('courts located in the State of Illinois');
    }

    public function test_continued_use_after_a_change_is_stated_as_acceptance(): void
    {
        // Read as a reader sees it: the sentence wraps in the Markdown source.
        $text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($this->get('/terms')->assertOk()->getContent()), ENT_QUOTES));

        $this->assertStringContainsString(
            'If you keep using Finuoso after a change applies, you are agreeing to the revised terms.',
            $text,
        );
    }

    public function test_the_privacy_policy_names_every_cookie_and_what_the_browser_keeps(): void
    {
        $this->get('/privacy')
            ->assertOk()
            ->assertSee('session cookie')
            ->assertSee('security cookie')
            ->assertSee('remember-me cookie')
            ->assertSee("browser's own storage", false);
    }

    public function test_the_privacy_policy_covers_feedback_and_request_logs(): void
    {
        $this->get('/privacy')
            ->assertOk()
            ->assertSee('Feedback you send')
            ->assertSee('Request logs');
    }
}
