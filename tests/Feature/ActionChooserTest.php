<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * <x-action-chooser> is a cross-cutting mechanic, so this pins its contract rather
 * than any page that uses it. Like <x-toolbar-actions> it renders every action
 * twice, inline and as a row in the chooser, and lets a breakpoint pick. A copy
 * missing from either half is an action that vanishes at some width and nothing
 * else would notice, which is what most of this checks.
 */
class ActionChooserTest extends TestCase
{
    private function render(string $collapse = 'sm'): string
    {
        // The chooser pushes its dialog to the layout's modals stack, so the stack
        // is printed after the component in the same render.
        return Blade::render(
            '<x-action-chooser id="testChooser" title="Add to this" :collapse="$collapse" :actions="$actions" />'
                ."@stack('modals')",
            [
                'collapse' => $collapse,
                'actions' => [
                    ['label' => 'Guided setup', 'description' => 'Walks through it.', 'href' => '/guided'],
                    [
                        'label' => 'Add one', 'description' => 'One row.', 'modal' => '#itemModal',
                        'primary' => true, 'attrs' => ['data-mode' => 'new'],
                    ],
                ],
            ],
        );
    }

    public function test_every_action_is_rendered_inline_and_in_the_chooser(): void
    {
        $html = $this->render();

        foreach (['Guided setup', 'Add one'] as $label) {
            $this->assertSame(2, substr_count($html, 'data-chooser-action="'.$label.'"'), $label);
        }
        $this->assertStringContainsString('id="testChooser"', $html);
        $this->assertStringContainsString('Add to this', $html);
        $this->assertStringContainsString('Walks through it.', $html);
    }

    public function test_the_breakpoint_reaches_both_halves(): void
    {
        $html = $this->render('md');

        $this->assertSame(2, substr_count($html, 'd-none d-md-inline-block'));
        $this->assertStringContainsString('btn-primary action-chooser-fold d-md-none', $html);
        $this->assertStringNotContainsString('d-sm-', $html);
    }

    public function test_a_modal_action_hands_over_from_both_copies_with_its_attributes(): void
    {
        $html = $this->render();

        $this->assertSame(2, substr_count($html, 'data-bs-target="#itemModal"'));
        // The target modal's show handler reads data-mode off whichever copy opened
        // it, so both must carry it.
        $this->assertSame(2, substr_count($html, 'data-mode="new"'));
        $this->assertSame(2, substr_count($html, 'href="/guided"'));
        // The folded button opens the chooser itself.
        $this->assertStringContainsString('data-bs-target="#testChooser"', $html);
    }

    public function test_only_a_primary_action_takes_the_primary_weight_inline(): void
    {
        $html = $this->render();

        $this->assertMatchesRegularExpression('/btn-outline-secondary d-none d-sm-inline-block" href="\/guided"/', $html);
        $this->assertMatchesRegularExpression('/btn btn-sm btn-primary d-none d-sm-inline-block"\s+data-chooser-action="Add one"/', $html);
    }

    public function test_the_folded_button_keeps_its_label_for_when_it_shows_only_the_plus(): void
    {
        $html = $this->render();

        // On the narrowest phones the label is visually hidden (app.scss), so it
        // must stay in the markup, and the title carries it for a pointer.
        $this->assertStringContainsString('<span class="action-chooser-label">Add</span>', $html);
        $this->assertMatchesRegularExpression('/action-chooser-fold[^"]*"\s+data-bs-toggle="modal" data-bs-target="#testChooser" title="Add"/', $html);
    }

    public function test_no_actions_renders_nothing(): void
    {
        $html = Blade::render('<x-action-chooser id="empty" :actions="[]" />'."@stack('modals')");

        $this->assertSame('', trim($html));
    }
}
