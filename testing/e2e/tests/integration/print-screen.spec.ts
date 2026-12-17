// Guest print screen (FSD §7) and print buttons (FR-6.8, FR-6.9, FR-6.16)
// against booth-printd, real CUPS and the simulated SELPHY. Test IDs are the
// test plan's (testing/test-plan.yaml).
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import {
    adminSet, gotoAfterPrint, openBooth, printFromResult, printScreen, recordPrintScreen, resultPhoto, stage, takePhoto, withMaxMulti,
    type ScreenEntry,
} from '../../lib/booth';

const T_UI = 2_000;
const T_TAKE_HINT = 3_000;
// Slack for the polls between an event and the screen (booth-printd 100 ms
// loop, state.php every 500 ms) is inside T_UI; this only covers test timing.
const SLACK = 300;

const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finished';
const STAGES = [
    'Druckauftrag gesendet',
    'Papier wird eingezogen',
    'Druck gestartet – Gelb wird gedruckt (1/4)',
    'Magenta wird gedruckt (2/4)',
    'Cyan wird gedruckt (3/4)',
    'Schutzschicht wird aufgetragen (4/4)',
    'Fertig – bitte Foto entnehmen',
];

/** Texts in the order shown, without repeats. */
const shown = (log: ScreenEntry[]) => log.map((e) => e.text).filter((t, i, a) => i === 0 || a[i - 1] !== t);

async function photoOnResult(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    return resultPhoto(booth);
}

async function galleryOpen(page: Page) {
    // After a print the page goes to `?refresh=1` (FR-7.15); T-7-j hit that race (2026-12-17).
    await gotoAfterPrint(page, '/gallery/');
    await page.locator('[data-pswp-width], .gallery__img, .gallery-list a').first().click();
    await expect(page.locator('.pswp__button--print').first()).toBeVisible();
}

test('T-7-a full print: every stage shown in order, screen closes after "Fertig" (FR-7.1)', async ({ booth }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    const log = await recordPrintScreen(booth);
    await printFromResult(booth);
    await boothPrint.waitFor(finished, 'request finished');
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: T_UI + SLACK });
    const texts = shown(log).filter((t) => t !== '');
    // Polled every 500 ms: SENT and FEEDING (0.1 s at SIM_TIME_SCALE 0.1) may fall between polls.
    expect(texts).toEqual(STAGES.filter((t) => texts.includes(t)));
    expect(texts).toEqual(expect.arrayContaining(STAGES.slice(2)));
    expect(texts[0]).toBe('Druckauftrag gesendet');
    // Closed only after "Fertig": the last text before closing.
    const all = shown(log);
    expect(all.at(-1)).toBe('');
    expect(all.at(-2)).toBe('Fertig – bitte Foto entnehmen');
    expect((await sim.state()).outputs).toHaveLength(1);
});

test('T-7-p a stage change reaches the screen within T_ui without a reload (FR-7.2)', async ({ booth }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    const log = await recordPrintScreen(booth);
    await printFromResult(booth);
    let since: number | null = null;
    await boothPrint.waitFor((s) => {
        const c = copyOf(s);
        if (c?.stage === 'LAYER_2') since = c.stage_since * 1000;
        return since !== null && !!c && c.stage !== 'LAYER_2';
    }, 'LAYER_2 seen and left');
    const magenta = log.find((e) => e.text === 'Magenta wird gedruckt (2/4)');
    expect(magenta, 'Magenta shown').toBeTruthy();
    expect(magenta!.t - since!).toBeLessThanOrEqual(T_UI);
    expect(new Set(log.map((e) => e.url)).size, 'no page load during the print').toBe(1);
    await boothPrint.waitFor(finished, 'request finished');
});

test('T-7-b "Druckauftrag gesendet" from the press on while the image is prepared (FR-7.21)', async ({ booth }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    await boothPrint.prepareDelay(3);
    const log = await recordPrintScreen(booth);
    const pressed = Date.now();
    await stage(booth, 'result').locator('[data-command="printbtn"]').click();
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Druckauftrag gesendet', { timeout: T_UI });
    expect(log.find((e) => e.text === 'Druckauftrag gesendet')!.t - pressed).toBeLessThanOrEqual(T_UI);
    const s = await boothPrint.waitFor((s) => !!copyOf(s)?.stage, 'SENT or later', 20_000);
    // Until SENT nothing else: no empty screen, no start screen.
    const sentAt = (copyOf(s)!.stage === 'SENT' ? copyOf(s)!.stage_since : s.request!.created_at) * 1000;
    expect(Date.now() - pressed, 'the delay happened').toBeGreaterThan(2_500);
    const before = log.filter((e) => e.t >= pressed && e.t < sentAt);
    expect(before.map((e) => e.text)).toEqual(['Druckauftrag gesendet']);
    await boothPrint.waitFor(finished, 'request finished');
});

test('T-7-c no way out of the print screen during ERROR: taps, swipes, keys and a photo trigger do nothing (FR-7.14)', async ({ booth }) => {
    await sim.scenario('empty-tray');
    await photoOnResult(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const screen = printScreen(booth);
    await expect(screen).toBeVisible();
    await expect(screen.locator('[data-bp="text"]')).toHaveText('Papier leer oder Papiereinzug gestört', { timeout: T_UI });
    const vp = booth.viewportSize()!;
    for (const [x, y] of [[10, 10], [vp.width / 2, vp.height / 2], [vp.width - 10, vp.height - 10], [vp.width - 10, 10], [10, vp.height - 10]]) {
        await booth.mouse.click(x, y);
        await booth.touchscreen.tap(x, y);
    }
    await booth.mouse.move(100, vp.height / 2);
    await booth.mouse.down();
    await booth.mouse.move(vp.width - 100, vp.height / 2, { steps: 10 });
    await booth.mouse.up();
    for (const key of ['Escape', 'Enter', 'Space', 'Backspace', 'ArrowLeft', 'p', 'c', 'F5']) {
        await booth.keyboard.press(key);
    }
    // Upstream's own trigger (remote buzzer, keys in core.js) goes through thrill.
    await booth.evaluate('photoBooth.thrill("photo")');
    await booth.waitForTimeout(3_000);
    await expect(screen).toBeVisible();
    for (const name of ['start', 'loader'] as const) {
        await expect(stage(booth, name)).not.toHaveClass(/stage--active/);
    }
    expect((await sim.state()).received).toHaveLength(1);
});

// Acceptance A-1 (2026-11-29, F-A1-1): with picture.time_to_live 60 s on the
// laptop, upstream reloaded the page in the last layer of a ~67 s print.
test('T-7-w upstream\'s result timeout (picture.time_to_live) does not reload the page under the open print screen (FR-7.23, FR-7.14)', async ({ booth, admin }) => {
    test.setTimeout(120_000);
    const TTL_S = 12;
    await adminSet(admin, { 'picture[time_to_live]': TTL_S });
    try {
        await sim.scenario('empty-tray');
        await photoOnResult(booth);
        const resultAt = Date.now();
        await printFromResult(booth);
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
        await expect(printScreen(booth)).toBeVisible();
        // A reload would drop this marker and navigate the page.
        await booth.evaluate('window.__noReload = true');
        let navigations = 0;
        const count = (f: { parentFrame(): unknown }) => { if (!f.parentFrame()) navigations++; };
        booth.on('framenavigated', count);
        await booth.waitForTimeout(Math.max(0, resultAt + (TTL_S + 5) * 1000 - Date.now()));
        booth.off('framenavigated', count);
        expect(navigations, 'no page load while the print screen is open').toBe(0);
        expect(await booth.evaluate('window.__noReload === true')).toBe(true);
        await expect(printScreen(booth)).toBeVisible();
        expect(await booth.evaluate('boothPrint.reloadHeld')).toBe(true);
    } finally {
        await adminSet(admin, { 'picture[time_to_live]': 90 });
    }
});

// Acceptance A-1 (2026-11-29, F-A1-5): upstream reads the settings once per page
// load; a booth page kept offering no copies after max_multi was raised.
test('T-7-x settings saved in the admin panel reach the open booth page by a reload on the idle start screen, not during the result view (FR-7.24)', async ({ booth, admin }) => {
    test.setTimeout(120_000);
    let navigations = 0;
    const count = (f: { parentFrame(): unknown }) => { if (!f.parentFrame()) navigations++; };
    try {
        // Result view: no reload while it shows.
        await photoOnResult(booth);
        booth.on('framenavigated', count);
        await adminSet(admin, { 'print[max_multi]': 2 });
        await booth.waitForTimeout(T_UI + 1_500);
        expect(navigations, 'no reload during the result view').toBe(0);
        expect(await booth.evaluate('boothPrint.configChanged')).toBe(true);
        booth.off('framenavigated', count);
        // Start screen: the page reloads by itself and has the new setting.
        await openBooth(booth);
        expect(await booth.evaluate('boothPrint.configChanged')).toBe(false);
        navigations = 0;
        booth.on('framenavigated', count);
        await adminSet(admin, { 'print[max_multi]': 3 });
        const saved = Date.now();
        await expect.poll(() => navigations, { timeout: T_UI + 2_000 }).toBeGreaterThan(0);
        expect(Date.now() - saved, 'reloaded within T_ui + one poll').toBeLessThanOrEqual(T_UI + 1_000);
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
        expect(await booth.evaluate('typeof config !== "undefined" ? config.print.max_multi : null')).toBe(3);
    } finally {
        booth.off('framenavigated', count);
        await adminSet(admin, { 'print[max_multi]': 1 });
    }
});

test('T-7-d the start screen within T_ui of the "Fertig" screen closing (FR-7.15)', async ({ booth }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    await printFromResult(booth);
    const s = await boothPrint.waitFor((s) => s.request?.phase === 'finishing', '"Fertig"');
    const closesAt = s.request!.finished_at! * 1000 + T_TAKE_HINT;
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: T_TAKE_HINT + T_UI + 1_000 });
    expect(Date.now() - closesAt).toBeLessThanOrEqual(T_UI + SLACK);
    await expect(printScreen(booth)).toBeHidden();
});

test('T-7-e after the print screen closed, browser back and a reload show the start screen, not the result (FR-7.22)', async ({ booth }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    await printFromResult(booth);
    await boothPrint.waitFor(finished, 'request finished');
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: T_UI + SLACK });
    const activeResult = booth.locator('.stage--active[data-stage="result"]');
    await booth.reload();
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
    await expect(activeResult).toHaveCount(0);
    // location.replace() kept the result view out of the history: back leaves
    // the booth page (here to the test browser's blank page), never to the result.
    await booth.goBack().catch(() => null);
    await booth.waitForLoadState();
    await booth.waitForTimeout(1_000);
    await expect(activeResult).toHaveCount(0);
    if (booth.url().startsWith(String(test.info().project.use.baseURL))) {
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
    }
    await booth.goto('/');
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
    await expect(printScreen(booth)).toBeHidden();
});

test('T-7-h print.max_multi 3: choose 2 copies in the dialog, 2 copies printed in sequence (FR-7.16)', async ({ booth, admin }) => {
    test.setTimeout(150_000);
    await sim.scenario('normal');
    await withMaxMulti(admin, 3, async () => {
        await photoOnResult(booth);
        await stage(booth, 'result').locator('[data-command="printbtn"]').click();
        const dialog = booth.locator('dialog.dialog');
        await expect(dialog).toBeVisible();
        const plus = dialog.locator('.buttonbar--print-copies button').last();
        for (let i = 0; i < 5; i++) await plus.click();
        await expect(dialog.locator('.form-input-copies'), 'at most print.max_multi').toHaveValue('3');
        await dialog.locator('.buttonbar--print-copies button').first().click();
        await expect(dialog.locator('.form-input-copies')).toHaveValue('2');
        const answer = booth.waitForResponse((r) => r.url().includes('/api/print.php'));
        await dialog.locator('.dialog-buttonbar button').first().click();
        expect((await (await answer).json()).status).toBe('ok');
        await expect(printScreen(booth).locator('[data-bp="copies"]')).toHaveText(/Kopie [12] von 2/);
        const s = await boothPrint.waitFor(finished, 'both copies', 90_000);
        expect(s.request!.copies.map((c) => c.stage)).toEqual(['DONE', 'DONE']);
        expect((await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 2, 'two photos')).received).toHaveLength(2);
    });
});

test('T-7-i copies dialog, Abbrechen: no print request (FR-7.16)', async ({ booth, admin }) => {
    await sim.scenario('normal');
    await withMaxMulti(admin, 3, async () => {
        await photoOnResult(booth);
        let requests = 0;
        booth.on('request', (r) => { if (r.url().includes('/api/print.php')) requests++; });
        await stage(booth, 'result').locator('[data-command="printbtn"]').click();
        const dialog = booth.locator('dialog.dialog');
        await expect(dialog).toBeVisible();
        await dialog.locator('.dialog-buttonbar button').last().click();
        await expect(dialog).toBeHidden();
        await booth.waitForTimeout(1_500);
        expect(requests).toBe(0);
        await expect(printScreen(booth)).toBeHidden();
        expect((await boothPrint.state()).request).toBeNull();
        expect((await sim.state()).received).toHaveLength(0);
    });
});

test('T-7-j a photo printed before is printed again from the gallery (FR-7.17)', async ({ booth }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    await printFromResult(booth);
    await boothPrint.waitFor(finished, 'first print finished');
    await galleryOpen(booth);
    const answer = booth.waitForResponse((r) => r.url().includes('/api/print.php'));
    await booth.locator('.pswp__button--print').first().click();
    expect((await (await answer).json()).status).toBe('ok');
    await expect(printScreen(booth)).toBeVisible({ timeout: T_UI });
    await boothPrint.waitFor(finished, 'reprint finished');
    expect((await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 2, 'two photos')).received).toHaveLength(2);
});

test('T-6-d, T-6-e gallery print buttons disabled within T_ui while a print runs elsewhere, enabled again after (FR-6.9, FR-6.16)', async ({ booth, stale }) => {
    await sim.scenario('normal');
    await photoOnResult(booth);
    await galleryOpen(stale);
    const button = stale.locator('.pswp__button--print').first();
    await expect(button).not.toHaveClass(/booth-print-disabled/);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
    await expect(button).toHaveClass(/booth-print-disabled/, { timeout: T_UI });
    await expect(button).toHaveAttribute('aria-disabled', 'true');
    // The gallery page showed the print screen too, so when the request is
    // finished it loads itself again (FR-7.15): the viewer is closed then.
    // Listen from now, but measure from the request's end (the print itself takes a while).
    const reloaded = stale.waitForEvent('load', { timeout: 90_000 });
    await boothPrint.waitFor(finished, 'request finished');
    const freeAt = Date.now();
    await reloaded;
    expect(Date.now() - freeAt, 'gallery reloaded after the request finished').toBeLessThanOrEqual(T_TAKE_HINT + T_UI + 5_000);
    await stale.locator('[data-pswp-width], .gallery__img, .gallery-list a').first().click();
    await expect(button).toBeVisible();
    await expect(button).not.toHaveClass(/booth-print-disabled/, { timeout: T_UI });
    expect(Date.now() - freeAt, 'enabled within T_ui of the booth becoming free (incl. reopening the viewer)').toBeLessThanOrEqual(T_UI + 1_000);
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-6-c a gallery page loaded before the print started: its print button while busy is rejected, busy notice shown (FR-6.8)', async ({ booth, stale }) => {
    await sim.scenario('empty-tray');
    await photoOnResult(booth);
    await galleryOpen(stale);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR: busy, print screen open everywhere');
    // The stale page shows the print screen too; a print request from it (e.g.
    // sent just before its screen opened) is still rejected by the server.
    await expect(printScreen(stale)).toBeVisible({ timeout: T_UI });
    const name = await resultPhoto(booth);
    const r = (await stale.evaluate(`(async () => {
        const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '1', [csrf.key]: csrf.token });
        return (await fetch('/api/print.php?' + q.toString())).json();
    })()`)) as { status: string; busy?: boolean; error?: string };
    expect(r.busy).toBe(true);
    expect(r.error).toBe('Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist');
    expect((await sim.state()).received).toHaveLength(1);
});
