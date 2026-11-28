// Printer status page end to end (FSD §12b): reached through upstream's menu
// on the phone and on the booth laptop; fits the phone. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, printScreen, stage, takePhoto } from '../../lib/booth';
import { bp, choice, openPrinterPage, setAutoResume } from '../../lib/printer-page';

const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;

/** Page width and the size of every button, link and switch (FR-12b.31, FR-12b.32). */
async function layout(page: Page) {
    return (await page.evaluate(`(() => {
        const small = [];
        for (const el of document.querySelectorAll('button, a, [role="switch"]')) {
            const r = el.getBoundingClientRect();
            if (r.width === 0 && r.height === 0) continue; // hidden
            if (r.width < 48 || r.height < 48) small.push((el.textContent || el.outerHTML).trim().slice(0, 60) + ' ' + Math.round(r.width) + 'x' + Math.round(r.height));
        }
        return { width: document.documentElement.scrollWidth, small };
    })()`)) as { width: number; small: string[] };
}

test('T-12b-ag phone: login page → menu → "Drucker" opens the printer status page, nothing installed (FR-12b.1)', async ({ operator }) => {
    await operator.goto('/login/');
    await operator.locator('a', { hasText: 'Drucker' }).click();
    await expect(operator).toHaveURL(/\/printer\/?$/);
    await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
    expect(operator.viewportSize()?.width).toBe(360);
});

test('T-12b-aj, T-12b-ak 360 px phone: no horizontal scrolling and every target at least 48×48 in idle, ERROR, confirmation and prompts (FR-12b.31, FR-12b.32)', async ({ booth, operator }) => {
    await sim.scenario('empty-tray');
    await openPrinterPage(operator);
    const check = async (what: string) => {
        const l = await layout(operator);
        expect(l.width, what + ': page width').toBeLessThanOrEqual(360);
        expect(l.small, what + ': targets under 48 px').toEqual([]);
    };
    await check('idle');
    await setAutoResume(operator, false);
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR' && s.query.last !== null, 'ERROR with a query result');
    await expect(choice(operator, 'foto-da')).toBeVisible();
    await check('ERROR with decisions');
    await choice(operator, 'foto-da').click();
    await check('confirmation');
    await bp(operator, 'confirm-no').click();
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm')).toBeVisible();
    await check('Foto fehlt prompt');
});

test('T-12b-v on the booth laptop: admin menu → "Drucker" → "Foto ist da", confirmed; queue re-enabled, guest screen continues (FR-12b.20)', async ({ booth, browser }) => {
    await sim.scenario('empty-tray');
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await expect(printScreen(booth)).toBeVisible();
    // Staff use the same laptop: a second window of the kiosk browser, same viewport.
    const ctx = await browser.newContext({ viewport: { width: 1920, height: 1200 }, hasTouch: true, locale: 'de-DE' });
    try {
        const laptop = await ctx.newPage();
        await laptop.goto('/login/');
        await laptop.locator('a', { hasText: 'Drucker' }).click();
        await setAutoResume(laptop, false);
        await choice(laptop, 'foto-da').click();
        await expect(bp(laptop, 'confirm-text')).toHaveText('Kopie 1 von 1: Foto ist da – bestätigen?');
        await bp(laptop, 'confirm-yes').click();
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
        await expect.poll(async () => (await sim.cupsStatus()).enabled, { timeout: 10_000 }).toBe(true);
    } finally {
        await ctx.close();
    }
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Fertig – bitte Foto entnehmen', { timeout: 3_000 });
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 8_000 });
});
