import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

const calls = [];
vi.mock('./modal-scroll-lock', () => ({ releaseModalScrollLock: () => calls.push('release') }));

const { initModalForms, applyFormErrors, clearFormErrors } = await import('./modal-form');

// Delegated from `document`, which outlives each test's DOM, so wired once.
beforeAll(() => initModalForms());

let fetchMock;
let location;

beforeEach(() => {
    calls.length = 0;
    document.body.innerHTML = `
        <div class="modal" id="m">
            <form class="modal-content" data-modal-form action="/things/1" method="POST">
                <input type="hidden" name="_token" value="tok">
                <div class="modal-body">
                    <input name="name" value="Rent">
                    <div class="input-group"><span class="input-group-text">$</span><input name="amount" value="12"></div>
                    <select name="account_ids[]" multiple><option value="1" selected>One</option></select>
                    <input name="params[percent]" value="5">
                    <div class="collapse"><input name="hidden_one" value=""></div>
                </div>
                <button type="submit">Save</button>
            </form>
        </div>`;

    // jsdom implements no layout, so offsetParent is null for everything and
    // every field would read as collapsed. Visible unless inside .collapse.
    Object.defineProperty(HTMLElement.prototype, 'offsetParent', {
        configurable: true,
        get() { return this.closest('.collapse') ? null : document.body; },
    });

    fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    // jsdom has no CSS.escape, and findField() builds every selector with it.
    // Escaping each non-identifier character is all a field name here needs.
    vi.stubGlobal('CSS', { escape: (s) => String(s).replace(/[^\w-]/g, '\\$&') });

    location = {
        href: 'http://localhost/things',
        hash: '',
        assign: vi.fn(() => calls.push('assign')),
        replace: vi.fn(() => calls.push('replace')),
        reload: vi.fn(() => calls.push('reload')),
    };
    vi.spyOn(window, 'location', 'get').mockReturnValue(location);
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    delete HTMLElement.prototype.offsetParent;
});

const form = () => document.querySelector('form');
const field = (name) => form().querySelector(`[name="${name}"]`);
const summary = () => form().querySelector('.alert-danger');

function json(status, body) {
    return { status, ok: status >= 200 && status < 300, json: async () => body };
}

/** Submit, and wait for the async handler to settle. */
async function submit() {
    form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await vi.waitFor(() => expect(form().dataset.modalFormBusy).toBeUndefined());
}

describe('modal-form submit', () => {
    it('posts the form body as urlencoded JSON-asking request that may not redirect', async () => {
        fetchMock.mockResolvedValue(json(200, {}));

        await submit();

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe(form().action);
        expect(init.method).toBe('POST');
        expect(init.headers).toEqual({ Accept: 'application/json', 'X-Modal-Form': '1' });
        expect(init.redirect).toBe('error');
        expect(init.body.get('_token')).toBe('tok');
        expect(init.body.get('name')).toBe('Rent');
    });

    it('sends the pressed button when it carries a name, as a native submit does', async () => {
        fetchMock.mockResolvedValue(json(200, {}));
        const button = document.createElement('button');
        button.type = 'submit';
        button.name = 'target_source';
        button.value = 'derived';
        form().append(button);

        form().dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button }));
        await vi.waitFor(() => expect(form().dataset.modalFormBusy).toBeUndefined());

        expect(fetchMock.mock.calls[0][1].body.get('target_source')).toBe('derived');
    });

    it('leaves a form without data-modal-form to the browser', async () => {
        form().removeAttribute('data-modal-form');
        const event = new Event('submit', { bubbles: true, cancelable: true });

        form().dispatchEvent(event);

        expect(event.defaultPrevented).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('sends one request when a submit fires twice before the first lands', async () => {
        let settle;
        fetchMock.mockReturnValue(new Promise((r) => { settle = r; }));

        form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        expect(form().querySelector('button[type="submit"]').disabled).toBe(true);

        settle(json(200, {}));
        await vi.waitFor(() => expect(form().dataset.modalFormBusy).toBeUndefined());

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(form().querySelector('button[type="submit"]').disabled).toBe(false);
    });

    it('paints a 422 onto the fields of the still-open modal', async () => {
        fetchMock.mockResolvedValue(json(422, {
            message: 'The name field is required.',
            errors: { name: ['The name field is required.'], amount: ['Too much.'] },
        }));

        await submit();

        expect(field('name').classList.contains('is-invalid')).toBe(true);
        expect(field('name').nextElementSibling.textContent).toBe('The name field is required.');
        // Past the $ prefix's input-group, not between the prefix and the box.
        expect(field('amount').closest('.input-group').nextElementSibling.textContent).toBe('Too much.');
        expect(document.activeElement).toBe(field('name'));
        // Every message found its field, so no second copy in a summary.
        expect(summary()).toBeNull();
        expect(location.reload).not.toHaveBeenCalled();
    });

    it('sends a session that has gone to the sign-in page', async () => {
        fetchMock.mockResolvedValue(json(419, {}));

        await submit();

        expect(location.assign).toHaveBeenCalledWith('/login');
    });

    it('says only "Could not save." for a server error, never its body', async () => {
        fetchMock.mockResolvedValue(json(500, { message: 'SQLSTATE[23000]: stack trace' }));

        await submit();

        expect(summary().textContent).toBe('Could not save.');
    });

    it('lets a 4xx message speak', async () => {
        fetchMock.mockResolvedValue(json(403, { message: 'This action is unauthorized.' }));

        await submit();

        expect(summary().textContent).toBe('This action is unauthorized.');
    });

    it('says so when the server could not be reached', async () => {
        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));

        await submit();

        expect(summary().textContent).toBe('Could not reach the server.');
    });
});

describe('modal-form navigation after success', () => {
    it('releases the scroll lock before reloading the same page', async () => {
        fetchMock.mockResolvedValue(json(200, { redirect: 'http://localhost/things' }));

        await submit();

        expect(calls).toEqual(['release', 'reload']);
    });

    it('assigns a different page', async () => {
        fetchMock.mockResolvedValue(json(200, { redirect: '/scenarios/9' }));

        await submit();

        expect(location.assign).toHaveBeenCalledWith('http://localhost/scenarios/9');
        expect(location.reload).not.toHaveBeenCalled();
    });

    it('lands on a new fragment first, then reloads', async () => {
        fetchMock.mockResolvedValue(json(200, { redirect: '/things#row-4' }));

        await submit();

        expect(calls).toEqual(['release', 'replace', 'reload']);
        expect(location.replace).toHaveBeenCalledWith('http://localhost/things#row-4');
    });

    it('reloads when the server named nowhere', async () => {
        fetchMock.mockResolvedValue(json(200, {}));

        await submit();

        expect(calls).toEqual(['release', 'reload']);
    });
});

describe('applyFormErrors', () => {
    it('maps Laravel dotted keys onto array and nested field names', () => {
        applyFormErrors(form(), {
            'account_ids.0': ['Pick a real account.'],
            'params.percent': ['Must be under 100.'],
        });

        expect(field('account_ids[]').classList.contains('is-invalid')).toBe(true);
        expect(field('params[percent]').classList.contains('is-invalid')).toBe(true);
        expect(summary()).toBeNull();
    });

    it('sends an error whose field is collapsed or missing to the summary, focused', () => {
        applyFormErrors(form(), {
            hidden_one: ['Hidden problem.'],
            nowhere: ['Unattached problem.'],
        });

        expect(field('hidden_one').classList.contains('is-invalid')).toBe(false);
        expect(summary().textContent).toBe('Hidden problem.Unattached problem.');
        expect(summary().querySelectorAll('br')).toHaveLength(1);
        expect(document.activeElement).toBe(summary());
    });

    it('highlights a field whose message is blank without printing anything', () => {
        applyFormErrors(form(), { name: [''] });

        expect(field('name').classList.contains('is-invalid')).toBe(true);
        expect(form().querySelector('.invalid-feedback')).toBeNull();
    });

    it('writes server text as text, never markup', () => {
        applyFormErrors(form(), {}, '<img src=x onerror=alert(1)>');

        expect(summary().querySelector('img')).toBeNull();
        expect(summary().textContent).toBe('<img src=x onerror=alert(1)>');
    });
});

describe('clearing marks', () => {
    it('clears every mark it made', () => {
        applyFormErrors(form(), { name: ['Bad.'], nowhere: ['Worse.'] });

        clearFormErrors(form());

        expect(form().querySelector('.is-invalid')).toBeNull();
        expect(form().querySelector('[data-modal-form-error]')).toBeNull();
    });

    it('clears a modal form as its modal reopens', () => {
        applyFormErrors(form(), { name: ['Bad.'] });

        document.getElementById('m').dispatchEvent(new Event('show.bs.modal', { bubbles: true }));

        expect(form().querySelector('.is-invalid')).toBeNull();
    });
});
