@props(['actions' => [], 'collapse' => 'xl', 'label' => 'More actions'])

{{--
    A toolbar's action cluster, which collapses into a ⋯ menu instead of wrapping
    onto a second row.

    Each action is declared **once** and rendered **twice** — as an inline button and
    as a dropdown item — with a breakpoint class deciding which of the two is visible.
    CSS cannot move a DOM node, so rendering both is what "collapse" means here; it is
    the same trick the ledger's Date column already uses, where `Mar 1, 2026` and
    `3/1/26` are both in the markup and the viewport picks. The alternative — a module
    that measures the row and moves the overflow into a menu — was rejected twice over:
    it paints once at the wrong layout before it runs, and jsdom implements no layout,
    so it could not be covered the way every other module under resources/js is.

    Named for the cluster rather than the row: `.grid-toolbar` in app.scss already means
    the strip above a grid, and this component owns no layout of its own.

    An action is ['label' => …, 'href' => …] or ['label' => …, 'modal' => '#someModal'],
    or neither — a plain button that does nothing on its own, for a control a page
    script owns (the ledger's Select, which flips a mode rather than navigating).
    Optionally with 'attrs' => ['key' => 'value'] merged onto both renderings. Whether
    an action appears at all is the caller's business — the ledger's Export is behind a
    has-rows check and stays there — so there is no `when` key to get wrong.

    The third form is why the branch below is an explicit `modal` check rather than an
    `@else`: an action declaring neither key used to fall through the modal arm and
    render `data-bs-target=""`, a toggle wired to nothing. It failed by doing nothing
    when pressed, which is the hardest kind of broken to notice in a menu.

    One trap, and it is the only thing this component adds that an ordinary
    `d-none`/`d-*-none` pair does not: every action exists twice, so a page script must
    never reach one by `id`. `data-toolbar-action="<label>"` is on both renderings for
    exactly that — query it and act on all of them. It is also what lets a test assert
    the pair is matched, since an action present in only one rendering is an action
    that disappears at some width and nothing else would catch it.
--}}

@php
    $hidden = 'd-none d-'.$collapse.'-inline-block';
    $menuOnly = 'd-'.$collapse.'-none';
@endphp

@if ($actions !== [])
    <div {{ $attributes->class('d-flex align-items-center gap-2') }}>
        @foreach ($actions as $action)
            @if (isset($action['href']))
                <a class="btn btn-sm btn-outline-secondary {{ $hidden }}" href="{{ $action['href'] }}"
                   data-toolbar-action="{{ $action['label'] }}"
                   @foreach ($action['attrs'] ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach
                >{{ $action['label'] }}</a>
            @elseif (isset($action['modal']))
                <button type="button" class="btn btn-sm btn-outline-secondary {{ $hidden }}"
                        data-toolbar-action="{{ $action['label'] }}"
                        data-bs-toggle="modal" data-bs-target="{{ $action['modal'] }}"
                        @foreach ($action['attrs'] ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach
                >{{ $action['label'] }}</button>
            @else
                <button type="button" class="btn btn-sm btn-outline-secondary {{ $hidden }}"
                        data-toolbar-action="{{ $action['label'] }}"
                        @foreach ($action['attrs'] ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach
                >{{ $action['label'] }}</button>
            @endif
        @endforeach

        {{-- No .dropdown-toggle: that class exists to draw a caret, and the ⋯ is
             already the affordance — a caret beside it says the same thing twice. --}}
        <div class="dropdown {{ $menuOnly }}">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown"
                    aria-expanded="false" aria-label="{{ $label }}" title="{{ $label }}">
                <x-icon-ellipsis />
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                @foreach ($actions as $action)
                    <li>
                        @if (isset($action['href']))
                            <a class="dropdown-item" href="{{ $action['href'] }}"
                               data-toolbar-action="{{ $action['label'] }}"
                               @foreach ($action['attrs'] ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach
                            >{{ $action['label'] }}</a>
                        @elseif (isset($action['modal']))
                            <button type="button" class="dropdown-item"
                                    data-toolbar-action="{{ $action['label'] }}"
                                    data-bs-toggle="modal" data-bs-target="{{ $action['modal'] }}"
                                    @foreach ($action['attrs'] ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach
                            >{{ $action['label'] }}</button>
                        @else
                            <button type="button" class="dropdown-item"
                                    data-toolbar-action="{{ $action['label'] }}"
                                    @foreach ($action['attrs'] ?? [] as $k => $v) {{ $k }}="{{ $v }}" @endforeach
                            >{{ $action['label'] }}</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
@endif
