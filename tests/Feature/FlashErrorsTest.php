<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * The red flash at the top of a page after a refused post is one component with
 * an X at the right, so no page can quietly go back to a hand-written copy.
 */
class FlashErrorsTest extends TestCase
{
    use RefreshDatabase;

    /** The web middleware shares $errors with every view, components included; do the same by hand. */
    private function render(string $template, ViewErrorBag $bag): string
    {
        view()->share('errors', $bag);

        return (string) $this->blade($template);
    }

    public function test_the_flash_is_dismissible_and_says_the_first_error(): void
    {
        $bag = (new ViewErrorBag)->put('default', new MessageBag(['a' => ['First.'], 'b' => ['Second.']]));

        $html = $this->render('<x-flash-errors />', $bag);

        $this->assertStringContainsString('alert-dismissible', $html);
        $this->assertStringContainsString('data-bs-dismiss="alert"', $html);
        $this->assertStringContainsString('First.', $html);
        $this->assertStringNotContainsString('Second.', $html);
    }

    public function test_the_all_form_lists_every_error(): void
    {
        $bag = (new ViewErrorBag)->put('default', new MessageBag(['a' => ['First.'], 'b' => ['Second.']]));

        $html = $this->render('<x-flash-errors all />', $bag);

        $this->assertStringContainsString('First.', $html);
        $this->assertStringContainsString('Second.', $html);
    }

    public function test_it_renders_nothing_without_errors(): void
    {
        $this->assertSame('', trim($this->render('<x-flash-errors />', new ViewErrorBag)));
    }

    public function test_no_view_hand_writes_the_flash_again(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            if ($file->getFilename() === 'flash-errors.blade.php') {
                continue;
            }
            $this->assertStringNotContainsString(
                '@if ($errors->any())',
                File::get($file->getPathname()),
                "{$file->getRelativePathname()} hand-writes the error flash; use x-flash-errors.",
            );
        }
    }
}
