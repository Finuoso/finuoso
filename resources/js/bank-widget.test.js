import { describe, it, expect, beforeEach, vi } from 'vitest';
import { fillAnswer, loadScript, openWidget, widgets } from './bank-widget.js';

function page() {
    document.body.innerHTML = `
        <div>
            <button type="button" data-bank-widget
                    data-widget-provider="teller"
                    data-widget-script="https://cdn.teller.io/connect/connect.js"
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
        expect(form.querySelector('[name="provider"]').value).toBe('teller');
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

        const opening = openWidget(button, form, { teller: open });
        document.head.querySelector('script[src*="cdn.teller.io"]').dispatchEvent(new Event('load'));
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
        const opening = openWidget(button, form, { teller: (o, cb) => cb.onExit() });
        document.head.querySelector('script[src*="exit.js"]').dispatchEvent(new Event('load'));
        await opening;

        expect(button.disabled).toBe(false);
    });

    it('says so when the provider script cannot load, and can try again', async () => {
        const [button, form] = page();
        button.dataset.widgetScript = 'https://cdn.example.test/broken.js';
        const opening = openWidget(button, form, { teller: vi.fn() });
        document.head.querySelector('script[src*="broken.js"]').dispatchEvent(new Event('error'));
        await opening;

        expect(button.disabled).toBe(false);
        expect(document.querySelector('[data-bank-widget-note]').textContent).toMatch(/could not be opened/);
        loadScript('https://cdn.example.test/broken.js');
        expect(document.head.querySelectorAll('script[src*="broken.js"]')).toHaveLength(2);
    });

    it('opens Teller Connect through its own setup call', () => {
        const opened = vi.fn();
        window.TellerConnect = { setup: vi.fn(() => ({ open: opened })) };
        const onSuccess = () => {};
        widgets.teller({ applicationId: 'app_x' }, { onSuccess, onExit: () => {} });

        expect(window.TellerConnect.setup).toHaveBeenCalledWith(expect.objectContaining({ applicationId: 'app_x', onSuccess }));
        expect(opened).toHaveBeenCalledOnce();
    });
});
