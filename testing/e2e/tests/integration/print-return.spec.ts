// The photo view after a finished print (FSD §7, FR-7.30, FR-7.31, FR-7.22 v0.60) against
// booth-printd, real CUPS and the simulated SELPHY. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { printFromResult, printScreen, stage } from '../../lib/booth';
import {
    VIEW_DEFAULTS, countRequests, expectAdminLabels, openGalleryViewer, photoView, resultButton, withAdmin,
} from '../../lib/photo-mail';

const T_UI = 2_000;
const SLACK = 300;
const finished = (s: BoothState) => s.request?.phase === 'finished';

test.describe.configure({ mode: 'serial' });

/** Print the photo from its photo view and wait until the print screen has closed. */
async function printAndClose(booth: Page): Promise<number> {
    expect((await printFromResult(booth)).body.status).toBe('ok');
    await boothPrint.waitFor(finished, 'request finished', 90_000);
    await expect(printScreen(booth)).toBeHidden({ timeout: 10_000 });
    return Date.now();
}

test('T-7-ag print.back_to_photo on · print from the photo view, "Fertig" closes → that photo view within T_ui; start screen time_to_live after the return (FR-7.30)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await withAdmin(admin, { 'print[back_to_photo]': true, 'picture[time_to_live]': 12 }, { ...VIEW_DEFAULTS, 'picture[time_to_live]': 90 }, async () => {
        await sim.scenario('normal');
        const name = await photoView(booth);
        const log: { t: number; start: boolean; result: boolean; screen: boolean }[] = [];
        const timer = setInterval(() => {
            booth
                .evaluate(() => ({
                    start: Boolean(document.querySelector('.stage[data-stage="start"].stage--active')),
                    result: Boolean(document.querySelector('.stage[data-stage="result"].stage--active')),
                    screen: Boolean(document.querySelector('#booth-print-screen:not([hidden])')),
                }))
                .then((x) => log.push({ t: Date.now(), ...x }))
                .catch(() => {});
        }, 100);
        try {
            const s = await (async () => {
                expect((await printFromResult(booth)).body.status).toBe('ok');
                return boothPrint.waitFor((x) => x.request?.phase === 'finishing', '"Fertig"', 90_000);
            })();
            const closesAt = s.request!.finished_at! * 1000 + 3_000;
            await expect(printScreen(booth)).toBeHidden({ timeout: 10_000 });
            await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
            const returnedAt = Date.now();
            expect(returnedAt - closesAt, 'photo view within T_ui of the close').toBeLessThanOrEqual(T_UI + SLACK);
            expect(await booth.evaluate('photoBooth.filename')).toBe(name);
            expect(log.some((e) => e.start), 'no start screen in between').toBe(false);
            await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 20_000 });
            const after = Date.now() - returnedAt;
            expect(after, 'timeout counted from the return').toBeGreaterThanOrEqual(10_000);
            expect(after).toBeLessThanOrEqual(14_000);
        } finally {
            clearInterval(timer);
        }
    });
});

test('T-7-ah print.back_to_photo on · a gallery print, and a print with a reload → the start screen within T_ui of the close (FR-7.30)', async ({ booth, admin }) => {
    test.setTimeout(240_000);
    await withAdmin(admin, { 'print[back_to_photo]': true }, VIEW_DEFAULTS, async () => {
        await sim.scenario('normal');
        await photoView(booth);
        await openGalleryViewer(booth);
        const answer = booth.waitForResponse((r) => r.url().includes('/api/print.php'));
        await booth.locator('.pswp__button--print').first().click();
        expect((await (await answer).json()).status).toBe('ok');
        await boothPrint.waitFor(finished, 'gallery print finished', 90_000);
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 5_000 + T_UI });
        await expect(booth.locator('.stage--active[data-stage="result"]')).toHaveCount(0);

        await photoView(booth);
        expect((await printFromResult(booth)).body.status).toBe('ok');
        await boothPrint.waitFor((s) => ['FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3'].includes(s.request?.copies.at(-1)?.stage ?? ''), 'printing', 60_000);
        await booth.reload();
        await expect(printScreen(booth)).toBeVisible({ timeout: T_UI + 3_000 });
        await boothPrint.waitFor(finished, 'print finished after the reload', 90_000);
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 5_000 + T_UI });
        await expect(booth.locator('.stage--active[data-stage="result"]')).toHaveCount(0);
    });
});

test('T-7-ai fresh config · admin print section: "Nach dem Druck zur Fotoansicht zurückkehren" off, "Drucken-Knopf nach dem Druck ausblenden" on (FR-7.30, FR-7.31)', async ({ admin }) => {
    await admin.goto('/admin/');
    const back = admin.locator('input[type="checkbox"][name="print[back_to_photo]"]');
    const hide = admin.locator('input[type="checkbox"][name="print[hide_button_after]"]');
    await expect(back).toBeAttached();
    await expect(hide).toBeAttached();
    expect(await back.isChecked()).toBe(false);
    expect(await hide.isChecked()).toBe(true);
    await expectAdminLabels(admin, {
        'print:print_back_to_photo': 'Nach dem Druck zur Fotoansicht zurückkehren',
        'print:print_hide_button_after': 'Drucken-Knopf nach dem Druck ausblenden',
    });
});

test('T-7-aj back on, hide default · back on the photo view: no print button, the print key prints nothing; a new photo has its print button (FR-7.31)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await withAdmin(admin, { 'print[back_to_photo]': true, 'print[key]': 80 }, { ...VIEW_DEFAULTS, 'print[key]': '' }, async () => {
        await sim.scenario('normal');
        await photoView(booth);
        await printAndClose(booth);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: T_UI });
        await expect(resultButton(booth, 'printbtn')).toBeHidden();
        const prints = countRequests(booth, '/api/print.php');
        await booth.keyboard.press('p');
        await booth.waitForTimeout(1_500);
        expect(prints.n, 'no print request from the key').toBe(0);
        await expect(printScreen(booth)).toBeHidden();
        await resultButton(booth, 'newpic').click();
        await expect(resultButton(booth, 'printbtn')).toBeVisible({ timeout: 60_000 });
        expect((await sim.state()).received).toHaveLength(1);
    });
});

test('T-7-ak back on, hide off · back on the photo view: its print button shown and a second print accepted (FR-7.31)', async ({ booth, admin }) => {
    test.setTimeout(240_000);
    await withAdmin(admin, { 'print[back_to_photo]': true, 'print[hide_button_after]': false }, VIEW_DEFAULTS, async () => {
        await sim.scenario('normal');
        await photoView(booth);
        await printAndClose(booth);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: T_UI });
        await expect(resultButton(booth, 'printbtn')).toBeVisible();
        await expect(resultButton(booth, 'printbtn')).not.toHaveClass(/booth-print-disabled/, { timeout: T_UI });
        expect((await printFromResult(booth)).body.status).toBe('ok');
        await boothPrint.waitFor(finished, 'second print finished', 90_000);
        expect((await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 2, 'two photos')).received).toHaveLength(2);
    });
});

test('T-7-al back on · back on the photo view, then a reload and browser back → the start screen (FR-7.22)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await withAdmin(admin, { 'print[back_to_photo]': true }, VIEW_DEFAULTS, async () => {
        await sim.scenario('normal');
        await photoView(booth);
        await printAndClose(booth);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: T_UI });
        const activeResult = booth.locator('.stage--active[data-stage="result"]');
        await booth.reload();
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
        await expect(activeResult).toHaveCount(0);
        await booth.goBack().catch(() => null);
        await booth.waitForLoadState();
        await booth.waitForTimeout(1_000);
        await expect(activeResult).toHaveCount(0);
    });
});

