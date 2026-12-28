// Standalone mode: printer problems resolved at the booth screen with a PIN (FSD §12d). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { adminSet, login, openBooth, printFromResult, takePhoto, withLogin } from '../../lib/booth';
import { bp, choice, openPrinterPage, openTab, setAutoResume } from '../../lib/printer-page';
import { T_UI, panelState, testOp, toggle } from '../../lib/panel';
import { PIN, T_PIN_LOCK, T_STAFF_IDLE, bs, decide, enterPin, openStaff, personal, staff, standaloneOn } from '../../lib/staff';

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;

/** A guest's print hits the empty tray; nothing decides by itself. */
async function emptyTray(booth: Page, operator: Page) {
    await openPrinterPage(operator, 'uebersicht');
    await setAutoResume(operator, false);
    await sim.scenario('empty-tray');
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
}

test('T-12d-a standalone off, then on, then the service restarted · empty tray → no "Personal"; then button and number pad; still on (FR-12d.1, FR-12d.2)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    await adminSet(admin, { 'login[staff_pin]': PIN });
    await emptyTray(booth, operator);
    await sleep(1_500);
    await expect(personal(booth), 'off by default').toBeHidden();
    await toggle(operator, 'booth.standalone').click();
    await expect(personal(booth)).toBeVisible({ timeout: T_UI });
    await boothPrint.restart();
    await booth.goto('/');
    await expect(personal(booth), 'on after a restart').toBeVisible({ timeout: 10_000 });
    await personal(booth).click();
    await expect(bs(booth, 'digit-1')).toBeVisible();
    await bs(booth, 'cancel').click();
    await expect(staff(booth)).toBeHidden();
    await choice(operator, 'foto-da').click();
    await bp(operator, 'confirm-yes').click();
    await expect(personal(booth), 'no problem, no button').toBeHidden({ timeout: 5_000 });
});

test('T-12d-b no PIN · switch on → refused with the reason; PIN set → only a hash, only in the config file (FR-12d.3)', async ({ booth, operator, admin }) => {
    test.setTimeout(90_000);
    // A PIN of an earlier test stays in the configuration: an empty entry keeps it.
    await testOp('staff-pin-remove');
    await openPrinterPage(operator, 'uebersicht');
    await toggle(operator, 'booth.standalone').click();
    await expect(bp(operator, 'standalone-note')).toHaveText('Erst im Admin-Panel unter Login die Personal-PIN setzen (6 Ziffern)', { timeout: T_UI });
    await expect(toggle(operator, 'booth.standalone')).toHaveAttribute('aria-checked', 'false');

    await admin.goto('/admin/');
    await admin.locator('[name="login[staff_pin]"]').evaluate((el: HTMLInputElement) => (el.value = '1234'));
    await admin.locator('#save-admin-btn').evaluate((el: HTMLElement) => el.click());
    await expect(admin.locator('.booth-staff-pin')).toHaveText(/genau 6 Ziffern|exactly 6 digits/);

    await standaloneOn(admin, operator);
    await expect(bp(operator, 'standalone-note')).toBeHidden();
    await openBooth(booth);
    const hash = /\$2[aby]\$|\$argon2/;
    for (const url of ['/', '/admin/', '/printer/', '/quick-settings/', '/login/', '/gallery/', '/api/settings.php', '/api/booth/state.php']) {
        const text = await (await admin.request.get(url)).text();
        expect(text.includes(PIN), url + ': the PIN').toBe(false);
        expect(text, url + ': its hash').not.toMatch(hash);
    }
});

test('T-12d-c PIN entered → only the problem\'s functions; the same browser gets the login page for panel and admin, and the key opens nothing else (FR-12d.4)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    await standaloneOn(admin, operator);
    // Before the login: the test runner has no session and reads the state only without it.
    await emptyTray(booth, operator);
    await withLogin(admin, async () => {
        await login(operator);
        await openStaff(booth);
        await expect(bs(booth, 'problem')).toHaveText(/Papier/);
        await expect(bs(booth, 'hint')).toHaveText(/ hier /);
        await expect(bs(booth, 'hint')).not.toHaveText(/Handy/);
        const names = await staff(booth).locator('button').evaluateAll((b) => b.map((x) => (x as HTMLElement).dataset.bs));
        expect(names.sort()).toEqual(['close', 'foto-da', 'foto-fehlt', 'paper', 'prints']);
        const answers = (await booth.evaluate(`Promise.all(['panel.php', 'action.php', 'check.php', 'supplies.php', 'decide.php'].map((f) =>
            fetch('/api/booth/' + f, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ op: 'pause', csrf: csrf.token }) }).then((r) => r.status)))`)) as number[];
        expect(answers).toEqual([403, 403, 403, 403, 403]);
        const other = await booth.context().newPage();
        for (const url of ['/printer/', '/quick-settings/', '/admin/']) {
            await other.goto(url);
            await expect(other, url).toHaveURL(/\/login\/?/);
        }
        await other.close();
        await openPrinterPage(operator);
        await choice(operator, 'foto-da').click();
        await bp(operator, 'confirm-yes').click();
    });
});

test('T-12d-e 5 wrong PINs, reload, the right PIN → refused with the waiting time; accepted after T_pin_lock (FR-12d.6)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    await standaloneOn(admin, operator);
    await emptyTray(booth, operator);
    await personal(booth).click();
    for (let i = 0; i < 4; i++) {
        await enterPin(booth, '11111' + i);
        await expect(bs(booth, 'message')).toHaveText('Falsche PIN');
        await expect(bs(booth, 'digit-1')).toBeEnabled();
    }
    await enterPin(booth, '222222');
    await expect(bs(booth, 'message')).toHaveText('Gesperrt – noch 5 min');
    await booth.goto('/');
    await personal(booth).click();
    await enterPin(booth, PIN);
    await expect(bs(booth, 'message')).toHaveText('Gesperrt – noch 5 min');
    await expect(bs(booth, 'problem')).toHaveCount(0);
    await testOp('staff-age', { s: String(T_PIN_LOCK) });
    await enterPin(booth, PIN);
    await expect(bs(booth, 'problem')).toBeVisible();
});

test('T-12d-f number pad open; staff view open · no input → each closed after T_staff_idle, the problem unchanged (FR-12d.7)', async ({ booth, operator, admin }) => {
    test.setTimeout(150_000);
    await standaloneOn(admin, operator);
    await booth.clock.install();
    await emptyTray(booth, operator);
    await personal(booth).click();
    await booth.clock.fastForward((T_STAFF_IDLE - 10) * 1000);
    await expect(bs(booth, 'digit-1'), 'still open before').toBeVisible();
    await booth.clock.fastForward(12_000);
    await expect(staff(booth)).toBeHidden({ timeout: 5_000 });

    await openStaff(booth);
    await booth.clock.fastForward((T_STAFF_IDLE + 2) * 1000);
    await expect(staff(booth)).toBeHidden({ timeout: 5_000 });
    // The server closes it too, whatever the page does.
    await openStaff(booth);
    await testOp('staff-age', { s: String(T_STAFF_IDLE + 1) });
    await expect(staff(booth)).toBeHidden({ timeout: 5_000 });
    expect(copyOf(await boothPrint.state())?.stage).toBe('ERROR');
    expect(copyOf(await boothPrint.state())?.decision ?? null).toBeNull();
    await expect(personal(booth)).toBeVisible();
});

test('T-12d-g, T-12d-h staff view and phone open, one wrong PIN before · decided on both → the first applied, both show it; entries logged with "Booth-Bildschirm", no digits (FR-12d.8, FR-12d.9)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    await standaloneOn(admin, operator);
    await emptyTray(booth, operator);
    await personal(booth).click();
    await enterPin(booth, '135790');
    await expect(bs(booth, 'message')).toHaveText('Falsche PIN');
    await enterPin(booth, PIN);
    await expect(bs(booth, 'problem')).toBeVisible();
    await openTab(operator, 'drucker');
    await choice(operator, 'foto-da').click();
    await expect(bp(operator, 'confirm')).toBeVisible();
    // The alarm for the waiting copy is logged too (FR-12c.26), at any point in between.
    const entries = async () => ((await panelState(operator)).log as Record<string, unknown>[]).filter((e) => e.what !== 'alarm');
    const before = (await entries()).length;
    await decide(booth, 'foto-da');
    const s = await boothPrint.waitFor((x) => (copyOf(x)?.decision ?? null) !== null || x.request === null || x.request.phase === 'finished', 'decided');
    expect(s).toBeTruthy();
    await expect(staff(booth)).toBeHidden({ timeout: 5_000 });
    // The phone's own answer comes too late and changes nothing.
    await operator.evaluate(`boothPrinter.post('decide.php', { decision: 'foto-fehlt', copy: 1, via: 'power-cycle' })`);
    await sleep(2_000);
    const decisions = (await boothPrint.log()).filter((e) => e.event === 'decision' || e.event === 'decided');
    const log = await entries();
    expect(log.length).toBe(before + 1);
    expect(log.slice(0, 3).map((e) => [e.what, e.browser])).toEqual([
        ['staff-decision', 'Booth-Bildschirm'],
        ['staff-pin-ok', 'Booth-Bildschirm'],
        ['staff-pin-wrong', 'Booth-Bildschirm'],
    ]);
    expect((await sim.state()).outputs.length, 'no second print').toBeLessThanOrEqual(1);
    const all = JSON.stringify([log, decisions, await boothPrint.log()]);
    for (const digits of [PIN, '135790']) expect(all.includes(digits), 'digits in a log').toBe(false);
    await openTab(operator, 'system');
    await expect(bp(operator, 'log')).toContainText('Entschieden: Foto ist da · Booth-Bildschirm');
});

test('T-12d-a queue stopped with no copy waiting → "Personal" on the start screen; PIN, "Warteschlange freigeben" → released (FR-12d.2)', async ({ booth, operator, admin }) => {
    test.setTimeout(90_000);
    await standaloneOn(admin, operator);
    await openBooth(booth);
    await sim.scenario('empty-tray');
    await sim.lp();
    await boothPrint.waitFor((s) => s.cups.queue_stopped && s.request === null, 'queue stopped by a printer error');
    await openStaff(booth);
    await expect(bs(booth, 'problem')).toHaveText('Druckwarteschlange angehalten');
    await sim.scenario('normal');
    await bs(booth, 'release').click();
    await bs(booth, 'yes').click();
    await boothPrint.waitFor((s) => !s.cups.queue_stopped, 'released');
    await expect(staff(booth)).toBeHidden({ timeout: 5_000 });
    await expect(personal(booth)).toBeHidden();
});

test('T-12d-i other theme colours set in the admin panel · number pad and staff view → "Personal" and actions in the primary, "Abbrechen" and "Schließen" in the secondary, text in the button text colour (FR-12d.10)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    const names = ['colors[primary]', 'colors[secondary]', 'fonts[button_font_color]'];
    await admin.goto('/admin/');
    const before: Record<string, string> = {};
    for (const n of names) before[n] = await admin.locator(`[name="${n}"]`).inputValue();
    const colour = (page: Page, selector: string, prop: string) => page.locator(selector).evaluate((el, p) => getComputedStyle(el).getPropertyValue(p), prop);
    try {
        await adminSet(admin, { 'colors[primary]': '#7a1f5c', 'colors[secondary]': '#2f5d50', 'fonts[button_font_color]': '#fff4e0' });
        await standaloneOn(admin, operator);
        await emptyTray(booth, operator);
        await expect(personal(booth)).toBeVisible({ timeout: 5_000 });
        const [primary, secondary, text] = ['rgb(122, 31, 92)', 'rgb(47, 93, 80)', 'rgb(255, 244, 224)'];
        expect(await colour(booth, '#booth-staff-open', 'background-color')).toBe(primary);
        await personal(booth).click();
        expect(await colour(booth, '[data-bs="digit-5"]', 'background-color')).toBe(primary);
        expect(await colour(booth, '[data-bs="digit-5"]', 'color')).toBe(text);
        expect(await colour(booth, '[data-bs="cancel"]', 'background-color')).toBe(secondary);
        await enterPin(booth, PIN);
        await expect(bs(booth, 'problem')).toBeVisible();
        for (const name of ['foto-da', 'foto-fehlt', 'paper', 'prints']) expect(await colour(booth, `[data-bs="${name}"]`, 'background-color'), name).toBe(primary);
        expect(await colour(booth, '[data-bs="close"]', 'background-color')).toBe(secondary);
        expect(await colour(booth, '[data-bs="close"]', 'color')).toBe(text);
    } finally {
        await adminSet(admin, before);
    }
});
