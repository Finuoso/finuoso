<?php

namespace Tests\Unit;

use App\Support\SourceCode;
use Tests\TestCase;

/**
 * The "Source Code" link is the AGPL's offer of the running version's source,
 * so it must name that version, and an operator running changed code must be
 * able to point it at their own.
 */
class SourceCodeTest extends TestCase
{
    public function test_a_build_without_a_ref_links_its_version_tag(): void
    {
        config()->set('finuoso.about.source_url', '');
        config()->set('finuoso.about.source_ref', '');
        config()->set('finuoso.about.version', '0.4.0');

        $this->assertSame('https://github.com/Finuoso/finuoso/tree/v0.4.0', SourceCode::url());

        // A version written with its v already does not become vv.
        config()->set('finuoso.about.version', 'v0.4.0');
        $this->assertSame('v0.4.0', SourceCode::ref());
    }

    public function test_unreleased_code_without_a_ref_links_the_repository(): void
    {
        config()->set('finuoso.about.source_url', '');
        config()->set('finuoso.about.source_ref', '');
        config()->set('finuoso.about.version', '0.5.0-dev');

        // No v0.5.0-dev tag exists, so naming one would be a 404.
        $this->assertNull(SourceCode::ref());
        $this->assertSame('https://github.com/Finuoso/finuoso', SourceCode::url());
    }

    public function test_an_image_links_the_tag_or_commit_it_was_built_from(): void
    {
        config()->set('finuoso.about.source_url', '');
        config()->set('finuoso.about.version', '0.4.0');
        config()->set('finuoso.about.source_ref', '0123456789abcdef0123456789abcdef01234567');

        $this->assertSame(
            'https://github.com/Finuoso/finuoso/tree/0123456789abcdef0123456789abcdef01234567',
            SourceCode::url(),
        );
    }

    public function test_an_operator_running_changed_code_names_their_own_source(): void
    {
        config()->set('finuoso.about.source_ref', 'v0.4.0');
        config()->set('finuoso.about.source_url', 'https://git.example.test/me/finuoso');

        $this->assertSame('https://git.example.test/me/finuoso', SourceCode::url());
    }
}
