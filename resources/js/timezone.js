/**
 * Tell the server which timezone this browser is in, once per account.
 *
 * The layout puts `data-timezone-url` on <body> only while no zone is kept, so
 * this does nothing on every later page, and the endpoint only fills a blank: a
 * zone picked in Settings is never overwritten by a browser on a trip.
 *
 * Quiet on failure. The page is already drawn in the server's zone, which is
 * what everybody had before, and the next page load asks again.
 */
import { apiFetch } from './api';

export function initTimezone() {
    const url = document.body.dataset.timezoneUrl;
    if (!url) {
        return;
    }

    // Empty or undefined in a browser that will not say (some privacy modes).
    const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (!timezone) {
        return;
    }

    apiFetch(url, { method: 'PUT', body: { timezone } })
        .then((kept) => {
            delete document.body.dataset.timezoneUrl;

            // Settings → General may be the page doing the asking, with its picker
            // drawn before there was anything to show.
            const picker = document.getElementById('timezone');
            if (picker && kept?.timezone) {
                picker.value = kept.timezone;
            }
        })
        .catch(() => {});
}
