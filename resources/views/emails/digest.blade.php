<x-mail::message>
# While you were away

@if (count($items) === 1)
There is one thing in Finuoso worth a look:
@else
There are a few things in Finuoso worth a look:
@endif

@foreach ($items as $item)
**{{ $item['title'] }}**<br>
{{ $item['body'] }}<br>
[{{ $item['ctaLabel'] }}]({{ $item['ctaUrl'] }})

@endforeach
<x-mail::button :url="url('/')">
Open Finuoso
</x-mail::button>

You get this only after {{ config('finuoso.digest.quiet_days') }} days without signing in, and no item more than once a month.

<x-mail::opt-out :url="$unsubscribeUrl" />

Thanks,<br>
Finuoso
</x-mail::message>
