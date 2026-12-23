import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const apiFetch = vi.fn();
vi.mock('./api', () => ({ apiFetch: (...args) => apiFetch(...args) }));

import { initTimezone } from './timezone';

const reports = (timeZone) => vi.spyOn(Intl, 'DateTimeFormat').mockReturnValue({ resolvedOptions: () => ({ timeZone }) });
const settle = () => new Promise((resolve) => setTimeout(resolve));

beforeEach(() => {
    apiFetch.mockReset().mockResolvedValue({ timezone: 'America/Denver' });
    document.body.innerHTML = '';
    document.body.dataset.timezoneUrl = '/settings/timezone';
});

afterEach(() => vi.restoreAllMocks());

describe('initTimezone', () => {
    it('reports the browser zone while the account has none', async () => {
        reports('America/Denver');
        initTimezone();
        await settle();

        expect(apiFetch).toHaveBeenCalledWith('/settings/timezone', { method: 'PUT', body: { timezone: 'America/Denver' } });
        expect(document.body.dataset.timezoneUrl).toBeUndefined();
    });

    it('asks nothing once a zone is kept', () => {
        delete document.body.dataset.timezoneUrl;
        initTimezone();

        expect(apiFetch).not.toHaveBeenCalled();
    });

    it('asks nothing when the browser will not say', () => {
        reports(undefined);
        initTimezone();

        expect(apiFetch).not.toHaveBeenCalled();
    });

    it('moves a picker drawn before the answer to what was kept', async () => {
        reports('America/Denver');
        document.body.innerHTML = '<select id="timezone"><option value="UTC" selected></option><option value="America/Denver"></option></select>';
        initTimezone();
        await settle();

        expect(document.getElementById('timezone').value).toBe('America/Denver');
    });

    it('stays quiet and asks again next time when the save fails', async () => {
        reports('America/Denver');
        apiFetch.mockRejectedValue(new Error('offline'));
        initTimezone();
        await settle();

        expect(document.body.dataset.timezoneUrl).toBe('/settings/timezone');
    });
});
