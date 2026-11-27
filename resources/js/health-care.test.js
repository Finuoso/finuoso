// The Care estimate tab: a saved count posts one field to its own URL, and the
// strip is repainted from the server's answer — never computed here.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';

vi.mock('./api', () => ({ apiFetch: vi.fn() }));

const { apiFetch } = await import('./api');
const { initHealthCare, repaintResults } = await import('./health-care');

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
    document.body.innerHTML = '';
});

const strip = `<table data-health-results><tbody>
    <tr data-plan="7"><td data-column="medium"><span data-net>$1</span><span data-cheapest class="d-none">Lowest</span><span data-oop>$1</span></td></tr>
    <tr data-plan="8"><td data-column="medium"><span data-net>$2</span><span data-cheapest>Lowest</span><span data-oop>$2</span></td></tr>
</tbody></table>`;

const results = {
    plans: [
        { id: 7, name: 'A', columns: { medium: { net: 4321.4, oop: 900, cheapest: true } } },
        { id: 8, name: 'B', columns: { medium: { net: 5000, oop: 120.6, cheapest: false } } },
    ],
};

describe('the results strip', () => {
    test('takes the server figures and moves the Lowest mark', () => {
        document.body.innerHTML = strip;
        repaintResults(document, results);

        const [a, b] = document.querySelectorAll('[data-column="medium"]');
        expect(a.querySelector('[data-net]').textContent).toBe('$4,321');
        expect(a.querySelector('[data-oop]').textContent).toBe('$900');
        expect(a.querySelector('[data-cheapest]').classList.contains('d-none')).toBe(false);
        expect(b.querySelector('[data-cheapest]').classList.contains('d-none')).toBe(true);
        expect(b.querySelector('[data-oop]').textContent).toBe('$121');
    });
});

describe('a count cell', () => {
    test('saves its own field to its own URL and repaints from the answer', async () => {
        document.body.innerHTML = strip + `<table id="healthCareGrid"><tbody><tr><td>
            <input value="1" data-count-field="medium_count" data-count-url="/health-care-needs/5/counts">
        </td></tr></tbody></table>`;
        apiFetch.mockResolvedValue({ need: { medium_count: 4 }, results });
        initHealthCare(document);

        const input = document.querySelector('[data-count-field]');
        input.value = '4';
        input.dispatchEvent(new Event('input'));
        input.dispatchEvent(new Event('blur'));
        await vi.advanceTimersByTimeAsync(0);

        expect(apiFetch).toHaveBeenCalledWith('/health-care-needs/5/counts', { method: 'PUT', body: { medium_count: 4 } });
        expect(document.querySelector('[data-plan="7"] [data-net]').textContent).toBe('$4,321');
    });
});
