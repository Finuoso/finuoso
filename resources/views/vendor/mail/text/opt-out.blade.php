@props(['url'])
{{-- The plain-text part of the opt-out (html/opt-out.blade.php): the same two lines, with their addresses spelled out. --}}
Don't want these? Unsubscribe: {{ $url }}
  Change your preferences under Settings → General: {{ route('settings.general') }}
