{{--
    The confirm step for applying a strategy.

    Applying is one-way, with no undo and no stored snapshot — the same
    arrangement DebtPlanApplier has, and this modal is the whole of the safety.
    Every field that will change is listed before the button that changes it, so
    the user agrees to a specific set of writes rather than to a verb.
--}}
<div class="modal fade" id="applyModal{{ $strategy->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Apply “{{ $strategy->name }}”</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>This writes the strategy onto your real accounts and situation. There is no undo.</p>

                @if ($preview['situation'])
                    <h6 class="mt-3">Your situation</h6>
                    <ul class="list-unstyled mb-0">
                        @foreach ($preview['situation'] as $row)
                            <li>{{ $row['label'] }}: <span class="text-body-secondary">{{ $row['from'] }}</span> &rarr; <strong>{{ $row['to'] }}</strong></li>
                        @endforeach
                    </ul>
                @endif

                @if ($preview['accounts'])
                    <h6 class="mt-3">Accounts</h6>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Account</th><th>Field</th><th class="text-end">From</th><th class="text-end">To</th></tr></thead>
                            <tbody>
                                @foreach ($preview['accounts'] as $row)
                                    <tr>
                                        <td>{{ $row['name'] }}</td>
                                        <td>{{ $row['kind'] }}</td>
                                        <td class="text-end text-body-secondary">{{ $row['from'] }}</td>
                                        <td class="text-end fw-bold">{{ $row['to'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if ($preview['milestones'])
                    <h6 class="mt-3">Milestones this adopts</h6>
                    <ul class="list-unstyled mb-0">
                        @foreach ($preview['milestones'] as $row)
                            <li><strong>{{ $row['when'] }}</strong> — {{ $row['what'] }}</li>
                        @endforeach
                    </ul>
                    <p class="text-body-secondary small mt-2 mb-0">
                        These stop being this strategy's own and become part of your situation, so
                        every course counts them from now on.
                    </p>
                @endif

                <p class="text-body-secondary small mt-3 mb-0">
                    The strategy stays in your list afterwards, still editable, and keeps being drawn
                    on the Overview — applying marks it, it does not retire it.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <form method="post" action="{{ route('retirement.strategies.apply', $strategy) }}">
                    @csrf
                    <button type="submit" class="btn btn-success">Apply to my accounts</button>
                </form>
            </div>
        </div>
    </div>
</div>
