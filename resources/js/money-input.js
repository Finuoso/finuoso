// Money as a string, both directions: cleanMoneyValue strips the formatting off
// what a user typed, formatMoney puts it back on what we print.
//
// Users often paste amounts copied from a bank/spreadsheet like "$1,234.56".
// A native <input type="number"> rejects that outright (blocks submission with
// "please enter a number" before any JS or server code runs), so money fields
// use type="text" instead and get their formatting stripped here as the user
// types or pastes, leaving a plain decimal string for the server to validate.
export function initMoneyInputs(root = document) {
    root.querySelectorAll('.money-input').forEach((input) => {
        if (input.dataset.moneyBound) return;
        input.dataset.moneyBound = '1';

        input.addEventListener('input', () => {
            input.value = cleanMoneyValue(input.value);
        });

        input.addEventListener('blur', () => {
            const value = parseFloat(input.value);
            if (!isNaN(value)) input.value = value.toFixed(2);
        });
    });
}

// The sign survives two things it used to be destroyed by, both of which matter
// now the tracking worksheet stores credits.
//
// A lone "-" returns "-" rather than "". This runs on every `input` event, so
// the old `value !== ''` guard erased the minus the instant it was typed and a
// user typing "-50" silently stored +50 — a negative was literally unreachable
// from the keyboard. A bare "-" is not an amount, but that is the *validator's*
// answer: money-cell.js's isNaN check marks it invalid without a request, and
// readGrid/updateProgress both count it as not entered via Number.isFinite.
//
// Wrapping parentheses mean negative, matching NumericInput::sanitize and
// CsvReader::parseNumber. Pasting an accounting-formatted credit is exactly the
// new use case, and the client stripped the sign before the server ever saw it.
export function cleanMoneyValue(raw) {
    const trimmed = raw.trim();
    const negative = trimmed.startsWith('-')
        || (trimmed.startsWith('(') && trimmed.endsWith(')') && trimmed.length > 1);
    let value = raw.replace(/[^\d.]/g, '');
    const parts = value.split('.');
    if (parts.length > 2) value = parts[0] + '.' + parts.slice(1).join('');
    const [intPart, decPart] = value.split('.');
    if (decPart && decPart.length > 2) value = intPart + '.' + decPart.substring(0, 2);
    return negative ? '-' + value : value;
}

// The JS half of <x-money>, which is Number::currency() — plain en-US USD at two
// decimal places. Every page that repaints a rendered figure in place needs it,
// and three of them had grown their own copy.
//
// viz.js's fullMoney/compactMoney are deliberately *not* this: they are
// zero-fraction-digit and compact-notation variants for chart axes and labels,
// where cents are noise. Do not merge the two behind an options bag.
const currencyFormat = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

export function formatMoney(amount) {
    return currencyFormat.format(amount);
}
