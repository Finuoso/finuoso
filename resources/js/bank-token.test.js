import { describe, it, expect, beforeEach } from 'vitest';
import { tidyToken, tokenProblem, initBankToken } from './bank-token.js';

const token = btoa('https://bridge.simplefin.org/simplefin/claim/ABC123');

describe('tidyToken', () => {
    it('removes spaces and line breaks picked up with a copy', () => {
        expect(tidyToken(`  ${token.slice(0, 10)}\n${token.slice(10)} \t`)).toBe(token);
    });
});

describe('tokenProblem', () => {
    it('says nothing about a whole token, an empty field, or a shape it does not know', () => {
        expect(tokenProblem(token, 'base64-url')).toBe('');
        expect(tokenProblem('', 'base64-url')).toBe('');
        expect(tokenProblem('anything at all', undefined)).toBe('');
    });

    it('names a pasted address', () => {
        expect(tokenProblem('https://bridge.simplefin.org/simplefin/create', 'base64-url')).toMatch(/web address/);
    });

    it('names a token that is cut short or is something else', () => {
        expect(tokenProblem(token.slice(0, token.length - 3) + '!', 'base64-url')).toMatch(/whole setup token/);
        expect(tokenProblem(btoa('not a claim url'), 'base64-url')).toMatch(/does not look like a setup token/);
    });
});

describe('initBankToken', () => {
    beforeEach(() => {
        document.body.innerHTML = '<textarea id="bankConnectToken" data-token-shape="base64-url"></textarea><div id="bankConnectCheck" hidden></div>';
    });

    it('tidies the field and shows the hint, then clears it', () => {
        initBankToken();
        const field = document.getElementById('bankConnectToken');
        const note = document.getElementById('bankConnectCheck');

        field.value = 'https://example.test';
        field.dispatchEvent(new Event('input'));
        expect(note.hidden).toBe(false);
        expect(note.textContent).toMatch(/web address/);

        field.value = ` ${token}\n`;
        field.dispatchEvent(new Event('input'));
        expect(field.value).toBe(token);
        expect(note.hidden).toBe(true);
    });

    it('does nothing on a page without the modal', () => {
        document.body.innerHTML = '';
        expect(() => initBankToken()()).not.toThrow();
    });
});
