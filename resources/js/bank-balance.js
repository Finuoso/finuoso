// The ledger's "Doesn't match your bank?" dialog
// (ledger/partials/_bank-balance-modal.blade.php): the owner types what the bank
// says and this says what Set Balance would do, before it does it. The
// set-from-bank rule in docs/bank-sync-rules.md.
//
// The figures are fetched as it opens, since ticking a row cleared moves them
// without a reload. Display only: the server works the change out again, and
// refuses if the cleared balance this sentence was drawn from has moved.
import { formatMoney } from './money-input';

/**
 * What saving this figure would do, as sentences. `cleared` and `later` are
 * stored figures, negative when owed; `figure` is as typed, so what is owed on a
 * card or a loan (`owed`) arrives positive. The balances named are the ones the
 * page's own Cleared line shows, before and after.
 */
export function describeBankBalance({ figure, cleared, later, uncleared, day, owed }) {
    if (!Number.isFinite(figure)) return { changes: false, lines: [] };

    const cents = (n) => Math.round(n * 100);
    const now = cents(cleared) + cents(later);
    const shift = cents(owed ? -figure : figure) - cents(cleared);
    if (shift === 0) return { changes: false, lines: ['This already matches your cleared balance.'] };

    const lines = [`Your cleared balance changes from ${formatMoney(now / 100)} to ${formatMoney((now + shift) / 100)}. Your transactions stay the same.`];
    if (cents(later) !== 0) {
        lines.push(`That counts ${formatMoney(cents(later) / 100)} of cleared transactions dated after ${day}.`);
    }
    if (uncleared > 0) {
        lines.push(`${uncleared === 1 ? '1 uncleared transaction isn’t' : `${uncleared} uncleared transactions aren’t`} counted. If your bank already shows ${uncleared === 1 ? 'it, mark it' : 'any, mark them'} cleared first.`);
    }

    return { changes: true, lines };
}

/** @param {(url: string) => Promise<object>} fetchFigures injected, so a test needs no fetch */
export function initBankBalance(fetchFigures, root = document) {
    const modal = root.querySelector('#bankBalanceModal');
    if (!modal) return;

    const el = (id) => modal.querySelector(`#${id}`);
    const owed = modal.dataset.owed === '1';
    const field = el('bankBalance');
    const use = el('bankBalanceUse');
    let at = null;
    let opened = 0;

    // As the field takes it: what is owed reads positive.
    const entered = (stored) => (owed ? -Number(stored) : Number(stored)) || 0;

    const sync = () => {
        const { changes, lines } = at === null ? { changes: false, lines: [] } : describeBankBalance({
            figure: parseFloat(field.value),
            cleared: Number(at.cleared),
            later: Number(at.later),
            uncleared: at.uncleared,
            day: at.day,
            owed,
        });
        el('bankBalanceEffect').replaceChildren(...lines.map((line, i) => {
            const p = document.createElement('p');
            p.className = i === 0 ? 'mb-1' : 'small text-body-secondary mb-1';
            p.textContent = line;
            return p;
        }));
        el('bankBalanceSave').disabled = !changes;
    };

    const show = (notice) => {
        el('bankBalanceNotice').textContent = notice;
        el('bankBalanceFields').classList.toggle('d-none', notice !== '');
        sync();
    };

    modal.addEventListener('show.bs.modal', async () => {
        const turn = ++opened;
        at = null;
        field.value = '';
        show('Loading…');
        let answer;
        try {
            answer = await fetchFigures(modal.dataset.url);
        } catch {
            if (turn === opened) show('Could not load this balance.');
            return;
        }
        if (turn !== opened) return;
        if (answer.needs_sync) {
            show('Your bank has not reported a balance lately. Sync it from the Accounts page, then come back.');
            return;
        }

        at = answer;
        const fed = at.reported !== null;
        el('bankBalanceCleared').value = at.cleared;
        el('bankBalanceDay').textContent = fed ? `on ${at.day}, when it last synced` : 'today';
        use.classList.toggle('d-none', !fed);
        use.textContent = fed ? `Use ${formatMoney(entered(at.reported))}, what your bank reported` : '';
        el('bankBalanceHeld').classList.toggle('d-none', at.held === 0);
        el('bankBalanceHeld').querySelector('span').textContent = at.held === 1
            ? '1 transaction from your bank is waiting for review.'
            : `${at.held} transactions from your bank are waiting for review.`;
        show('');
        field.focus();
    });

    // Bootstrap takes the focus for the dialog once it has slid in, so a read
    // answered before then needs asking again.
    modal.addEventListener('shown.bs.modal', () => field.focus());
    field.addEventListener('input', sync);
    use.addEventListener('click', () => {
        field.value = entered(at.reported).toFixed(2);
        sync();
    });
}
