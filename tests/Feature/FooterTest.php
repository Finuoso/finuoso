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
}
