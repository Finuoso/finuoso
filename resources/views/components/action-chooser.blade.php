@props(['id', 'actions' => [], 'collapse' => 'sm', 'label' => 'Add', 'title' => 'Add'])

{{--
    A page's primary command that has more than one path, such as the Needs
    Analysis' "Add common items" and "Add Line Item". Where there is room, each
    path is its own button. Below the breakpoint they fold into one "Add" that
    opens a chooser: a modal of big list-group rows, each a title and a sentence,
    in the style of the category setup modal.

    Sibling to x-toolbar-actions and built on the same trick: CSS cannot move a
    DOM node, so every action is declared once and rendered twice (inline, and as
    a row in the chooser), and a breakpoint class decides which copy shows. The
    difference is what is being collapsed. The toolbar's menu takes secondary
    commands, where a bare ellipsis is enough. These are the page's main command,
    so the button keeps saying Add, and the chooser has room for the sentence that
    tells the two paths apart. See the action chooser rule.

    An action is ['label' => …, 'description' => …] plus 'href' => … or
    'modal' => '#someModal', with optional 'primary' => true (the inline button's
    weight) and 'attrs' => [...], merged onto both copies. A modal row hands over
    with Bootstrap's own data API, which hides the open chooser before it shows the
    target. The row is the show event's relatedTarget, so a data-mode in 'attrs'
    reaches the target's handler exactly as it did from the inline button. No
    script of its own.

    The same trap as the toolbar: every action exists twice, so a page script must
    never reach one by id. data-chooser-action="<label>" is on both copies; query
    that. The dialog is pushed to the layout's modals stack rather than written in
    place, since its usual place is a card header.
--}}

@php
    $inline = 'd-none d-'.$collapse.'-inline-block';
    $folded = 'd-'.$collapse.'-none';
    $attrs = fn (array $action) => collect($action['attrs'] ?? [])
        ->map(fn ($v, $k) => e($k).'="'.e($v).'"')->join(' ');
@endphp

@if ($actions !== [])
    <div {{ $attributes->class('d-flex align-items-center gap-2') }}>
        @foreach ($actions as $action)
            @if (isset($action['href']))
                <a class="btn btn-sm {{ ($action['primary'] ?? false) ? 'btn-primary' : 'btn-outline-secondary' }} {{ $inline }}" href="{{ $action['href'] }}"
                   data-chooser-action="{{ $action['label'] }}" {!! $attrs($action) !!}>{{ $action['label'] }}</a>
            @elseif (isset($action['modal']))
                <button type="button" class="btn btn-sm {{ ($action['primary'] ?? false) ? 'btn-primary' : 'btn-outline-secondary' }} {{ $inline }}"
                        data-chooser-action="{{ $action['label'] }}"
                        data-bs-toggle="modal" data-bs-target="{{ $action['modal'] }}"
                        {!! $attrs($action) !!}>{{ $action['label'] }}</button>
            @endif
        @endforeach

        {{-- On the narrowest phones the folded button is the + alone (action-chooser-fold
             in app.scss). Its label stays for a screen reader and as the title. --}}
        <button type="button" class="btn btn-sm btn-primary action-chooser-fold {{ $folded }}"
                data-bs-toggle="modal" data-bs-target="#{{ $id }}" title="{{ $label }}">
            <x-icon-plus class="action-chooser-icon" /><span class="action-chooser-label">{{ $label }}</span>
        </button>
    </div>

    @push('modals')
        <div class="modal fade" id="{{ $id }}" tabindex="-1" aria-labelledby="{{ $id }}Title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="{{ $id }}Title">{{ $title }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="list-group">
                            @foreach ($actions as $action)
                                @if (isset($action['href']))
                                    <a class="list-group-item list-group-item-action p-3" href="{{ $action['href'] }}"
                                       data-chooser-action="{{ $action['label'] }}" {!! $attrs($action) !!}>
                                        <span class="d-block fw-bold">{{ $action['label'] }}</span>
                                        <span class="d-block small text-muted">{{ $action['description'] ?? '' }}</span>
                                    </a>
                                @elseif (isset($action['modal']))
                                    <button type="button" class="list-group-item list-group-item-action p-3 text-start"
                                            data-chooser-action="{{ $action['label'] }}"
                                            data-bs-toggle="modal" data-bs-target="{{ $action['modal'] }}"
                                            {!! $attrs($action) !!}>
                                        <span class="d-block fw-bold">{{ $action['label'] }}</span>
                                        <span class="d-block small text-muted">{{ $action['description'] ?? '' }}</span>
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endpush
@endif
