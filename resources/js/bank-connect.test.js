import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { askConsent, initBankConnect, showTerms } from './bank-connect.js';

function page() {
    document.body.innerHTML = `
        <button type="button" id="connect" data-bs-target="#bankConnectModal"
                data-mode="new" data-consent="1" data-consent-provider="example" data-consent-version="2"
                data-field="setup_token" data-label="Setup token"
                data-steps='["Open the provider","<b>Copy</b> the token"]'
                data-help-url="https://provider.example/new" data-help-label="Get a token">Connect a bank</button>
        <button type="button" id="reconnect" data-mode="reconnect" data-consent="" data-consent-provider="example"
                data-consent-version="2" data-id="9" data-name="Everyday Bank"
                data-field="setup_token" data-label="Setup token" data-steps="[]">Reconnect</button>
        <button type="button" id="widget" data-bank-widget data-widget-provider="example"
                data-consent="1" data-consent-provider="example" data-consent-version="2" data-method="POST">Connect a bank</button>
        <button type="button" id="review" data-mode="review" data-consent="1" data-consent-provider="example"
                data-consent-version="2" data-id="9" data-name="Everyday Bank">Review and agree</button>
        <template data-bank-consent-terms="example"><p class="terms">What Finuoso gets</p></template>
        <div id="bankConnectModal">
            <form data-store-action="/bank-connections" action="/somewhere-else">
                <input type="hidden" name="_method" id="bankConnectMethod" value="POST">
                <input type="hidden" name="provider" id="bankConnectProvider" value="example">
                <input type="hidden" name="consent" id="bankConsentValue" value="" disabled>
                <h5 id="bankConnectTitle" tabindex="-1">Connect a bank</h5>
                <div data-connect-step="agree" hidden>
                    <p data-connect-step-label>Step 1 of 2</p>
                    <div id="bankConsentTerms"></div>
                </div>
                <div data-connect-step="task" hidden>
                    <p data-connect-step-label hidden>Step 2 of 2</p>
                    <ol id="bankConnectSteps" hidden></ol>
                    <p id="bankConnectHelpLink" hidden></p>
                    <label id="bankConnectLabel" for="bankConnectToken"></label>
                    <textarea id="bankConnectToken" name="setup_token">left over</textarea>
                </div>
                <button type="button" data-connect-back hidden>Back</button>
                <button type="button" data-connect-agree hidden>Agree and continue</button>
                <button type="submit" id="bankConnectSubmit" hidden>Connect</button>
            </form>
        </div>`;
    initBankConnect();
    return document.getElementById('bankConnectModal');
}

/** Bootstrap's show and hide, as events carrying the trigger. */
function fakeBootstrap() {
    const instance = {
        show: vi.fn((relatedTarget) => {
            const event = new Event('show.bs.modal');
            event.relatedTarget = relatedTarget;
            document.getElementById('bankConnectModal').dispatchEvent(event);
        }),
        hide: vi.fn(() => document.getElementById('bankConnectModal').dispatchEvent(new Event('hidden.bs.modal'))),
    };
    window.bootstrap = { Modal: { getOrCreateInstance: () => instance } };
    return instance;
}

const open = (id) => fakeBootstrap().show(document.getElementById(id));
const q = (selector) => document.querySelector(selector);
const visible = (selector) => !q(selector).hidden;

describe('bank-connect', () => {
    beforeEach(() => fakeBootstrap());
    afterEach(() => { delete window.bootstrap; });

    it('opens on the agreement, with nothing to post yet and the work out of sight', () => {
        page();
        open('connect');

        expect(visible('[data-connect-step="agree"]')).toBe(true);
        expect(visible('[data-connect-step="task"]')).toBe(false);
        expect(q('#bankConsentTerms .terms').textContent).toBe('What Finuoso gets');
        expect(visible('[data-connect-agree]')).toBe(true);
        expect(visible('#bankConnectSubmit')).toBe(false);
        expect(visible('[data-connect-back]')).toBe(false);
        expect(q('#bankConsentValue').disabled).toBe(true);
        expect(q('#bankConsentValue').value).toBe('');
    });

    it('puts the version on the form on Agree and continue, and moves to the work', () => {
        page();
        open('connect');
        q('[data-connect-agree]').click();

        expect(q('#bankConsentValue').disabled).toBe(false);
        expect(q('#bankConsentValue').value).toBe('2');
        expect(visible('[data-connect-step="agree"]')).toBe(false);
        expect(visible('[data-connect-step="task"]')).toBe(true);
        expect(visible('[data-connect-step="task"] [data-connect-step-label]')).toBe(true);
        expect(visible('#bankConnectSubmit')).toBe(true);
        expect(visible('[data-connect-back]')).toBe(true);
        expect(visible('[data-connect-agree]')).toBe(false);
        expect(document.activeElement).toBe(q('#bankConnectToken'));
    });

    it('takes the agreement back with Back', () => {
        page();
        open('connect');
        q('[data-connect-agree]').click();
        q('[data-connect-back]').click();

        expect(q('#bankConsentValue').disabled).toBe(true);
        expect(q('#bankConsentValue').value).toBe('');
        expect(visible('[data-connect-step="agree"]')).toBe(true);
        expect(visible('#bankConnectSubmit')).toBe(false);
        expect(document.activeElement).toBe(q('#bankConnectTitle'));
    });

    it('fills the work from the trigger, building the steps as text', () => {
        page();
        open('connect');

        const form = q('#bankConnectModal form');
        expect(form.getAttribute('action')).toBe('/bank-connections');
        expect(q('#bankConnectMethod').value).toBe('POST');
        expect(q('#bankConnectToken').value).toBe('');
        expect(q('#bankConnectToken').name).toBe('setup_token');
        expect([...document.querySelectorAll('#bankConnectSteps li')].map((li) => li.textContent))
            .toEqual(['Open the provider', '<b>Copy</b> the token']);
        expect(q('#bankConnectSteps b')).toBeNull();
        expect(q('#bankConnectHelpLink a').textContent).toBe('Get a token');
    });

    it('opens a Reconnect that already agreed straight at the work, with no Back', () => {
        page();
        open('reconnect');

        expect(visible('[data-connect-step="agree"]')).toBe(false);
        expect(visible('[data-connect-step="task"]')).toBe(true);
        expect(visible('[data-connect-step="task"] [data-connect-step-label]')).toBe(false);
        expect(visible('[data-connect-back]')).toBe(false);
        expect(visible('#bankConnectSubmit')).toBe(true);
        expect(q('#bankConnectSubmit').textContent).toBe('Reconnect');
        expect(q('#bankConsentValue').disabled).toBe(true);
        expect(q('#bankConnectTitle').textContent).toBe('Reconnect Everyday Bank');
        expect(q('#bankConnectModal form').getAttribute('action')).toBe('/bank-connections/9');
        expect(q('#bankConnectMethod').value).toBe('PUT');
        expect(q('#bankConnectProvider').disabled).toBe(true);
    });

    it('offers nothing to agree to when the page has no wording for the provider', () => {
        page();
        q('#connect').dataset.consentProvider = 'missing';
        open('connect');

        expect(q('[data-connect-agree]').disabled).toBe(true);
        expect(q('#bankConsentTerms').textContent).toMatch(/could not be shown/);
    });

    it('asks a widget in the same first step, and opens it only on Agree', () => {
        page();
        const bootstrap = fakeBootstrap();
        const onAgree = vi.fn();

        expect(askConsent(q('#widget'), onAgree)).toBe(true);
        expect(bootstrap.show).toHaveBeenCalledWith(q('#widget'));
        expect(visible('[data-connect-step="agree"]')).toBe(true);
        expect(onAgree).not.toHaveBeenCalled();

        q('[data-connect-agree]').click();
        expect(bootstrap.hide).toHaveBeenCalled();
        expect(onAgree).toHaveBeenCalledTimes(1);
        // A widget's form is its own: the paste form posts nothing for it.
        expect(q('#bankConsentValue').disabled).toBe(true);
    });

    it('runs nothing for a widget whose agreement was cancelled', () => {
        page();
        const bootstrap = fakeBootstrap();
        const onAgree = vi.fn();

        askConsent(q('#widget'), onAgree);
        bootstrap.hide();
        // A later open for a paste flow must not inherit the widget's callback.
        open('connect');
        q('[data-connect-agree]').click();
        expect(onAgree).not.toHaveBeenCalled();
    });

    it('reviews a working connection in one step, posting the agreement and no token', () => {
        page();
        open('review');

        expect(visible('[data-connect-step="agree"]')).toBe(true);
        expect(visible('[data-connect-step="agree"] [data-connect-step-label]')).toBe(false);
        expect(q('[data-connect-agree]').textContent).toBe('Agree');
        expect(q('#bankConnectTitle').textContent).toBe('How Finuoso uses your bank data');
        expect(q('#bankConnectToken').disabled).toBe(true);

        const form = q('#bankConnectModal form');
        const submit = vi.spyOn(form, 'requestSubmit').mockImplementation(() => {});
        q('[data-connect-agree]').click();
        expect(form.getAttribute('action')).toBe('/bank-connections/9/consent');
        expect(q('#bankConnectMethod').value).toBe('POST');
        expect(q('#bankConnectProvider').disabled).toBe(true);
        expect(q('#bankConsentValue').disabled).toBe(false);
        expect(q('#bankConsentValue').value).toBe('2');
        expect(submit).toHaveBeenCalledOnce();
        // No second step to go to.
        expect(visible('[data-connect-step="task"]')).toBe(false);

        // The next Connect gets its token field and wording back.
        open('connect');
        expect(q('#bankConnectToken').disabled).toBe(false);
        expect(q('[data-connect-agree]').textContent).toBe('Agree and continue');
        expect(visible('[data-connect-step="agree"] [data-connect-step-label]')).toBe(true);
        expect(q('#bankConnectProvider').disabled).toBe(false);
    });

    it('refuses a provider key that is not a plain identifier', () => {
        page();
        const holder = document.createElement('div');
        expect(showTerms(holder, 'example"] , template[x')).toBe(false);
        expect(showTerms(holder, 'example')).toBe(true);
    });
});
