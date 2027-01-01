{{--
    The three finished-payment choices at the monthly amount in force, each with
    what it costs and what it leaves to save. Picking one posts to the same
    endpoint the settings form uses.

    @param $choices  App\Services\RolloverComparison::of()
--}}
@php($rate = App\Support\Rate::plain($choices['rate']))
@php($everything = $choices['leaves_loans'] ? 'Everything else clears' : 'Everything clears')
<div class="card mb-4" id="rollover-choices">
    <div class="card-header section-head">
        <span class="toolbar-shrink">Where should finished payments go?</span>
        <x-help-link key="debt-advisor" collapse="sm" />
    </div>
    <div class="card-body pb-0">
        <p class="text-muted">
            The same monthly amount, three ways.
            @if ($choices['high'] === [])
                None of your debts charge {{ $rate }} or more right now.
            @else
                High-interest at your {{ $rate }} rate: {{ Arr::join($choices['high'], ', ', ' and ') }}.
            @endif
            Sending everything to debt always costs the least interest. The others leave you cash to save or invest sooner.
            @if ($choices['leaves_loans'])
                Loans on their regular payment are left out of the dates and the interest.
            @endif
        </p>
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0 table-stack align-middle">
            <thead>
                <tr>
                    <th>Roll finished payments into</th>
                    <th class="text-end">High-interest debts clear</th>
                    <th class="text-end">{{ $everything }}</th>
                    <th class="text-end">Interest left</th>
                    <th class="text-end">Yours to save</th>
                    <th><span class="visually-hidden">Choose</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($choices['rows'] as $row)
                    <tr @class(['table-active' => $row['current']]) data-choice="{{ $row['scope']->value }}">
                        <td>{{ $row['scope']->label() }}</td>
                        <td class="text-end stack-half" data-label="High-interest clear">{{ $row['high_cleared_date'] ?? '—' }}</td>
                        <td class="text-end stack-half" data-label="{{ $everything }}">
                            @if ($row['never_pays_off'])
                                <span class="text-danger">Never</span>
                            @else
                                {{ $row['debt_free_date'] }}
                                @if ($row['held_balance'] > 0)
                                    <div class="small text-muted">targets met, <x-money :amount="$row['held_balance']" /> still owed</div>
                                @endif
                            @endif
                        </td>
                        <td class="text-end stack-half" data-label="Interest left">
                            @if ($row['total_interest'] === null)
                                <span class="text-muted">&mdash;</span>
                            @else
                                <x-money :amount="$row['total_interest']" />
                            @endif
                        </td>
                        <td class="text-end stack-half" data-label="Yours to save">
                            @forelse (array_slice($row['freed'], 0, 3) as $step)
                                <div><x-money :amount="$step['amount']" />/mo <span class="small text-muted">from {{ $step['date'] }}</span></div>
                            @empty
                                <span class="text-muted">Nothing until the end</span>
                            @endforelse
                        </td>
                        <td class="text-end">
                            @if ($row['current'])
                                <span class="badge text-bg-primary">Your choice</span>
                            @else
                                <form method="post" action="{{ route('debt-advisor.settings') }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="rollover_to" value="{{ $row['scope']->value }}">
                                    <button type="submit" class="btn btn-sm btn-outline-primary"
                                            aria-label="Use {{ $row['scope']->label() }}">Use this</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
