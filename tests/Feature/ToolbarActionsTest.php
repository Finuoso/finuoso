<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * <x-toolbar-actions> is a cross-cutting mechanic rather than a page, so what is
 * pinned here is its contract rather than any screen that uses it.
 *
 * The whole component rests on one idea: CSS cannot move a DOM node, so an action
 * that "collapses into a menu" is really an action rendered twice with a breakpoint
 * deciding which copy is visible. Everything below is a way of saying that the two
 * renderings stayed in step — a divergence between them is an action that works at
 * one viewport width and is missing at another, which nothing else would catch.
 */
class ToolbarActionsTest extends TestCase
{
    private function render(string $collapse = 'xl'): string
    {
        return Blade::render(
            '<x-toolbar-actions :collapse="$collapse" :actions="$actions" />',
            [
                'collapse' => $collapse,
                'actions' => [
                    ['label' => 'Import', 'href' => '/imports/new'],
                    ['label' => 'Export', 'modal' => '#someExportModal'],
                ],
            ],
        );
    }

    public function test_every_action_is_rendered_inline_and_in_the_menu(): void
    {
        $html = $this->render();

        foreach (['Import', 'Export'] as $label) {
            $this->assertSame(2, substr_count($html, 'data-toolbar-action="'.$label.'"'), $label);
        }

        // An href action is a link in both copies and a modal action is a button in
        // both: the kind of control must not change with the viewport either.
        $this->assertSame(1, substr_count($html, '<a class="btn btn-sm btn-outline-secondary d-none d-xl-inline-block" href="/imports/new"'));
        $this->assertSame(1, substr_count($html, '<a class="dropdown-item" href="/imports/new"'));
        $this->assertSame(2, substr_count($html, 'data-bs-target="#someExportModal"'));
    }

    /**
     * The breakpoint is stated once, as a prop, and has to reach both halves — the
     * inline copies and the menu that replaces them. A pair drawn at two different
     * breakpoints leaves a band of widths showing both or neither.
     */
    public function test_the_collapse_breakpoint_reaches_both_renderings(): void
    {
        $html = $this->render('lg');

        $this->assertSame(2, substr_count($html, 'd-none d-lg-inline-block'));
        $this->assertSame(1, substr_count($html, 'class="dropdown d-lg-none"'));
        $this->assertStringNotContainsString('d-xl-', $html);
    }

    /**
     * The third form: an action with neither an href nor a modal is a plain button
     * a page script owns (the ledger's Select, which flips a mode rather than going
     * anywhere). It used to fall through the modal arm and render
     * `data-bs-target=""` — a toggle wired to nothing, which fails by doing nothing
     * when pressed and so is invisible in a menu until somebody tries it.
     */
    public function test_an_action_with_no_destination_is_a_plain_button_in_both_renderings(): void
    {
        $html = Blade::render(
            '<x-toolbar-actions :actions="$actions" />',
            ['actions' => [['label' => 'Select']]],
        );

        $this->assertSame(2, substr_count($html, 'data-toolbar-action="Select"'));
        $this->assertStringNotContainsString('data-bs-target', $html);
        // Not a modal toggle in either copy — the only data-bs-toggle left is the
        // ⋯ menu's own dropdown.
        $this->assertSame(1, substr_count($html, 'data-bs-toggle='));
        $this->assertStringNotContainsString('data-bs-toggle="modal"', $html);
    }

    /** Nothing to collapse means no menu button standing on its own. */
    public function test_an_empty_action_list_renders_nothing(): void
    {
        $this->assertSame('', trim(Blade::render(
            '<x-toolbar-actions :actions="[]" />',
        )));
    }
}
