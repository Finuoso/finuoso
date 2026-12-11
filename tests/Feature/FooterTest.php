<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The footer is included by both layouts and is the bottom margin every page
 * gets — so it is a property of the layouts, not of any page, and what is
 * pinned here is that both of them carry it and that the policy links appear
 * only once they are configured.
 */
class FooterTest extends TestCase
{
    use RefreshDatabase;

    public function test_policy_links_render_only_when_configured(): void
    {
        $this->signIn();

        config()->set('finuoso.about.links', [
            ['label' => 'Privacy policy', 'url' => ''],
            ['label' => 'Terms of service', 'url' => 'https://example.test/terms'],
        ]);

        $response = $this->get('/dashboard')->assertOk();

        $response->assertSee('https://example.test/terms', false);
        $response->assertDontSee('Privacy policy');
    }

    public function test_it_names_the_copyright_holder_on_both_layouts(): void
    {
        // The guest layout first, signed out: the sign-in page.
        $this->get('/login')->assertOk()
            ->assertSee('Finuoso Labs, LLC')
            ->assertDontSee('All rights reserved');

        $this->signIn();

        $this->get('/dashboard')->assertOk()
            ->assertSee('Finuoso Labs, LLC')
            ->assertDontSee('All rights reserved');
    }

    /**
     * The license notice moved to About; what stays is the AGPL's offer of this
     * version's source, on both layouts, so a visitor who is not signed in
     * reaches it too.
     */
    public function test_it_links_this_versions_source_on_both_layouts(): void
    {
        config()->set('finuoso.about.source_ref', 'v0.4.0');
        $link = 'href="https://github.com/Finuoso/finuoso/tree/v0.4.0"';

        $this->get('/login')->assertOk()
            ->assertSee($link, false)
            ->assertSee('Source Code')
            ->assertDontSee('Free software under the GNU AGPL');

        $this->signIn();

        $this->get('/dashboard')->assertOk()
            ->assertSee($link, false)
            ->assertSee('Source Code')
            ->assertDontSee('Free software under the GNU AGPL');
    }
}
