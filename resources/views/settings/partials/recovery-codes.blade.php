<div class="mb-3">
    <p class="mb-1 fw-semibold">Recovery codes</p>
    <p class="small text-body-secondary mb-2">
        Store these somewhere safe. Each one can be used once to sign in if you lose
        access to your authenticator app.
    </p>
    <ul class="list-unstyled font-monospace small mb-0">
        @foreach ($recoveryCodes as $code)
            <li>{{ $code }}</li>
        @endforeach
    </ul>
</div>
