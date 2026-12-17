// JSON fetch helper with CSRF for the app's AJAX endpoints. Lives in its own
// module (not app.js) so feature modules can import it without creating a
// circular import with the entry module — in Vite dev mode a cycle back into
// app.js loads a second instance that calls Alpine.start() too early.
export async function apiFetch(url, { method = 'GET', body = null } = {}) {
    if (isDemo()) {
        return demoFetch(url, method);
    }

    const options = {
        method,
        headers: {
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
    };
    if (body !== null) {
        options.headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(body);
    }
    const response = await fetch(url, options);
    if (!response.ok) {
        // 401 = session gone, 419 = CSRF token stale; either way the page's
        // state is unusable until the user signs back in.
        if (response.status === 401 || response.status === 419) {
            window.location.assign('/login');
            return new Promise(() => {}); // never settles; page is navigating away
        }
        throw await ApiError.from(response);
    }
    return response.json();
}

/**
 * A failed response with its body kept. Every rejection reaching a catch block
 * here used to be a bare Error, so the caller had nothing to say but "check the
 * fields and try again" — while the server had already named the field and the
 * reason. Callers with a form hand `errors` to applyFormErrors() from
 * modal-form.js; the rest print `message`.
 */
export class ApiError extends Error {
    constructor(status, message, errors = {}) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.errors = errors;
    }

    static async from(response) {
        // A 500 renders HTML, not JSON, and its message is a stack trace the
        // user must not read — so only a 4xx is allowed to speak for itself.
        const body = response.status < 500
            ? await response.json().catch(() => ({}))
            : {};

        return new ApiError(
            response.status,
            // `error` is the shape BudgetYearController::store answers with;
            // `message` is Laravel's own, including every 422.
            body.message ?? body.error ?? `Request failed: ${response.status}`,
            body.errors ?? {},
        );
    }
}

// --- Demo mode ---------------------------------------------------------------
//
// A demo page is a static snapshot of the app with no server behind it, flagged
// by `data-demo` on <body> (config `finuoso.demo.snapshot`; resources/js/demo.js
// is the rest of it). A read is answered from the JSON file the snapshot wrote beside the
// pages; a write is refused with a message saying why, so every caller that
// already prints an ApiError's message tells the reader the truth rather than
// "check the fields and try again". Done here, in the one helper, so no feature
// module needs to know the demo exists.

export const DEMO_WRITE_MESSAGE = 'This is a demo, so nothing is saved.';
export const DEMO_READ_MESSAGE = 'That is not part of the demo.';

// Writes the page makes for its own display state, whose effect the browser has
// already applied before asking the server to remember it: the theme toggle and
// the view toggles. Refusing these would raise an error over a change the reader
// can see worked, so they quietly succeed instead.
const DEMO_SILENT_WRITES = ['/settings/view-preference', '/settings/appearance'];

// Edits a demo reader may make for the length of the visit: moving and removing
// dashboard widgets. Nothing is kept: each save quietly succeeds, the page moves
// or drops the card as it would after a real save, and a reload puts the
// snapshot's dashboard back. Matched on the
// method as well as the path, because PUT /dashboard/widgets/{id} (pointing a
// spotlight elsewhere) answers with markup the demo cannot make, and is refused
// like any other write. A drag list exempted in demo.js (LOCAL_LISTS) needs its
// save listed here, or the refusal undoes the drag.
const DEMO_LOCAL_WRITES = [
    ['PUT', /^\/dashboard\/widgets\/order$/],
    ['DELETE', /^\/dashboard\/widgets\/\d+$/],
];

export function isDemoLocalWrite(method, path) {
    const verb = method.toUpperCase();
    return DEMO_LOCAL_WRITES.some(([m, pattern]) => m === verb && pattern.test(path));
}

export function isDemo() {
    return typeof document !== 'undefined' && document.body?.dataset.demo !== undefined;
}

/**
 * The snapshot file(s) a GET may have been written to, best first. A query
 * string is folded into the name — `/explain/x?a=1` is `/explain/x@a_1.json` —
 * with the bare `/explain/x.json` as the fallback for parameters the snapshot
 * never saw (a moved slider). Whatever renders the snapshot must write the
 * files under these names.
 */
export function demoJsonPaths(url) {
    const parsed = new URL(url, 'https://demo.invalid');
    const base = parsed.pathname.replace(/\/+$/, '') || '/index';
    const query = parsed.search.replace(/^\?/, '');
    const bare = `${base}.json`;

    return query === '' ? [bare] : [`${base}@${demoQueryKey(query)}.json`, bare];
}

export function demoQueryKey(query) {
    return query.replace(/[^A-Za-z0-9_-]/g, '_');
}

async function demoFetch(url, method) {
    const path = new URL(url, 'https://demo.invalid').pathname;

    if (method.toUpperCase() !== 'GET') {
        if (DEMO_SILENT_WRITES.includes(path) || isDemoLocalWrite(method, path)) {
            return {};
        }
        throw new ApiError(403, DEMO_WRITE_MESSAGE);
    }

    for (const candidate of demoJsonPaths(url)) {
        const response = await fetch(candidate, { headers: { 'Accept': 'application/json' } });
        // A static host answers a missing file with its fallback page (HTML,
        // often a 200), so the content type is the test rather than the status.
        if (response.ok && (response.headers.get('Content-Type') ?? '').includes('json')) {
            return response.json();
        }
    }

    throw new ApiError(404, DEMO_READ_MESSAGE);
}
