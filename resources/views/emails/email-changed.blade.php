<x-mail::message>
# Your email address was changed

The Finuoso account that used this address now signs in with **{{ $maskedEmail }}**. This address
no longer receives its password resets or other email.

If you made this change, there is nothing to do.

If you didn't, someone else may be signed in to your account. A password now goes with the new
address, but a passkey or Google sign-in still works: use one at {{ config('app.url') }}, change
the address back under Settings → Security, and choose Sign out everywhere else.
@if (filled($support))
If you can no longer sign in, contact {{ $support }}.
@endif

Thanks,<br>
Finuoso
</x-mail::message>
