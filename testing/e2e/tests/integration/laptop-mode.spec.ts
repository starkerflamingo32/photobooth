// Laptop modes as the app sees them (FSD §16b): the mode on the printer page,
// guest mail addresses masked in the log in event mode, and the mail alert
// switch in dev mode. The test hook writes the mode file as photobooth-setup's
// booth-mode does on the laptop and runs bin/booth-mode-app. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect, snap } from '../../lib/fixtures';
import { adminSet, openBooth, printFromResult, printScreen, printScreenClosed, resultPhoto, takePhoto } from '../../lib/booth';
import { boothPrint } from '../../lib/booth-print';
import { mailReady } from '../../lib/mail';
import { sim } from '../../lib/sim';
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
    await testOp('power', { clear: '1' });
    await setMode('none');
    await adminSet(admin, { 'dev[loglevel]': 0 });
});

test('T-16b-d mode file event / dev / none · printer page shows "Event-Modus" / "Dev-Modus" / nothing within T_ui (FR-16b.3)', async ({ operator }) => {
    await setMode('event');
    await openPrinterPage(operator);
    await expect(bp(operator, 'mode')).toHaveText('Event-Modus', { timeout: T_UI });
    // Quick Settings: title, uptime, mode and menu button side by side on the 360 px phone.
    const quick = await operator.context().newPage();
    await openPrinterPage(quick, 'uebersicht');
    await expect(bp(quick, 'mode')).toHaveText('Event-Modus', { timeout: T_UI });
    await expect(bp(quick, 'uptime')).toHaveText(/^an seit /);
    await snap(quick, 'quick-settings-event.png');
    expect(await quick.evaluate('document.documentElement.scrollWidth')).toBeLessThanOrEqual(360);
    expect((await quick.locator('.bp-top .bp-head').boundingBox())!.height, 'header in one row').toBeLessThanOrEqual(52);
    await quick.close();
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

test('T-16b-k booth-mode-app status after event / dev · loglevel 1 / 2, as the event self-check reads it (FR-16b.14 (g), FR-16b.12)', async () => {
    // Loglevel 1 is the default, so the config file does not hold it after event: status must
    // report the effective value (the self-check said "Nicht gesetzt: Loglevel", 2026-12-18).
    expect((await setMode('event', true)).app.exit).toBe(0);
    let r = await testOp('mode-status');
    expect(r.exit, r.out.join('\n')).toBe(0);
    expect(r.out[0]).toContain('"loglevel":1');
    expect((await setMode('dev', true)).app.exit).toBe(0);
    r = await testOp('mode-status');
    expect(r.status.loglevel).toBe(2);
    expect((await setMode('event', true)).app.exit).toBe(0);
    expect((await testOp('mode-status')).status.loglevel).toBe(1);
});

test('T-16b-g switch off before · event: on; dev: off, switchable on by hand; event: on again; changes logged as booth-mode (FR-16b.13)', async ({ operator }) => {
    // Fixed values per mode since FSD v0.90 (OD16): nothing from before a switch is kept.
    await openPrinterPage(operator);
    await setMailAlerts(operator, false);
    expect((await setMode('event', true)).app.exit).toBe(0);
    await expect(bp(operator, 'mail-alerts')).toHaveText('E-Mail bei Druckerproblemen: an', { timeout: T_UI + 1_000 });

    expect((await setMode('dev', true)).app.exit).toBe(0);
    await expect(bp(operator, 'mail-alerts')).toHaveText('E-Mail bei Druckerproblemen: aus', { timeout: T_UI + 1_000 });
    await setMailAlerts(operator, true);
    expect((await boothPrint.state()).mail?.on).toBe(true);

    // From off in dev mode too: event sets on, whatever it was.
    await setMailAlerts(operator, false);
    expect((await setMode('event', true)).app.exit).toBe(0);
    expect((await boothPrint.state()).mail?.on).toBe(true);
    // A second dev switch sets off again, also after it was switched on by hand.
    expect((await setMode('dev', true)).app.exit).toBe(0);
    expect((await boothPrint.state()).mail?.on).toBe(false);
    const changes = (await boothPrint.log()).filter((e) => e.event === 'mail-alerts' && String(e.browser) === 'booth-mode');
    expect(changes.length, 'changes by booth-mode logged').toBeGreaterThanOrEqual(4);
    await setMailAlerts(operator, true);
});

// FR-16b.17: booth-power.js polls api/booth/power.php every second; the test hook writes the
// power watch's state file as booth-power does on the laptop (FR-16b.19 is tested in photobooth-setup).
const T_POWER_SHOW = 1_000 + T_UI;
const power = (ago: number, extra: Record<string, string> = {}) => testOp('power', { ago: String(ago), ...extra });
const red = (page: Page) => page.locator('#booth-power-cut');

test('T-16b-n power cut in event mode · nothing before 2 min; red over start screen, result view and print screen; gone on mains; never on printer/admin page or in dev mode (FR-16b.17)', async ({ booth, operator, admin }) => {
    expect((await setMode('event')).mode).toBe('event');
    await openBooth(booth);
    await openPrinterPage(operator);
    await admin.goto('/admin/');

    // The cut ages in real time, so well below T_power_ignore (the 119 s / 120 s edge: PowerCutTest).
    await power(90);
    await booth.waitForTimeout(T_POWER_SHOW + 500);
    await expect(red(booth), 'a cut shorter than T_power_ignore shows nothing').toBeHidden({ timeout: 1_000 });

    await power(120, { charge: '73' });
    await expect(red(booth)).toBeVisible({ timeout: T_POWER_SHOW });
    await expect(red(booth)).toContainText('Stromausfall');
    await expect(red(booth)).toContainText('Bitte Stromversorgung wiederherstellen');
    await expect(red(booth)).toContainText('Die Fotobox schaltet sich in 13 min aus');
    await expect(red(booth)).toContainText('Akku: 73 %');
    // Kept current: later in the cut, lower charge.
    await power(900 - 45, { charge: '61' });
    await expect(red(booth)).toContainText('in weniger als 1 min', { timeout: T_POWER_SHOW });
    await expect(red(booth)).toContainText('Akku: 61 %');
    await power(30, { charge: '19' });
    await expect(red(booth)).toContainText('Akku fast leer – die Fotobox schaltet sich jetzt aus', { timeout: T_POWER_SHOW });
    // The message takes every touch: the start button underneath cannot be pressed.
    await booth.locator('[data-command="takePic"]').first().click({ force: true, timeout: 2_000 }).catch(() => undefined);
    await booth.waitForTimeout(1_500);
    await expect(booth.locator('.stage[data-stage="start"]')).toHaveClass(/stage--active/);
    // Never on the printer page or the admin pages.
    await operator.waitForTimeout(T_POWER_SHOW);
    expect(await operator.locator('#booth-power-cut').count(), 'printer page').toBe(0);
    expect(await admin.locator('#booth-power-cut').count(), 'admin page').toBe(0);
    await expect(operator.getByText('Stromausfall')).toHaveCount(0);
    await expect(admin.getByText('Stromausfall')).toHaveCount(0);

    await power(0, { mains: '1' });
    await expect(red(booth)).toBeHidden({ timeout: T_POWER_SHOW });
    await expect(booth.locator('.stage[data-stage="start"]')).toHaveClass(/stage--active/);

    // Over the result view; back to the same view after mains.
    await takePhoto(booth);
    await resultPhoto(booth);
    await power(150);
    await expect(red(booth)).toBeVisible({ timeout: T_POWER_SHOW });
    await power(0, { mains: '1' });
    await expect(red(booth)).toBeHidden({ timeout: T_POWER_SHOW });
    await expect(booth.locator('.stage[data-stage="result"]')).toHaveClass(/stage--active/);

    // Over the guest print screen during a print; the print carries on behind it.
    expect((await printFromResult(booth)).status).toBe(200);
    await expect(printScreen(booth)).toBeVisible({ timeout: T_UI });
    await power(150);
    await expect(red(booth)).toBeVisible({ timeout: T_POWER_SHOW });
    await sim.waitFor((st) => st.outputs.length >= 1, 'print out behind the message');
    await power(0, { mains: '1' });
    await expect(red(booth)).toBeHidden({ timeout: T_POWER_SHOW });
    await printScreenClosed(60_000);

    // Dev mode: nothing, also on a long cut.
    expect((await setMode('dev')).mode).toBe('dev');
    await openBooth(booth);
    await power(180);
    await booth.waitForTimeout(T_POWER_SHOW + 500);
    await expect(red(booth)).toBeHidden();
});
