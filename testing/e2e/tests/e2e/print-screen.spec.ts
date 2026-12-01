// Guest print screen end to end (FSD §7, FR-6.17): what the guest sees and
// for how long, reloads and browser restarts. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import {
    openBooth, printFromResult, printScreen, recordPrintScreen, stage, takePhoto, withMaxMulti,
} from '../../lib/booth';

const T_UI = 2_000;
const T_TAKE_HINT = 3_000;
const T_BUSY_NOTICE = 3_000;
const POLL = 500; // the print screen's poll interval

const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const REAL_TIME = 'id: normal-real-time\nprinter: {tray: ok, ink: ok}\nclock: {scale: 1}\n';

/** Press Drucken on the result screen and choose `copies` in upstream's dialog. */
async function printCopies(booth: Page, copies: number) {
    await stage(booth, 'result').locator('[data-command="printbtn"]').click();
    const dialog = booth.locator('dialog.dialog');
    await expect(dialog).toBeVisible();
    await dialog.locator('.form-input-copies').fill(String(copies));
    const answer = booth.waitForResponse((r) => r.url().includes('/api/print.php'));
    await dialog.locator('.dialog-buttonbar button').first().click();
    expect((await (await answer).json()).status).toBe('ok');
}

test('T-7-f single print: "Fertig – bitte Foto entnehmen" for T_take_hint, then the start screen (FR-7.18)', async ({ booth }) => {
    await sim.scenario('normal');
    await openBooth(booth);
    await takePhoto(booth);
    const log = await recordPrintScreen(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => s.request?.phase === 'finished', 'request finished');
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: T_UI });
    const i = log.findIndex((e) => e.text === 'Fertig – bitte Foto entnehmen');
    expect(i, '"Fertig" shown').toBeGreaterThanOrEqual(0);
    const next = log[i + 1];
    expect(next.text, 'closed after "Fertig"').toBe('');
    const shownFor = next.t - log[i].t;
    expect(shownFor).toBeGreaterThanOrEqual(T_TAKE_HINT - POLL);
    expect(shownFor).toBeLessThanOrEqual(T_TAKE_HINT + T_UI);
});

test('T-7-g 2 copies: "Kopie 1 von 2 fertig – bitte Foto entnehmen" for T_take_hint, then copy 2 sent without waiting for the photo (FR-7.19)', async ({ booth, admin }) => {
    test.setTimeout(150_000);
    await sim.scenario('normal');
    await withMaxMulti(admin, 2, async () => {
        await openBooth(booth);
        await takePhoto(booth);
        const log = await recordPrintScreen(booth);
        await printCopies(booth, 2);
        let copy1Done = 0;
        let copy2Sent = 0;
        await boothPrint.waitFor((s) => {
            const c = s.request?.copies ?? [];
            if (!copy1Done && c[0]?.stage === 'DONE') copy1Done = c[0].stage_since * 1000;
            if (!copy2Sent && c.length === 2) copy2Sent = Date.now();
            return s.request?.phase === 'finished';
        }, 'both copies', 90_000);
        const i = log.findIndex((e) => e.text === 'Kopie 1 von 2 fertig – bitte Foto entnehmen');
        expect(i, 'between-copies hint shown').toBeGreaterThanOrEqual(0);
        const shownFor = log[i + 1].t - log[i].t;
        expect(shownFor).toBeGreaterThanOrEqual(T_TAKE_HINT - POLL);
        expect(shownFor).toBeLessThanOrEqual(T_TAKE_HINT + T_UI);
        expect(log[i + 1].text, 'copy 2 follows on the same screen').not.toBe('');
        // Nobody took the photo out (the simulator has no take-out sensor): copy 2 went anyway.
        expect(copy2Sent - copy1Done).toBeLessThanOrEqual(T_TAKE_HINT + T_UI);
        expect((await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 2, 'two photos')).received).toHaveLength(2);
    });
});

test('T-6-g busy: a print press is answered with the busy notice within T_ui, gone after T_busy_notice (FR-6.17)', async ({ booth, stale }) => {
    await sim.scenario('empty-tray');
    await openBooth(booth);
    await takePhoto(booth);
    // The stale page has not polled since the booth became busy (its state
    // requests are held), so its print button is still active: the race a
    // guest can hit between two polls.
    await stale.goto('/gallery/');
    await stale.locator('[data-pswp-width], .gallery__img, .gallery-list a').first().click();
    await expect(stale.locator('.pswp__button--print').first()).toBeVisible();
    await stale.route('**/api/booth/state.php*', () => undefined);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const overlay = stale.locator('.overlay');
    const answer = stale.waitForResponse((r) => r.url().includes('/api/print.php'));
    const pressed = Date.now();
    await stale.locator('.pswp__button--print').first().click();
    expect((await (await answer).json()).busy).toBe(true);
    await expect(overlay).toHaveText('Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist', { timeout: T_UI });
    const appeared = Date.now();
    expect(appeared - pressed).toBeLessThanOrEqual(T_UI);
    await expect(overlay).toBeHidden({ timeout: T_BUSY_NOTICE + T_UI });
    const gone = Date.now() - appeared;
    expect(gone).toBeGreaterThanOrEqual(T_BUSY_NOTICE - T_UI);
    expect(gone).toBeLessThanOrEqual(T_BUSY_NOTICE + T_UI);
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-7-s 2 copies, copy 1 in LAYER_3: after a reload and after a browser restart the print screen is back with its stage (FR-7.12)', async ({ booth, admin, browser }) => {
    test.setTimeout(180_000);
    await sim.scenarioText(REAL_TIME);
    await boothPrint.timeScale(1);
    await withMaxMulti(admin, 2, async () => {
        await openBooth(booth);
        await takePhoto(booth);
        await printCopies(booth, 2);
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_3', 'copy 1 in LAYER_3', 90_000);
        const check = async (page: Page) => {
            const loaded = Date.now();
            await expect(printScreen(page).locator('[data-bp="text"]')).toHaveText('Cyan wird gedruckt (3/4)', { timeout: T_UI });
            expect(Date.now() - loaded).toBeLessThanOrEqual(T_UI);
            await expect(printScreen(page).locator('[data-bp="copies"]')).toHaveText('Kopie 1 von 2');
            await expect(stage(page, 'result')).not.toHaveClass(/stage--active/);
        };
        await booth.reload({ waitUntil: 'domcontentloaded' });
        await check(booth);
        // Browser restart: a new browser context, the kiosk opens the booth page again.
        const ctx = await browser.newContext({ viewport: { width: 1920, height: 1200 }, hasTouch: true, locale: 'de-DE' });
        try {
            const again = await ctx.newPage();
            await again.goto('/', { waitUntil: 'domcontentloaded' });
            await check(again);
        } finally {
            await ctx.close();
        }
        const s = await boothPrint.state();
        expect(copyOf(s)?.k, 'no copy sent again').toBe(1);
        expect((await sim.state()).received).toHaveLength(1);
    });
});

test('T-7-t ERROR No Paper (03): after a reload the guest text is back, still no way out (FR-7.12, FR-7.14)', async ({ booth }) => {
    await sim.scenario('tray-missing');
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await booth.reload({ waitUntil: 'domcontentloaded' });
    const screen = printScreen(booth);
    await expect(screen.locator('[data-bp="text"]')).toHaveText('Papierkassette fehlt', { timeout: T_UI });
    // FR-7.26: the staff hint is on the printer page only.
    await expect(screen).not.toContainText('Papierkassette einsetzen');
    await booth.mouse.click(960, 600);
    await booth.keyboard.press('Escape');
    await booth.waitForTimeout(1_000);
    await expect(screen).toBeVisible();
    // The page underneath starts on its start screen; the print screen covers all of it.
    expect(await screen.boundingBox()).toEqual({ x: 0, y: 0, width: 1920, height: 1200 });
    expect(await booth.evaluate('document.elementFromPoint(960, 600).closest("#booth-print-screen") !== null')).toBe(true);
});
