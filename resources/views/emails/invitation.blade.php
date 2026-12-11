{{--
    The invitee has no account yet, so nothing here links to help: the whole
    corpus is behind auth. The beta line follows about.prerelease, so an install
    that is not prerelease never says "beta", and the Google clause follows
    services.google.client_id, the test the accept page's button uses.
--}}
<x-mail::message>
# You're invited to Finuoso

{{ $invitation->inviter?->name ?? 'The Finuoso team' }} has invited you to create a
Finuoso account for **{{ $invitation->email }}**.

Finuoso is a personal-finance planner. Underneath is a budget and a record of what you actually
spend; on top sit planning tools (savings goals, a debt payoff plan, retirement and more) that
work from those figures instead of asking you to type them again.

<x-mail::button :url="$acceptUrl">
Accept invitation
</x-mail::button>

**What happens next.** You choose a password{{ config('services.google.client_id') ? ', or sign in with Google' : '' }}, and a short guided setup
asks for your categories, the accounts you want to keep track of and a first budget. Leave
anything you are unsure of blank; all of it can be changed later.

@if (config('finuoso.about.prerelease'))
Finuoso is in beta, so expect some rough edges. If something looks wrong or
confusing, **Feedback** in the menu under your name reaches the people who run it.

@endif
This invitation expires {{ $invitation->expires_at->toFormattedDateString() }}. If you weren't expecting it, you can ignore this email.

Thanks,<br>
Finuoso
</x-mail::message>
