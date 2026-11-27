<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The guest bundle rule (docs/frontend-rules.md): a page a signed-out visitor can
 * reach loads guest.js, never the whole application in app.js. Read from the
 * layout source because TestCase disables Vite, so no rendered page shows the
 * tags.
 */
class GuestBundleTest extends TestCase
{
    public function test_guest_layout_loads_the_guest_entry_only(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/guest.blade.php'));

        $this->assertStringContainsString("'resources/js/guest.js'", $layout);
        $this->assertStringNotContainsString('resources/js/app.js', $layout);
    }

    public function test_guest_entry_is_a_vite_input(): void
    {
        $config = file_get_contents(base_path('vite.config.js'));

        $this->assertStringContainsString("'resources/js/guest.js'", $config);
    }
}
