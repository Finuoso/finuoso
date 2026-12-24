import { describe, it, expect, beforeEach, vi } from 'vitest';
import { connectWithConsent, fillAnswer, loadScript, openWidget, sessionOptions } from './bank-widget.js';
import { ApiError } from './api.js';

function page() {
    document.body.innerHTML = `
        <div>
            <button type="button" data-bank-widget
                    data-widget-provider="example"
                    data-widget-script="https://cdn.widget.example/connect.js"
                    data-widget-options='{"applicationId":"app_x","nonce":"n1"}'
                    data-action="/bank-connections/7"
                    data-method="PUT">Reconnect</button>
        </div>
        <form id="bankWidgetForm" action="/" method="post">
            <input name="_method" value="POST">
            <input name="provider" value="">
            <input name="widget" value="">
            <input name="nonce" value="n1">
        </form>`;
    return [document.querySelector('[data-bank-widget]'), document.getElementById('bankWidgetForm')];
}

describe('bank-widget', () => {
    beforeEach(() => {
        document.head.innerHTML = '<script nonce="pagenonce"></script>';
    });

    it('points the answer form at the button and carries the answer as JSON', () => {
        const [button, form] = page();
        fillAnswer(form, button, { accessToken: 'tok', enrollment: { id: 'enr_1' } });

        expect(form.getAttribute('action')).toBe('/bank-connections/7');
        expect(form.querySelector('[name="_method"]').value).toBe('PUT');
        expect(form.querySelector('[name="provider"]').value).toBe('example');
        expect(JSON.parse(form.querySelector('[name="widget"]').value)).toEqual({ accessToken: 'tok', enrollment: { id: 'enr_1' } });
        expect(form.querySelector('[name="nonce"]').value).toBe('n1');
    });

    it('loads a provider script once, carrying the page nonce', async () => {
        const first = loadScript('https://cdn.example.test/a.js');
        const again = loadScript('https://cdn.example.test/a.js');
        const tags = document.head.querySelectorAll('script[src="https://cdn.example.test/a.js"]');

        expect(tags).toHaveLength(1);
        expect(tags[0].nonce).toBe('pagenonce');
        tags[0].dispatchEvent(new Event('load'));
        await expect(first).resolves.toBeUndefined();
        expect(again).toBe(first);
    });

    it('opens the widget with the server options and submits its answer', async () => {
        const [button, form] = page();
        const submit = vi.spyOn(form, 'submit').mockImplementation(() => {});
        let callbacks;
        const open = vi.fn((options, cb) => { callbacks = cb; });

        const opening = openWidget(button, form, { example: open });
        document.head.querySelector('script[src*="cdn.widget.example"]').dispatchEvent(new Event('load'));
        await opening;

        expect(open).toHaveBeenCalledWith({ applicationId: 'app_x', nonce: 'n1' }, expect.any(Object));
        expect(button.disabled).toBe(true);
        callbacks.onSuccess({ accessToken: 'tok' });
        expect(submit).toHaveBeenCalledOnce();
    });

    it('gives the button back when the reader closes the widget', async () => {
        const [button, form] = page();
        // Its own script URL: one loaded by an earlier test is already cached, by design.
        button.dataset.widgetScript = 'https://cdn.example.test/exit.js';
        const opening = openWidget(button, form, { example: (o, cb) => cb.onExit() });
        document.head.querySelector('script[src*="exit.js"]').dispatchEvent(new Event('load'));
        await opening;

        expect(button.disabled).toBe(false);
    });

    it('says so when the provider script cannot load, and can try again', async () => {
        const [button, form] = page();
        button.dataset.widgetScript = 'https://cdn.example.test/broken.js';
        const opening = openWidget(button, form, { example: vi.fn() });
        document.head.querySelector('script[src*="broken.js"]').dispatchEvent(new Event('error'));
        await opening;

        expect(button.disabled).toBe(false);
        expect(document.querySelector('[data-bank-widget-note]').textContent).toMatch(/could not be opened/);
        loadScript('https://cdn.example.test/broken.js');
        expect(document.head.querySelectorAll('script[src*="broken.js"]')).toHaveLength(2);
    });

    describe('a widget whose options finish at the click', () => {
        it('asks the session endpoint, for a repair naming its connection, and merges the answer', async () => {
            const [button] = page();
            button.dataset.widgetSession = '/bank-connections/widget-session';
            button.dataset.widgetConnection = '7';
            const fetcher = vi.fn().mockResolvedValue({ options: { token: 'link-sandbox-1' } });

            const options = await sessionOptions(button, { applicationId: 'app_x' }, fetcher);

            expect(fetcher).toHaveBeenCalledWith('/bank-connections/widget-session', {
                method: 'POST',
                body: { provider: 'example', connection: 7 },
            });
            expect(options).toEqual({ applicationId: 'app_x', token: 'link-sandbox-1' });
        });

        it('asks nothing for a widget without a session', async () => {
            const [button] = page();
            const fetcher = vi.fn();

            expect(await sessionOptions(button, { a: 1 }, fetcher)).toEqual({ a: 1 });
            expect(fetcher).not.toHaveBeenCalled();
        });

        it('says the server\'s own refusal and gives the button back', async () => {
            const [button, form] = page();
            button.dataset.widgetScript = 'https://cdn.example.test/session.js';
            button.dataset.widgetSession = '/bank-connections/widget-session';
            const open = vi.fn();
            const fetcher = vi.fn().mockRejectedValue(new ApiError(422, 'You have reached the limit of 10 bank connections.'));

            const opening = openWidget(button, form, { example: open }, fetcher);
            document.head.querySelector('script[src*="session.js"]').dispatchEvent(new Event('load'));
            await opening;

            expect(open).not.toHaveBeenCalled();
            expect(button.disabled).toBe(false);
            expect(document.querySelector('[data-bank-widget-note]').textContent).toBe('You have reached the limit of 10 bank connections.');
        });
    });

    describe('the agreement before the widget opens', () => {
        function withConsent() {
            const [button, form] = page();
            button.dataset.consent = '1';
            button.dataset.consentVersion = '3';
            form.insertAdjacentHTML('beforeend', '<input name="consent" value="">');
            return [button, form];
        }

        it('opens nothing until the agreement is accepted, then carries its version', () => {
            const [button, form] = withConsent();
            const open = vi.fn();
            let agree;
            const ask = vi.fn((asking, onAgree) => { agree = onAgree; return true; });

            connectWithConsent(button, form, { ask, open });
            // The agreement is asked for this button, in the connect modal's first step (bank-connect.js).
            expect(ask).toHaveBeenCalledWith(button, expect.any(Function));
            expect(open).not.toHaveBeenCalled();
            expect(form.querySelector('[name="consent"]').value).toBe('');

            agree();
            expect(form.querySelector('[name="consent"]').value).toBe('3');
            expect(open).toHaveBeenCalledWith(button, form);
        });

        it('opens straight away when this connection already agreed, posting no version', () => {
            const [button, form] = withConsent();
            button.dataset.consent = '';
            form.querySelector('[name="consent"]').value = '3';
            const open = vi.fn();
            const ask = vi.fn();

            connectWithConsent(button, form, { ask, open });
            expect(ask).not.toHaveBeenCalled();
            expect(open).toHaveBeenCalled();
            expect(form.querySelector('[name="consent"]').value).toBe('');
        });

        it('says so rather than opening when the page has nowhere to ask', () => {
            const [button, form] = withConsent();
            button.dataset.widgetProvider = 'missing';
            const open = vi.fn();

            connectWithConsent(button, form, { ask: () => false, open });
            expect(open).not.toHaveBeenCalled();
            expect(document.querySelector('[data-bank-widget-note]').textContent).toMatch(/could not be started/);
        });
    });
});
