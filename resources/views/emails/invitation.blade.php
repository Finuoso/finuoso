<x-mail::message>
# You're invited to Finuoso

{{ $invitation->inviter?->name ?? 'The Finuoso team' }} has invited you to create a
Finuoso account for **{{ $invitation->email }}**.

<x-mail::button :url="$acceptUrl">
Accept invitation
</x-mail::button>

This invitation expires {{ $invitation->expires_at->toFormattedDateString() }}.
If you weren't expecting it, you can ignore this email.

Thanks,<br>
Finuoso
</x-mail::message>
