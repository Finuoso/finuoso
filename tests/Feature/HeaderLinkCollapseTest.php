<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The `collapse` prop on <x-explain-link> and <x-help-link>: in a header the link
 * drops to its ? below a breakpoint rather than wrapping beside the title. The
 * label stays in the markup either way, visually hidden rather than removed, so a
 * screen reader still says what the bare ? opens.
 */
class HeaderLinkCollapseTest extends TestCase
{
    public static function links(): array
    {
        return [
            'explain' => ['<x-explain-link key="insurance.needed" %s />', 'How is this worked out?'],
            'help' => ['<x-help-link key="bank-sync" %s />', 'What is this?'],
        ];
    }

    #[DataProvider('links')]
    public function test_without_collapse_nothing_changes(string $tag, string $label): void
    {
        $html = Blade::render(sprintf($tag, ''));

        $this->assertStringContainsString('<span class="explain-link-label">'.$label.'</span>', $html);
        $this->assertStringNotContainsString('explain-link-collapse', $html);
        $this->assertStringNotContainsString('title=', $html);
    }

    #[DataProvider('links')]
    public function test_collapse_hides_the_label_below_the_breakpoint_but_keeps_it(string $tag, string $label): void
    {
        $html = Blade::render(sprintf($tag, 'collapse="md"'));

        $this->assertStringContainsString('explain-link-collapse-md', $html);
        $this->assertStringContainsString('title="'.$label.'"', $html);
        $this->assertStringContainsString('<span class="explain-link-label">'.$label.'</span>', $html);
    }
}
