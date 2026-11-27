{{--
    Every 5xx — a crash (500), maintenance mode (503, artisan down) and the
    rest. Laravel falls back to this file for any 5xx without its own page;
    it ships its own 500 and 503, which beat a fallback, so errors/500 and
    errors/503 are one-line files that hand them here.

    Deliberately standalone, unlike errors/4xx: a 500 is very often the
    database, the session store or the asset build being what broke, and the
    app layout reads all three — the signed-in user, the navbar's account menu
    and theme preference from the database, the Vite manifest for every
    stylesheet. A page that needs the broken thing to draw itself fails too, and
    Laravel then falls back to the stock Symfony page, which is the dead end
    this file exists to replace. So: no layout, no includes, no auth, no Vite,
    no script, nothing that is not a static file. The styling is an inline
    style element, which the CSP admits (style-src carries 'unsafe-inline' and
    no nonce), and dark mode follows the operating system.

    Never prints the exception's message — on a 500 that is a stack trace's
    first line — and the link goes to `/`, a literal rather than route('home'),
    since the router is one more thing that may be what failed.
--}}
@php
    $status = $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
        ? $exception->getStatusCode()
        : 500;
    [$title, $body] = $status === 503
        ? ['Finuoso is being updated', 'It will be back in a few minutes. Nothing you entered before this has been lost.']
        : ['Something went wrong on our side', 'It is not anything you did, and the error has been logged. If you were saving something, it may not have gone through — check it once the page is back, and try again.'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Finuoso: {{ $title }}</title>
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <style>
        :root { color-scheme: light dark; --bg: #f8f9fa; --card: #fff; --text: #212529; --muted: #6c757d; --border: #dee2e6; --accent: #0d6efd; }
        /* The wordmark is drawn white; the guest layout inverts it on a light page the same way. */
        img { filter: invert(1); }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #1b1e21; --card: #212529; --text: #dee2e6; --muted: #adb5bd; --border: #495057; --accent: #6ea8fe; }
            img { filter: none; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1rem;
            background: var(--bg); color: var(--text); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { width: 100%; max-width: 32rem; text-align: center; }
        img { height: 3rem; margin-bottom: 1.5rem; }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: .5rem; padding: 1.5rem; text-align: left; }
        h1 { font-size: 1.35rem; margin: 0 0 .5rem; }
        p { margin: 0 0 1.25rem; color: var(--muted); }
        a.button { display: inline-block; padding: .45rem 1rem; border-radius: .375rem; background: var(--accent); color: #fff; text-decoration: none; }
        .code { margin-top: 1rem; font-size: .8rem; color: var(--muted); }
    </style>
</head>
<body>
<main role="main">
    <img src="/images/finuoso_logo.svg" alt="Finuoso">
    <div class="card">
        <h1>{{ $title }}</h1>
        <p>{{ $body }}</p>
        <a class="button" href="/">Back to Finuoso</a>
    </div>
    <div class="code">Error {{ $status }}</div>
</main>
</body>
</html>
