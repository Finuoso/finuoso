<x-mail::message>
# What's new in Finuoso {{ $version }}

Finuoso has been updated. Here is what changed in this version:

@foreach ($notes as $note)
- {{ $note }}
@endforeach

<x-mail::button :url="url('/')">
Open Finuoso
</x-mail::button>

{{-- A labeled markdown link, not a bare URL: Laravel's mail converter registers only
     the core and table extensions, so an unwrapped URL would render as plain text in
     the HTML part. The label is what keeps the plain-text part readable too. --}}
Don't want these? Turn them off under [Settings → General]({{ route('settings.general') }}).

Thanks,<br>
Finuoso
</x-mail::message>
