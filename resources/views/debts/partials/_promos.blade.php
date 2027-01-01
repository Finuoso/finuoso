{{--
    Each card on a promotional rate and whether it is clear by the date, either
    out of the monthly amount or out of a savings goal that names it. The promo
    deadline rule in docs/debt-rules.md.

    @param $promos  App\Services\PromoOutlook::of()
    @param $course  the current course, for where its extra goes first
    @param $highRate  the reader's high-interest rate
--}}
{{-- Only a debt that is charging a high rate today is cheaper to pay first. --}}
@php($first = $course['debts']->firstWhere('name', $course['extra_to'][0] ?? null))
@php($first = $first && $first->currentApr() >= $highRate ? $first : null)
<div class="card mb-4" id="promo-deadlines">
    <div class="card-header section-head">
        <span class="toolbar-shrink">Promotional rates and their deadlines</span>
        <x-help-link key="debt-promotional-rates" collapse="sm" />
    </div>
    <ul class="list-group list-group-flush">
        @foreach ($promos as $promo)
            @php($debt = $promo['debt'])
            @php($goal = $promo['goal'])
            @php($ends = $promo['ends_on']->format('M j, Y'))
            @php($deferred = (bool) $debt->deferred_interest)
            <li class="list-group-item py-3" data-promo="{{ $promo['status']->value }}">
                <div class="d-flex flex-wrap align-items-baseline gap-2 mb-1">
                    <strong>{{ $debt->name }}</strong>
                    <span class="text-muted small">{{ App\Support\Rate::plain((float) $debt->promo_apr_pct) }} until {{ $ends }},
                        then {{ App\Support\Rate::plain((float) $debt->apr_pct) }}</span>
                    <span @class(['badge ms-auto',
                        'text-bg-success' => $promo['status']->onTrack(),
                        'text-bg-warning' => ! $promo['status']->onTrack() && $deferred,
                        'text-bg-secondary' => ! $promo['status']->onTrack() && ! $deferred])>{{ $promo['status']->badge() }}</span>
                </div>
                <p class="mb-0">
                    @if ($promo['status'] === App\Enums\PromoStatus::Clears)
                        Your monthly amount clears it by then.
                    @elseif ($promo['status'] === App\Enums\PromoStatus::GoalCovers)
                        {{ $goal->name }} will have enough to clear it:
                        <x-money :amount="$goal->held" /> saved{{ $goal->monthly > 0 ? ', plus '.Number::currency($goal->monthly).'/mo from your budget' : '' }}.
                        Keep making its regular payment, then pay off the rest from savings by {{ $ends }}.
                    @else
                        @if ($goal)
                            {{ $goal->name }} will have about <x-money :amount="$goal->amount" /> by then,
                            which leaves <x-money :amount="$promo['left']" /> unpaid.
                        @else
                            <x-money :amount="$promo['left']" /> would still be owed.
                        @endif
                        @if ($promo['charged'] > 0)
                            <strong>At least <x-money :amount="$promo['charged']" /> of interest would be charged at once</strong>,
                            since this card postpones its interest rather than waiving it. That counts from today; anything
                            built up earlier is on top.
                        @else
                            That balance would then cost about <x-money :amount="$promo['monthly_interest']" />/mo in interest.
                        @endif
                    @endif
                </p>
                @unless ($promo['status']->onTrack())
                    <p class="mb-0 mt-1">
                        @if ($goal)
                            To close the gap, save <strong><x-money :amount="$promo['save']" />/mo</strong> for it
                            {{ $goal->monthly > 0 ? 'instead of '.Number::currency($goal->monthly).'/mo' : 'from now on' }}.
                            @if ($goal->monthly <= 0)
                                Nothing in your budget pays into this goal yet, so only what it holds is counted.
                            @endif
                            <a class="text-nowrap" href="{{ route('savings-goals.index') }}">Open savings goals</a>
                        @else
                            To clear it in time, pay <strong><x-money :amount="$promo['pay']" />/mo</strong> on it, or keep
                            its regular payment and save <strong><x-money :amount="$promo['save']" />/mo</strong> toward it.
                            <a class="text-nowrap" href="{{ route('savings-goals.index', ['save_for' => $debt->id]) }}">Save for it</a>
                        @endif
                    </p>
                    @if (! $deferred && $first && $first->id !== $debt->id)
                        <p class="small text-muted mb-0 mt-1">Your extra goes to {{ $first->name }} first, which costs
                            you more today, so leaving some of this one can still be the cheaper way.</p>
                    @endif
                @endunless
            </li>
        @endforeach
    </ul>
</div>
