<x-mail::message>
# Feedback{{ $anonymous ? ' (anonymous)' : " from {$submitterName}" }}

@unless($anonymous)
**From:** {{ $submitterName ?? '—' }} ({{ $submitterEmail }})
@endunless

---

{{ $message }}

</x-mail::message>
