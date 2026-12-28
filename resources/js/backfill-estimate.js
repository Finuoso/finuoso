/**
 * The past-years estimate page: keeping a prefilled figure true when its row
 * switches between "For the year" and "A typical month"
 * (backfill/estimate.blade.php).
 *
 * A row is prefilled with a yearly figure. Read as a typical month it would be
 * multiplied by twelve, so while the box still holds the prefilled figure a
 * switch converts it. Anything else in the box is the reader's own answer and is
 * left alone. See the backfill rule in docs/tracking-worksheet-rules.md.
 */
export function initBackfillEstimate(root = document) {
    root.querySelectorAll('[data-estimate-seed]').forEach((row) => {
        const mode = row.querySelector('[data-estimate-mode]');
        const amount = row.querySelector('[data-estimate-amount]');
        if (!mode || !amount) return;

        const forms = {
            annual: row.dataset.estimateSeed,
            monthly: (Number(row.dataset.estimateSeed) / 12).toFixed(2),
        };
        const holds = (grain) => amount.value !== '' && Number(amount.value) === Number(forms[grain]);

        // Which form of the seed is in the box, or null for the reader's own
        // figure. Read against the row's grain, because a typed figure that
        // happens to equal the *other* form is still a typed figure. A skipped
        // row has no grain, so either form counts.
        const read = () => (mode.value === 'skip'
            ? ['annual', 'monthly'].find(holds)
            : [mode.value].find(holds)) ?? null;

        let held = read();

        amount.addEventListener('input', () => {
            held = read();
        });

        mode.addEventListener('change', () => {
            // Skip writes nothing, so the figure waits there as it is.
            if (held === null || mode.value === 'skip' || mode.value === held) return;

            // The seed itself going back to yearly, not the monthly figure times
            // twelve, which would come back a few cents out.
            amount.value = forms[mode.value];
            held = mode.value;
        });
    });
}
