{{--
    One owner's milestones, listed — the rows only. The two surfaces frame it
    differently and so render their own heading: the Overview gives it a
    card-header like every other card on that page, while a strategy card is
    already inside a card body and takes an inline sub-heading.

    Shared because they list the same thing about different owners. The
    situation's are facts every course inherits; a strategy's are its own
    proposals. $owner null vs a strategy is the whole difference, and it decides
    only which route the Add button posts to.

    Expects: $milestones, $milestoneNarration, $blurb.
--}}
@if ($milestones->isEmpty())
    <p class="text-body-secondary small mb-0">{{ $blurb }}</p>
@else
    <ul class="list-unstyled mb-0">
        @foreach ($milestones as $milestone)
            @php($told = $milestoneNarration[$milestone->id] ?? null)
            <li class="d-flex justify-content-between align-items-start gap-2 py-2 {{ $loop->first ? '' : 'border-top' }}">
                <span class="small">
                    <strong>{{ $milestone->whenLabel() }}</strong>
                    — {{ $told['summary'] ?? 'Unknown milestone' }}
                    @foreach ($told['notices'] ?? [] as $notice)
                        <div class="text-warning-emphasis">{{ $notice }}</div>
                    @endforeach
                    @if ($milestone->note)
                        <div class="text-body-secondary">{{ $milestone->note }}</div>
                    @endif
                </span>
                <span class="text-nowrap">
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0"
                            data-bs-toggle="modal" data-bs-target="#milestoneModal"
                            data-mode="edit"
                            data-id="{{ $milestone->id }}"
                            data-type="{{ $milestone->type }}"
                            data-anchor="{{ $milestone->anchor->value }}"
                            data-offset="{{ $milestone->anchor_offset }}"
                            data-note="{{ $milestone->note }}"
                            data-params="{{ json_encode($milestone->params ?? []) }}">Edit</button>
                    <form class="d-inline" method="post"
                          action="{{ route('retirement.milestones.destroy', $milestone) }}"
                          data-confirm="Remove this milestone?">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-outline-danger py-0">Remove</button>
                    </form>
                </span>
            </li>
        @endforeach
    </ul>
@endif
