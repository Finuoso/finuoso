{{-- Rendered hidden and revealed by resources/js/session-expiry.js once the page
     has been open long enough that the CSRF token stamped into the form below it
     is dead. The lifetime is handed over as data rather than read from JS config
     because config('session.lifetime') is the same value the server measures
     against — one source, so the warning cannot drift from the deadline it
     describes.

     Rendered unconditionally even though the module arms itself only outside a
     secure context (see its header — over HTTPS the token is never reached, so
     there is nothing to warn about). The decision is the browser's to make, not
     the server's: APP_URL is not proof of the scheme the reader actually used. --}}
<div class="alert alert-warning d-none" id="sessionExpiryWarning" role="alert"
     data-lifetime-minutes="{{ config('session.lifetime') }}">
    <p class="mb-2">
        This page has been open a while and has expired. Reload it before signing
        in, or your details will not go through.
    </p>
    <button type="button" class="btn btn-sm btn-warning" data-session-expiry-reload>
        Reload the page
    </button>
</div>
