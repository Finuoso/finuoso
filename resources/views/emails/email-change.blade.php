<x-mail::message>
# Confirm your new email address

Hello {{ $name }}, you asked to move your Finuoso account to this address. Confirm it to finish:
from then on you sign in, and get password resets, here.

<x-mail::button :url="$confirmUrl">
Confirm this address
</x-mail::button>

The link works for {{ $hours }} hours, and only while you are signed in to the account that asked.
If you didn't ask for this, ignore this email and nothing changes.

Thanks,<br>
Finuoso
</x-mail::message>
