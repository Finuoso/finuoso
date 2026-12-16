@props(['url'])
{{--
    The foot of every email a user can stop (App\Enums\EmailList): the
    one-click link at body size, and Settings beneath it in smaller type as the
    place to turn it back on. Raw HTML, unindented and with no blank line inside,
    because the message's body passes through CommonMark: an indented line would
    become a code block, and a blank one would end the HTML block. The size is an
    inline style since the framework's mail theme is not published, and the CSS
    inliner keeps an element's own style over the theme's.
--}}
<p style="margin-bottom: 4px;">Don't want these? <a href="{{ $url }}">Click here to unsubscribe</a>.</p>
<p style="font-size: 13px; color: #718096;">Change your preferences under <a href="{{ route('settings.general') }}">Settings → General</a>.</p>
