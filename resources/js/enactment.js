/**
 * Ticking follow-ups off, and removing ones that were never the reader's to do.
 *
 * The ledger's `.cleared-toggle` loop is the model, in mechanism and in
 * meaning: a box you tick to say the world did something, which nothing
 * simulates from. Its `failed` flag is copied deliberately — `end()` defaults
 * `failed` to false, so omitting it toasts "All changes saved" over a rejected
 * write while the box silently springs back and nothing says why. That has
 * shipped twice in this app already.
 *
 * Exported as a function taking a root rather than wiring itself on import, so
 * the page can call it and a test can hand it a fragment.
 */
export function wireEnactmentList(root) {
    root.querySelectorAll('.enactment-toggle').forEach(wireToggle);
    root.querySelectorAll('.enactment-remove').forEach(wireRemove);
}

function wireToggle(box) {
    const autosave = window.createAutosaveIndicator();

    box.addEventListener('change', async () => {
        autosave.begin();
        let failed = false;

        try {
            const data = await window.apiFetch(`/follow-ups/${box.dataset.id}`, {
                method: 'PUT',
                body: { done: box.checked },
            });
            box.checked = data.done;
            paint(box);
        } catch (e) {
            failed = true;
            box.checked = !box.checked;
            console.error('follow-ups: toggle failed', e);
        } finally {
            autosave.end({ failed });
        }
    });
}

function wireRemove(button) {
    const autosave = window.createAutosaveIndicator();

    button.addEventListener('click', async () => {
        const row = button.closest('[data-enactment-item]');
        autosave.begin();
        let failed = false;

        try {
            await window.apiFetch(`/follow-ups/${button.dataset.id}`, { method: 'DELETE' });
            row?.remove();
        } catch (e) {
            failed = true;
            console.error('follow-ups: remove failed', e);
        } finally {
            autosave.end({ failed });
        }
    });
}

/**
 * The open list as a Markdown checklist, grouped under its batch headings.
 *
 * This is the whole of the "export to a task manager" story, and it is
 * deliberately not iCalendar. VTODO is the semantically right component for an
 * undated errand, but Google Calendar ignores VTODO entirely and Google Tasks
 * cannot import ICS at all — so the largest share of readers would get a file
 * that imports as *silent nothing*, which is the exact failure this feature
 * exists to remove. VEVENT would mean inventing a date for items that have
 * none, which nearly all of these are. `- [ ]` lines paste into Todoist, Apple
 * Notes, Obsidian, Things, Notion, Linear or a text file, cost no server code
 * and no RFC conformance tests, and behave the same everywhere.
 */
export function buildMarkdown(root) {
    const lines = [];

    root.querySelectorAll('[data-enactment-batch]').forEach((batch) => {
        const items = [...batch.querySelectorAll('[data-enactment-item]')];

        if (items.length === 0) return;

        lines.push(`## ${batch.dataset.enactmentBatch}`, '');

        items.forEach((row) => {
            const done = row.querySelector('.enactment-toggle')?.checked;
            lines.push(`- [${done ? 'x' : ' '}] ${row.dataset.enactmentTitle}`);
        });

        lines.push('');
    });

    return lines.join('\n').trim();
}

/**
 * Copy it, with a fallback for the one place this app is routinely used
 * without it.
 *
 * `navigator.clipboard` is undefined on a plain-http origin, which is dev mode
 * here until LAN HTTPS lands — the same condition session-expiry.js arms itself
 * on. Without the fallback the button would be dead precisely where it gets
 * developed and tested.
 */
export async function copyEnactmentList(root) {
    const text = buildMarkdown(root);

    if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(text);

        return true;
    }

    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();

    // Deprecated, and still the only thing that works on an insecure origin.
    const ok = document.execCommand?.('copy') ?? false;
    area.remove();

    return ok;
}

/**
 * Strike the title through, or take the strike off again.
 *
 * Done in the browser rather than by reloading: a reader working down a list of
 * six errands would otherwise lose their place on every tick, and the row does
 * not move between sections the way a guidance answer does — the Done section
 * only regroups on the next load, which is soon enough for history.
 */
function paint(box) {
    const title = box.closest('[data-enactment-item]')?.querySelector('div > div:first-child');

    if (!title) return;

    title.classList.toggle('fw-semibold', !box.checked);
    title.classList.toggle('text-body-secondary', box.checked);
    title.classList.toggle('text-decoration-line-through', box.checked);
}
