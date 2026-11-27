<x-mail::message>
@if ($stopped)
# {{ $label }} has stopped syncing

No new transactions will arrive from this bank connection until you reconnect it, so your
ledgers will look quieter than your spending really is.
@else
# {{ $label }} has not synced cleanly since {{ $since }}

Finuoso keeps trying, but some or all of this connection's transactions have not been arriving.
@endif

The bank sync service said:

> {{ $reasonText }}

<x-mail::button :url="route('accounts.index').'#bankConnections'">
Open Bank connections
</x-mail::button>

@if ($stopped)
Reconnecting keeps every ledger link and picks up where it stopped.
@endif

{{-- A labeled markdown link, not a bare URL, for the reason the release-notes mail gives. --}}
Don't want these? Turn them off under [Settings → General]({{ route('settings.general') }}).

Thanks,<br>
Finuoso
</x-mail::message>
