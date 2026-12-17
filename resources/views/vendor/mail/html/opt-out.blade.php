@props(['url'])
{{--
    The foot of every email a user can stop (App\Enums\EmailList): the
    one-click link at body size and in bold, and Settings beneath it, indented and
    in smaller type, as the place to turn it back on. No email signs off after it,
    so it is the last thing in the body. Raw HTML, unindented and with no blank
    line inside, because the message's body passes through CommonMark: an
    indented line would become a code block, and a blank one would end the HTML
    block. The indent is a margin for that reason. The size is an inline style
    since the framework's mail theme is not published, and the CSS inliner keeps
    an element's own style over the theme's.
--}}
<p style="margin-bottom: 4px;">Don't want these? <strong><a href="{{ $url }}">Click here to unsubscribe</a>.</strong></p>
<p style="margin-left: 16px; font-size: 13px; color: #718096;">Change your preferences under <a href="{{ route('settings.general') }}">Settings → General</a>.</p>
