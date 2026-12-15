// Laptop modes as the app sees them (FSD §16b): the mode on the printer page,
// guest mail addresses masked in the log in event mode, and the mail alert
// switch in dev mode. The test hook writes the mode file as photobooth-setup's
// booth-mode does on the laptop and runs bin/booth-mode-app. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, resultPhoto, takePhoto } from '../../lib/booth';
import { boothPrint } from '../../lib/booth-print';
import { mailReady } from '../../lib/mail';
import { bp, openPrinterPage, setMailAlerts } from '../../lib/printer-page';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const T_UI = 2_000;

async function testOp(op: string, params: Record<string, string> = {}): Promise<any> {
    const q = new URLSearchParams({ op, ...params });
    const r = await fetch(`${BASE}/api/booth/test.php?${q}`, { method: 'POST' });
    const body = await r.json();
    expect(r.status, `test.php ${op}: ${JSON.stringify(body)}`).toBe(200);
    return body;
}
const setMode = (m: 'event' | 'dev' | 'none', app = false) => testOp('mode', { m, ...(app ? { app: '1' } : {}) });
const mainLog = async (): Promise<string[]> => (await testOp('main-log', { n: '200' })).lines;

async function sendPic(page: Page, image: string, recipient: string): Promise<any> {
    const r = (await page.evaluate(
        `(async () => {
            const fd = new FormData();
            fd.append('image', ${JSON.stringify(image)});
            fd.append('recipient', ${JSON.stringify(recipient)});
            if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + '/sendPic.php', { method: 'POST', body: fd });
            return res.text();
        })()`,
    )) as string;
    return JSON.parse(r);
}

test.describe.configure({ mode: 'serial' });

test.afterEach(async ({ admin }) => {
    await setMode('none');
    await adminSet(admin, { 'dev[loglevel]': 0 });
});

test('T-16b-d mode file event / dev / none · printer page shows "Event-Modus" / "Dev-Modus" / nothing within T_ui (FR-16b.3)', async ({ operator }) => {
    await setMode('event');
    await openPrinterPage(operator);
    await expect(bp(operator, 'mode')).toHaveText('Event-Modus', { timeout: T_UI });
    await setMode('dev');
    await expect(bp(operator, 'mode')).toHaveText('Dev-Modus', { timeout: T_UI + 1_000 });
    await setMode('none');
    await expect(bp(operator, 'mode')).toBeHidden({ timeout: T_UI + 1_000 });
});

test('T-16b-f event mode · loglevel 1, a refused address is logged masked; dev mode · loglevel 2, logged in full (FR-16b.12)', async ({ booth, admin }) => {
    await adminSet(admin, { 'mail[enabled]': true });
    await mailReady(admin);
    const address = 'anna..guest@example.org';
    const masked = 'a***@example.org';

    expect((await setMode('event', true)).app.exit).toBe(0);
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    let before = await mainLog();
    expect((await sendPic(booth, name, address)).code).toBe('invalid');
    let added = (await mainLog()).filter((l) => !before.includes(l));
    expect(added.some((l) => l.includes(masked)), added.join('\n')).toBe(true);
    expect(added.some((l) => l.includes('guest@example.org')), 'full address in event mode').toBe(false);

    expect((await setMode('dev', true)).app.exit).toBe(0);
    await openBooth(booth);
    before = await mainLog();
    expect((await sendPic(booth, name, address)).code).toBe('invalid');
    added = (await mainLog()).filter((l) => !before.includes(l));
    expect(added.some((l) => l.includes(address)), added.join('\n')).toBe(true);
});

test('T-16b-g switch off before · dev: switch off, switchable on by hand; event: back to off (its value before dev); changes logged as booth-mode (FR-16b.13)', async ({ operator }) => {
    await openPrinterPage(operator);
    await setMailAlerts(operator, true);
    expect((await setMode('dev', true)).app.exit).toBe(0);
    await expect(bp(operator, 'mail-alerts')).toHaveText('E-Mail bei Druckerproblemen: aus', { timeout: T_UI + 1_000 });
    await setMailAlerts(operator, true);
    expect((await boothPrint.state()).mail?.on).toBe(true);
    expect((await setMode('event', true)).app.exit).toBe(0);
    await expect(bp(operator, 'mail-alerts')).toHaveText('E-Mail bei Druckerproblemen: an', { timeout: T_UI + 1_000 });

    // Second round, from off: dev keeps it off, event gives off back.
    await setMailAlerts(operator, false);
    expect((await setMode('dev', true)).app.exit).toBe(0);
    await setMailAlerts(operator, true);
    expect((await setMode('event', true)).app.exit).toBe(0);
    expect((await boothPrint.state()).mail?.on).toBe(false);
    const changes = (await boothPrint.log()).filter((e) => e.event === 'mail-alerts' && String(e.browser) === 'booth-mode');
    expect(changes.length, 'changes by booth-mode logged').toBeGreaterThanOrEqual(3);
    await setMailAlerts(operator, true);
});
