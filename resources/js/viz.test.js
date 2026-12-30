// The marker-label layout shared by the payment axis and the retirement chart.
// The labels used to alternate between two heights, which separated two
// neighbours and no more: three markers within $75 on the debt Overview printed
// as one smudge.

import { describe, expect, test } from 'vitest';
import { labelHeadroom, labelRows, packTicks, placeLabels } from './viz';

/** Spans of the labels in each row, so overlap can be checked row by row. */
function overlaps(items, placed, gap = 0) {
    const bad = [];
    placed.forEach((a, i) => placed.forEach((b, j) => {
        if (j <= i || a.row !== b.row) return;
        const [a0, a1] = [a.start, a.start + items[i].width];
        const [b0, b1] = [b.start, b.start + items[j].width];
        if (a0 < b1 + gap && b0 < a1 + gap) bad.push([i, j]);
    }));
    return bad;
}

describe('placeLabels', () => {
    test('centers a lone label on its rule', () => {
        const [only] = placeLabels([{ x: 300, width: 100 }], 0, 640);

        expect(only).toEqual({ start: 250, row: 0 });
    });

    test('keeps labels far apart in the first row', () => {
        const items = [{ x: 100, width: 80 }, { x: 300, width: 80 }, { x: 500, width: 80 }];
        const placed = placeLabels(items, 0, 640);

        expect(placed.map((p) => p.row)).toEqual([0, 0, 0]);
        expect(labelRows(placed)).toBe(1);
    });

    test('never overprints three rules within one label width', () => {
        // The debt Overview that prompted this: today's payment, a plan's own
        // payment and the funded ceiling inside ~30px, a fourth plan further on.
        const items = [
            { x: 135, width: 95 }, // What you pay now
            { x: 154, width: 140 }, // Move the Visa to a 0% card
            { x: 164, width: 130 }, // What your budget covers
            { x: 291, width: 150 }, // Avalanche, another $400 a month
        ];
        const placed = placeLabels(items, 80, 1376);

        expect(overlaps(items, placed)).toEqual([]);
        expect(labelRows(placed)).toBeLessThanOrEqual(3);
    });

    test('touches its own rule in every position it takes', () => {
        const items = [{ x: 200, width: 120 }, { x: 215, width: 120 }, { x: 228, width: 120 }];

        placeLabels(items, 0, 640).forEach((p, i) => {
            expect(p.start).toBeLessThanOrEqual(items[i].x);
            expect(p.start + items[i].width).toBeGreaterThanOrEqual(items[i].x);
        });
    });

    test('keeps a label inside the bounds at either edge', () => {
        const items = [{ x: 82, width: 120 }, { x: 630, width: 120 }];
        const placed = placeLabels(items, 80, 640);

        expect(placed[0].start).toBe(80);
        expect(placed[1].start + items[1].width).toBe(640);
    });

    test('answers in the order it was given, whatever the x order', () => {
        const items = [{ x: 500, width: 60 }, { x: 100, width: 60 }];
        const placed = placeLabels(items, 0, 640);

        expect(placed[0].start).toBe(470);
        expect(placed[1].start).toBe(70);
    });

    test('holds to the row cap it is given', () => {
        const items = [0, 1, 2, 3].map((i) => ({ x: 300 + i, width: 100 }));

        expect(labelRows(placeLabels(items, 0, 640, 2))).toBe(2);
    });
});

describe('labelHeadroom', () => {
    test('needs nothing for no labels and grows a row at a time', () => {
        expect(labelHeadroom(0)).toBe(0);
        expect(labelHeadroom(2) - labelHeadroom(1)).toBe(12);
    });

    test('fits two rows inside the margins both charts already had', () => {
        // payment-curve.js's 26px and retirement-chart.js's 30px: a chart with
        // one or two rows of labels draws exactly as tall a plot as before.
        expect(labelHeadroom(1)).toBeLessThanOrEqual(26);
        expect(labelHeadroom(2)).toBeLessThanOrEqual(30);
    });
});

describe('packTicks', () => {
    const at = (...xs) => xs.map((x) => ({ x, width: 40 }));

    test('leaves ticks that fit exactly where they are', () => {
        expect(packTicks(at(50, 150, 250), 0, 400)).toEqual([
            { index: 0, center: 50 }, { index: 1, center: 150 }, { index: 2, center: 250 },
        ]);
    });

    test('drops the step beside the last one, and never the last', () => {
        expect(packTicks(at(50, 150, 250, 262), 0, 400).map((t) => t.index)).toEqual([0, 1, 3]);
    });

    test('holds the end labels inside the drawing', () => {
        const packed = packTicks(at(10, 395), 0, 400);

        expect(packed.map((t) => t.center)).toEqual([20, 380]);
    });

    test('keeps the first when only one fits', () => {
        expect(packTicks(at(50, 60), 0, 400).map((t) => t.index)).toEqual([0]);
        expect(packTicks([], 0, 400)).toEqual([]);
    });
});
