import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createAutosaveIndicator } from './toast';

beforeEach(() => {
    document.body.innerHTML = '<div id="toastContainer"></div>';
    vi.stubGlobal('bootstrap', {
        Toast: class { show() {} hide() {} },
    });
});

function toast() {
    return document.querySelector('#toastContainer .toast');
}

describe('createAutosaveIndicator', () => {
    it('reports a failed burst in red', () => {
        const indicator = createAutosaveIndicator();
        indicator.begin();
        indicator.end({ failed: true });

        expect(toast().classList.contains('text-bg-danger')).toBe(true);
        expect(toast().textContent).toContain('Could not save');
    });

    // The element is reused, so the red a failure left behind must not carry
    // over onto the next "Saving…".
    it('starts the next save neutral after a failure', () => {
        const indicator = createAutosaveIndicator();
        indicator.begin();
        indicator.end({ failed: true });
        indicator.begin();

        expect(toast().classList.contains('text-bg-danger')).toBe(false);
        expect(toast().classList.contains('text-bg-secondary')).toBe(true);
        expect(toast().textContent).toBe('Saving…');
    });
});
