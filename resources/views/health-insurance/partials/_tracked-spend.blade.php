{{--
    The reality check: what the tracking worksheet says the household actually
    spent on health in the years before this plan year, beside the estimate.
    Read-only, and it fills nothing in — a worksheet records what was paid under
    the plan held then, not billed costs or visit counts. See
    App\Services\HealthTrackedSpendReader for which categories count.
--}}
<div class="card mb-4">
    <div class="card-header">What you actually spent before</div>
    <div class="card-body">
        @if ($trackedSpend === [])
            <p class="text-muted mb-0">
                Nothing tracked yet to check this estimate against. Health spending you record on the
                <a href="{{ route('tracking.index') }}">tracking worksheet</a> &mdash; in categories such as Medical &amp; Dental or Pharmacy,
                or anything in a Health group &mdash; shows up here for the two years before {{ $comparison->plan_year }}.
            </p>
        @else
            <div class="row g-3">
                @foreach ($trackedSpend as $year)
                    <div class="col-md-6">
                        <h3 class="h6 mb-1">
                            {{ $year['year'] }}
                            <span class="small text-muted fw-normal">
                                {{ $year['months'] >= 12 ? 'full year' : $year['months'].' '.Str::plural('month', $year['months']).' tracked' }}
                            </span>
                        </h3>
                        <table class="table table-sm small mb-1">
                            <tbody>
                                @foreach ($year['rows'] as $row)
                                    <tr>
                                        <th scope="row" class="fw-normal">
                                            {{ $row['name'] }}
                                            @if ($row['premiums'] === null)
                                                <span class="text-muted">(excluded from totals &mdash; track health premiums separately as Health Insurance)</span>
                                            @elseif ($row['premiums'])
                                                <span class="text-muted">(premiums)</span>
                                            @endif
                                        </th>
                                        <td class="text-end"><x-money :amount="$row['amount']" :precision="0" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p class="small mb-0">
                            Care you paid for: <strong><x-money :amount="$year['care']" :precision="0" /></strong>
                            @if ($year['premiums'] > 0)
                                &middot; premiums: <x-money :amount="$year['premiums']" :precision="0" />
                            @endif
                        </p>
                    </div>
                @endforeach
            </div>
            <p class="small text-muted mt-3 mb-0">
                This is what you paid under the plan you had then &mdash; copays, coinsurance and the deductible &mdash; not what the care
                was billed at. Compare it with the <strong>care</strong> figure under each plan above, at the level you think is likely;
                premiums compare with premiums.
            </p>
        @endif
    </div>
</div>
