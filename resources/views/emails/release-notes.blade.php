<x-mail::message>
# What's new in Finuoso {{ $version }}

Finuoso has been updated. Here is what changed in this version:

@foreach ($notes as $note)
- {{ $note }}
@endforeach

<x-mail::button :url="url('/')">
Open Finuoso
</x-mail::button>

<x-mail::opt-out :url="$unsubscribeUrl" />

Thanks,<br>
Finuoso
</x-mail::message>
