// The follow-ups tick loop. The failure branch is the reason this file exists:
// a rejected write that toasts "All changes saved" while the box springs back
// has already shipped twice in this app (the needs grid and the ledger's
// cleared toggle) — see docs/frontend-rules.md's money-cell rule.

import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { buildMarkdown, copyEnactmentList, wireEnactmentList } from './enactment';

let autosave;

beforeEach(() => {
    autosave = { begin: vi.fn(), end: vi.fn() };
    // The module reaches for both through `window`, because the page that uses
    // it is an inline module block Vite never sees and so cannot import them.
    vi.stubGlobal('createAutosaveIndicator', () => autosave);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

/** One row, in the shape enactment/partials/_item.blade.php renders. */
function list({ done = false } = {}) {
    document.body.innerHTML = `
        <li data-enactment-item="7" data-enactment-title="Get Chase onto 4.9%.">
            <input type="checkbox" class="enactment-toggle" data-id="7" ${done ? 'checked' : ''}>
            <div>
                <div class="${done ? 'text-body-secondary text-decoration-line-through' : 'fw-semibold'}">Get Chase onto 4.9%.</div>
            </div>
            <button class="enactment-remove" data-id="7"></button>
        </li>`;

    wireEnactmentList(document);

    return {
        row: document.querySelector('[data-enactment-item]'),
        box: document.querySelector('.enactment-toggle'),
        remove: document.querySelector('.enactment-remove'),
        title: document.querySelector('[data-enactment-item] div > div'),
    };
}

function tick(box, checked) {
    box.checked = checked;
    box.dispatchEvent(new Event('change', { bubbles: true }));
}

test('ticking sends the new state and strikes the title through', async () => {
    vi.stubGlobal('apiFetch', vi.fn().mockResolvedValue({ done: true }));
    const { box, title } = list();

    tick(box, true);
    await vi.waitFor(() => expect(autosave.end).toHaveBeenCalled());

    expect(window.apiFetch).toHaveBeenCalledWith('/follow-ups/7', {
        method: 'PUT',
        body: { done: true },
    });
    expect(title.classList.contains('text-decoration-line-through')).toBe(true);
    expect(title.classList.contains('fw-semibold')).toBe(false);
    expect(autosave.end).toHaveBeenCalledWith({ failed: false });
});

test('unticking works too — a mis-tick is a lie in the other direction', async () => {
    vi.stubGlobal('apiFetch', vi.fn().mockResolvedValue({ done: false }));
    const { box, title } = list({ done: true });

    tick(box, false);
    await vi.waitFor(() => expect(autosave.end).toHaveBeenCalled());

    expect(window.apiFetch).toHaveBeenCalledWith('/follow-ups/7', {
        method: 'PUT',
        body: { done: false },
    });
    expect(title.classList.contains('text-decoration-line-through')).toBe(false);
});

test('a rejected tick reverts the box and reports the failure', async () => {
    vi.stubGlobal('apiFetch', vi.fn().mockRejectedValue(new Error('nope')));
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const { box, title } = list();

    tick(box, true);
    await vi.waitFor(() => expect(autosave.end).toHaveBeenCalled());

    // The box goes back to where it was, and — the part that has been wrong
    // before — the indicator is told so rather than claiming a save.
    expect(box.checked).toBe(false);
    expect(autosave.end).toHaveBeenCalledWith({ failed: true });
    // The strike-through is never painted for a write that did not land.
    expect(title.classList.contains('text-decoration-line-through')).toBe(false);
});

test('removing takes the row out of the page', async () => {
    vi.stubGlobal('apiFetch', vi.fn().mockResolvedValue({ deleted: true }));
    const { remove } = list();

    remove.click();
    await vi.waitFor(() => expect(autosave.end).toHaveBeenCalled());

    expect(window.apiFetch).toHaveBeenCalledWith('/follow-ups/7', { method: 'DELETE' });
    expect(document.querySelector('[data-enactment-item]')).toBeNull();
});

test('a rejected remove leaves the row where it is', async () => {
    vi.stubGlobal('apiFetch', vi.fn().mockRejectedValue(new Error('nope')));
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const { remove } = list();

    remove.click();
    await vi.waitFor(() => expect(autosave.end).toHaveBeenCalled());

    expect(document.querySelector('[data-enactment-item]')).not.toBeNull();
    expect(autosave.end).toHaveBeenCalledWith({ failed: true });
});

/** Two batches, as the page groups them by the apply that produced each. */
function page() {
    document.body.innerHTML = `
        <div class="enactment-batch" data-enactment-batch="Snowball 2027">
            <li data-enactment-item="1" data-enactment-title="Get Chase onto 4.9%.">
                <input type="checkbox" class="enactment-toggle" data-id="1">
            </li>
            <li data-enactment-item="2" data-enactment-title="Move $3,000.00 from Card A onto Slate.">
                <input type="checkbox" class="enactment-toggle" data-id="2" checked>
            </li>
        </div>
        <div class="enactment-batch" data-enactment-batch="Steady">
            <li data-enactment-item="3" data-enactment-title="Change what goes into 401(k) to $650.00 a month.">
                <input type="checkbox" class="enactment-toggle" data-id="3">
            </li>
        </div>`;
}

test('the checklist groups items under their batch and marks the ticked ones', () => {
    page();

    expect(buildMarkdown(document)).toBe(
        '## Snowball 2027\n'
        + '\n'
        + '- [ ] Get Chase onto 4.9%.\n'
        + '- [x] Move $3,000.00 from Card A onto Slate.\n'
        + '\n'
        + '## Steady\n'
        + '\n'
        + '- [ ] Change what goes into 401(k) to $650.00 a month.',
    );
});

test('copying uses the clipboard when there is one', async () => {
    page();
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal('navigator', { clipboard: { writeText } });

    expect(await copyEnactmentList(document)).toBe(true);
    expect(writeText).toHaveBeenCalledWith(expect.stringContaining('- [ ] Get Chase onto 4.9%.'));
});

/**
 * navigator.clipboard is undefined on a plain-http origin, which is this app's
 * own dev mode until LAN HTTPS lands. Without the fallback the button would be
 * dead exactly where it gets developed.
 */
test('copying falls back to a selection on an insecure origin', async () => {
    page();
    vi.stubGlobal('navigator', {});
    document.execCommand = vi.fn().mockReturnValue(true);

    expect(await copyEnactmentList(document)).toBe(true);
    expect(document.execCommand).toHaveBeenCalledWith('copy');
    // The scratch textarea does not outlive the copy.
    expect(document.querySelector('textarea')).toBeNull();
});
