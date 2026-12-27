{{--
    "Apply this plan" spelled out line by line, rendered up front rather than
    fetched on open — the General settings tab's AccountLinkReleaser modal is
    the precedent, and DebtPlanApplier::preview() runs no queries, so a card
    costs float work rather than a round trip.

    This is the whole of the safety net: applying rewrites real balances and
    can create real debt rows, and there is no undo. So every change is named
    with its before and after, and the confirming button is btn-danger.

    @param $plan     App\Models\DebtPlan
    @param $preview  App\Services\DebtPlanApplier::preview()
--}}
<div class="modal fade" id="applyModal{{ $plan->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form autocomplete="off"
              action="{{ route('debt-plans.apply', $plan) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Apply {{ $plan->name }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>These changes are written to your real debts and cannot be undone.</p>

                @if ($preview['debts'])
                    <h6 class="small text-uppercase text-muted">Debts you already have</h6>
                    <ul class="list-group list-group-flush mb-3">
                        @foreach ($preview['debts'] as $change)
                            <li class="list-group-item px-0">
                                <strong>{{ $change['name'] }}</strong>
                                @switch ($change['kind'])
                                    @case('cleared')
                                        &mdash; paid off:
                                        <x-money :amount="$change['from']" /> &rarr;
                                        <x-money :amount="$change['to']" />
                                        @break
                                    @case('balance')
                                        &mdash; balance
                                        <x-money :amount="$change['from']" /> &rarr;
                                        <x-money :amount="$change['to']" />
                                        @break
                                    @case('apr')
                                        &mdash; rate {{ rtrim(rtrim(number_format($change['from'], 2), '0'), '.') }}%
                                        &rarr; {{ rtrim(rtrim(number_format($change['to'], 2), '0'), '.') }}%
                                        @break
                                    @default
                                        &mdash; minimum monthly payment
                                        <x-money :amount="$change['from']" /> &rarr;
                                        <x-money :amount="$change['to']" />
                                @endswitch
                                @if ($change['detail'])
                                    <div class="small text-muted">{{ $change['detail'] }}</div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($preview['created'])
                    <h6 class="small text-uppercase text-muted">Added as new debts</h6>
                    <ul class="list-group list-group-flush mb-3">
                        @foreach ($preview['created'] as $new)
                            <li class="list-group-item px-0">
                                <strong>{{ $new['name'] }}</strong> &mdash;
                                <x-money :amount="$new['balance'] ?? 0" />
                                <div class="small text-muted">{{ $new['detail'] }}</div>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($preview['payments'])
                    <h6 class="small text-uppercase text-muted">What these cards are paid</h6>
                    <p class="mb-2">{{ $preview['payments']->sentence() }}</p>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        {{-- Opening one modal from another: Bootstrap closes this
                             one first, and the move form reads its button the way
                             it reads the plan card's own Edit. --}}
                        @foreach ($plan->actions as $action)
                            @continue(($narration[$plan->id][$action->id]['payments'] ?? null) === null)
                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                    data-bs-toggle="modal" data-bs-target="#actionModal"
                                    data-mode="edit" data-id="{{ $action->id }}"
                                    data-type="{{ $action->type }}"
                                    data-note="{{ $action->note }}"
                                    data-params="{{ json_encode($action->params ?? []) }}">Edit this move</button>
                        @endforeach
                    </div>
                @endif

                @if ($preview['settings'])
                    <h6 class="small text-uppercase text-muted">Your current course</h6>
                    <ul class="list-group list-group-flush mb-0">
                        @foreach ($preview['settings'] as $setting)
                            <li class="list-group-item px-0">
                                {{ $setting['label'] }}: {{ $setting['from'] }} &rarr;
                                <strong>{{ $setting['to'] }}</strong>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <p class="small text-muted mt-3 mb-0">A debt this plan pays off is kept at a zero balance
                    rather than deleted &mdash; removing it is your call.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Apply to my debts</button>
            </div>
        </form>
    </div>
</div>
