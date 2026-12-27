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
                    @if ($told['unsettled'] ?? null)
                        <div class="text-warning-emphasis mt-1">{{ $told['unsettled']['question'] }}</div>
                        <div class="d-flex flex-wrap gap-2 my-1">
                            @foreach ($told['unsettled']['choices'] as $choice)
                                <form method="post" action="{{ route('retirement.milestones.update', $milestone) }}">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="anchor" value="{{ $milestone->anchor->value }}">
                                    <input type="hidden" name="anchor_offset" value="{{ $milestone->anchor_offset }}">
                                    <input type="hidden" name="note" value="{{ $milestone->note }}">
                                    @foreach ($choice['params'] as $param => $value)
                                        <input type="hidden" name="params[{{ $param }}]" value="{{ $value }}">
                                    @endforeach
                                    <button type="submit" class="btn btn-sm btn-outline-primary py-0">{{ $choice['label'] }}</button>
                                </form>
                            @endforeach
                        </div>
                    @endif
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
