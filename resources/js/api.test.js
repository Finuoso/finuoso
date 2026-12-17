// Demo mode's half of apiFetch. A demo page has
// no server, so a read must find the file the snapshot wrote and a write must
// say why it did nothing. Every case here runs against a body carrying
// `data-demo`, except the one proving a real page is untouched.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { apiFetch, demoJsonPaths, DEMO_WRITE_MESSAGE, DEMO_READ_MESSAGE } from './api';

function jsonResponse(body) {
    return { ok: true, status: 200, headers: new Headers({ 'Content-Type': 'application/json' }), json: async () => body };
}

function htmlResponse() {
    return { ok: true, status: 200, headers: new Headers({ 'Content-Type': 'text/html' }), json: async () => { throw new Error('html'); } };
}

describe('demoJsonPaths', () => {
    test('a bare path is one file', () => {
        expect(demoJsonPaths('/help/retirement')).toEqual(['/help/retirement.json']);
    });

    test('a query folds into the name, with the bare file as the fallback', () => {
        // Whatever renders the snapshot writes the files under these names.
        expect(demoJsonPaths('/explain/health.care-cost?comparison=1&plan=-1&level=medium')).toEqual([
            '/explain/health.care-cost@comparison_1_plan_-1_level_medium.json',
            '/explain/health.care-cost.json',
        ]);
    });
});

describe('apiFetch on a demo page', () => {
    beforeEach(() => {
        document.body.setAttribute('data-demo', '');
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
    });

    afterEach(() => {
        document.body.removeAttribute('data-demo');
        vi.unstubAllGlobals();
    });

    test('a write is refused without touching the network', async () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);

        await expect(apiFetch('/savings-goals/1', { method: 'PUT', body: {} })).rejects.toThrow(DEMO_WRITE_MESSAGE);
        expect(fetch).not.toHaveBeenCalled();
    });

    test('a display-preference write quietly succeeds', async () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);

        await expect(apiFetch('/settings/view-preference', { method: 'PUT', body: {} })).resolves.toEqual({});
        expect(fetch).not.toHaveBeenCalled();
    });

    test('moving and removing dashboard widgets quietly succeed, for the visit only', async () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);

        await expect(apiFetch('/dashboard/widgets/order', { method: 'PUT', body: { ids: [2, 1] } })).resolves.toEqual({});
        await expect(apiFetch('https://example.test/dashboard/widgets/7', { method: 'DELETE' })).resolves.toEqual({});
        expect(fetch).not.toHaveBeenCalled();
    });

    test('the rest of the dashboard\'s writes are still refused', async () => {
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);

        // Pointing a spotlight elsewhere answers with markup the demo cannot make.
        await expect(apiFetch('/dashboard/widgets/7', { method: 'PUT', body: {} })).rejects.toThrow(DEMO_WRITE_MESSAGE);
        await expect(apiFetch('/dashboard/widgets', { method: 'POST', body: {} })).rejects.toThrow(DEMO_WRITE_MESSAGE);
        await expect(apiFetch('/dashboard/widgets/defaults', { method: 'POST' })).rejects.toThrow(DEMO_WRITE_MESSAGE);
        await expect(apiFetch('/dashboard/widgets/order', { method: 'DELETE' })).rejects.toThrow(DEMO_WRITE_MESSAGE);
        expect(fetch).not.toHaveBeenCalled();
    });

    test('a read falls back to the bare file when its query was never snapshotted', async () => {
        const fetch = vi.fn()
            .mockResolvedValueOnce(htmlResponse()) // the static host's fallback page
            .mockResolvedValueOnce(jsonResponse({ key: 'x' }));
        vi.stubGlobal('fetch', fetch);

        await expect(apiFetch('/explain/x?a=1')).resolves.toEqual({ key: 'x' });
        expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/explain/x@a_1.json', '/explain/x.json']);
    });

    test('a read nothing answers says so', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 404, headers: new Headers() }));

        await expect(apiFetch('/retirement/simulation?course=1')).rejects.toThrow(DEMO_READ_MESSAGE);
    });
});

test('a real page still goes to the server', async () => {
    document.head.innerHTML = '<meta name="csrf-token" content="t">';
    const fetch = vi.fn().mockResolvedValue(jsonResponse({ ok: 1 }));
    vi.stubGlobal('fetch', fetch);

    await expect(apiFetch('/explain/x?a=1')).resolves.toEqual({ ok: 1 });
    expect(fetch.mock.calls[0][0]).toBe('/explain/x?a=1');
    vi.unstubAllGlobals();
});
