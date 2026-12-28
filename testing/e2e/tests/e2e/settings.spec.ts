// Threshold and mail switches on the printer page and in Quick Settings end to end (FSD FR-12b.44,
// FR-12b.45): the low warning threshold (FR-8.18–8.21) and the switches for the
// low and the last alert mail (FR-8c.25–8c.27). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState, type LogEntry } from '../../lib/booth-print';
import { openBooth, printFromResult, takePhoto } from '../../lib/booth';
import { bp, openPrinterPage, openSettings, openTab, setSupplies, type Tab } from '../../lib/printer-page';
import { mailReady, mailSink } from '../../lib/mail';
import { catalog, check, collectTexts } from '../../lib/wording';

const T_UI = 2_000;
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const finished = (s: BoothState) => s.request?.phase === 'finishing' || s.request?.phase === 'finished';
const THRESHOLD = (n: number) => `Warnung „fast leer“ ab ${n} (Papier und Farbe)`;
const INVALID = 'Ungültiger Wert – bitte 2 bis 60 eingeben';

async function print(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
}

/** Enter a threshold the way the operator does: "Ändern", type, "Speichern". */
async function enterThreshold(page: Page, typed: string) {
    await bp(page, 'threshold-change').click();
    await bp(page, 'threshold-value').fill(typed);
    await bp(page, 'threshold-save').click();
}

/** Page width and the size of every button, input, link and switch (FR-12b.31, FR-12b.32). */
async function layout(page: Page) {
    return (await page.evaluate(`(() => {
        const small = [];
        for (const el of document.querySelectorAll('button, a, input, [role="switch"]')) {
            const r = el.getBoundingClientRect();
            if (r.width === 0 && r.height === 0) continue; // hidden
            if (r.width < 48 || r.height < 48) small.push((el.textContent || el.outerHTML).trim().slice(0, 60) + ' ' + Math.round(r.width) + 'x' + Math.round(r.height));
        }
        return { width: document.documentElement.scrollWidth, small };
    })()`)) as { width: number; small: string[] };
}

test('T-12b-ax printer page loaded · tap "Einstellungen"; tap it again → threshold and both switches hidden on load, shown after the first tap, hidden after the second (FR-12b.44)', async ({ operator }) => {
    await openPrinterPage(operator);
    const toggle = bp(operator, 'settings-toggle');
    await expect(toggle).toHaveText('Einstellungen ▸');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    for (const name of ['threshold', 'threshold-change', 'mail-low', 'mail-last']) await expect(bp(operator, name)).toBeHidden();
    await toggle.click();
    await expect(toggle).toHaveText('Einstellungen ▾');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(bp(operator, 'threshold')).toHaveText(THRESHOLD(3));
    await expect(bp(operator, 'mail-low')).toHaveText('E-Mail bei fast leer: an');
    await expect(bp(operator, 'mail-last')).toHaveText('E-Mail bei letztem Blatt / Druck: an');
    await toggle.click();
    await expect(toggle).toHaveText('Einstellungen ▸');
    for (const name of ['threshold', 'threshold-change', 'mail-low', 'mail-last']) await expect(bp(operator, name)).toBeHidden();
});

test('T-12b-bg panel open · tab Drucker; tab System → threshold entry on Drucker only; both mail switches on System only (FR-12b.44)', async ({ operator }) => {
    await openPrinterPage(operator, 'drucker');
    await expect(bp(operator, 'threshold')).toHaveText(THRESHOLD(3));
    for (const name of ['threshold', 'threshold-change']) await expect(bp(operator, name)).toBeVisible();
    for (const name of ['mail-low', 'mail-last']) await expect(bp(operator, name)).toBeHidden();
    await openTab(operator, 'system');
    for (const name of ['threshold', 'threshold-change']) await expect(bp(operator, name)).toBeHidden();
    for (const name of ['mail-low', 'mail-last']) await expect(bp(operator, name)).toBeVisible();
    await expect(bp(operator, 'mail-low')).toHaveText('E-Mail bei fast leer: an');
    await expect(bp(operator, 'mail-last')).toHaveText('E-Mail bei letztem Blatt / Druck: an');
});

test('T-8-w settings open · "Ändern", enter 5, save; paper 6 · one print reaches DONE → "ab 5" shown; "Papier fast leer – noch 5 Blatt" on the page (FR-8.18)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await setSupplies(operator, 6, 40);
    await openSettings(operator);
    await expect(bp(operator, 'threshold-value')).toBeHidden();
    await bp(operator, 'threshold-change').click();
    await expect(bp(operator, 'threshold-value')).toHaveValue('3');
    await bp(operator, 'threshold-value').fill('5');
    await bp(operator, 'threshold-save').click();
    await expect(bp(operator, 'threshold-entry')).toBeHidden();
    await expect(bp(operator, 'threshold')).toHaveText(THRESHOLD(5), { timeout: T_UI });
    await boothPrint.waitFor((s) => s.supplies.low_threshold === 5, 'threshold 5 in booth-printd');
    await expect(bp(operator, 'supply-warnings')).toBeHidden();
    await print(booth);
    await boothPrint.waitFor((s) => s.supplies.paper === 5, 'paper 5');
    await expect(bp(operator, 'supply-warnings')).toHaveText('Papier fast leer – noch 5 Blatt', { timeout: T_UI });
});

test('T-8-y settings open · enter 1, save → "Ungültiger Wert – bitte 2 bis 60 eingeben", the shown value unchanged (FR-8.19)', async ({ operator }) => {
    await openPrinterPage(operator);
    await openSettings(operator);
    await enterThreshold(operator, '1');
    await expect(bp(operator, 'threshold-invalid')).toHaveText(INVALID);
    await expect(bp(operator, 'threshold-entry')).toBeVisible();
    await expect(bp(operator, 'threshold')).toHaveText(THRESHOLD(3));
    expect((await boothPrint.state()).supplies.low_threshold).toBe(3);
    const refused = (await boothPrint.log()).filter((e: LogEntry) => e.event === 'low-threshold-refused');
    expect(refused).toHaveLength(1);
});

test('T-8-aa paper 4, two printer pages open · threshold 5 on one → both show "ab 5" and "Papier fast leer – noch 4 Blatt" within T_ui (FR-8.21)', async ({ operator, operator2 }) => {
    await setSupplies(operator, 4, 40);
    await openSettings(operator);
    await openPrinterPage(operator2);
    await openSettings(operator2);
    await expect(bp(operator2, 'supply-warnings')).toBeHidden();
    await enterThreshold(operator, '5');
    for (const page of [operator, operator2]) {
        await expect(bp(page, 'threshold')).toHaveText(THRESHOLD(5), { timeout: T_UI });
        await expect(bp(page, 'supply-warnings')).toHaveText('Papier fast leer – noch 4 Blatt', { timeout: T_UI });
    }
});

test('T-8c-ag settings open · "E-Mail bei fast leer" off; paper 4 · one print → switch "aus"; warning on the page; no mail (FR-8c.25)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await sim.scenario('normal');
    await setSupplies(operator, 4, 40);
    await openTab(operator, 'system');
    const sw = bp(operator, 'mail-low');
    await expect(sw).toHaveAttribute('aria-pressed', 'true');
    await sw.click();
    await expect(sw).toHaveText('E-Mail bei fast leer: aus', { timeout: T_UI });
    await expect(sw).toHaveAttribute('aria-pressed', 'false');
    await boothPrint.waitFor((s) => s.mail?.low === false, 'low switch off in booth-printd');
    await print(booth);
    await boothPrint.waitFor((s) => s.supplies.paper === 3, 'paper 3');
    await expect(bp(operator, 'supply-warnings')).toHaveText('Papier fast leer – noch 3 Blatt', { timeout: T_UI });
    await expect.poll(async () => (await boothPrint.log()).filter((e) => e.event === 'mail-skipped' && e.reason === 'low-off').length, { timeout: 10_000 }).toBe(1);
    await sleep(3_000);
    expect(await mailSink.messages()).toEqual([]);
});

test('T-8c-aj two printer pages, settings open on both · "E-Mail bei letztem Blatt / Druck" off on one → the other shows "aus" within T_ui (FR-8c.27)', async ({ operator, operator2 }) => {
    await openPrinterPage(operator, 'system');
    await openPrinterPage(operator2, 'system');
    await expect(bp(operator2, 'mail-last')).toHaveText('E-Mail bei letztem Blatt / Druck: an');
    await bp(operator, 'mail-last').click();
    await expect(bp(operator2, 'mail-last')).toHaveText('E-Mail bei letztem Blatt / Druck: aus', { timeout: T_UI });
    const changes = (await boothPrint.log()).filter((e) => e.event === 'mail-last');
    expect(changes).toHaveLength(1);
    expect(changes[0].on).toBe(false);
    expect(String(changes[0].browser ?? '')).not.toBe('');
});

test('T-12b-ay settings open · a print runs; then reload → still open after the print; closed after the reload (FR-12b.45)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await openPrinterPage(operator);
    await openSettings(operator);
    await print(booth);
    await boothPrint.waitFor((s) => ['SENT', 'FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4'].includes(s.request?.copies.at(-1)?.stage ?? ''), 'printing');
    await expect(bp(operator, 'settings')).toBeVisible();
    await boothPrint.waitFor(finished, 'print finished', 30_000);
    // The page has shown the end of the request (it updated through the whole print).
    await expect(bp(operator, 'history')).toContainText('1 gedruckt', { timeout: T_UI });
    await expect(bp(operator, 'settings')).toBeVisible();
    await operator.reload();
    await expect(bp(operator, 'stage')).not.toHaveText('…');
    await expect(bp(operator, 'settings')).toBeHidden();
    await expect(bp(operator, 'settings-toggle')).toHaveText('Einstellungen ▸');
});

test('T-12b-bh tab Drucker, threshold entry open with a typed value · a print runs; then reload → tab, entry and value unchanged after the print; tab Drucker after the reload (FR-12b.45)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await openPrinterPage(operator, 'drucker');
    await bp(operator, 'threshold-change').click();
    await bp(operator, 'threshold-value').fill('7');
    await print(booth);
    await boothPrint.waitFor((s) => ['SENT', 'FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4'].includes(s.request?.copies.at(-1)?.stage ?? ''), 'printing');
    await expect(bp(operator, 'threshold-value')).toHaveValue('7');
    await boothPrint.waitFor(finished, 'print finished', 30_000);
    // The page has shown the end of the request (it updated through the whole print).
    await expect(bp(operator, 'history')).toContainText('1 gedruckt', { timeout: T_UI });
    await expect(bp(operator, 'threshold-value')).toBeVisible();
    await expect(bp(operator, 'threshold-value')).toHaveValue('7');
    await operator.reload();
    await expect(bp(operator, 'stage')).not.toHaveText('…');
    await expect(bp(operator, 'threshold')).toBeVisible();
    await expect(bp(operator, 'threshold-entry')).toBeHidden();
});

test('T-12b-az settings open, threshold entry open, an invalid entry refused → all text German, from Appendix C (FR-12b.9)', async ({ operator }) => {
    const shown = await collectTexts(operator, 'body');
    await openPrinterPage(operator, 'system');
    await bp(operator, 'mail-low').click();
    await expect(bp(operator, 'mail-low')).toHaveText('E-Mail bei fast leer: aus', { timeout: T_UI });
    for (const tab of ['uebersicht', 'aufnahme', 'teilen', 'drucker'] as Tab[]) {
        await openTab(operator, tab);
        await sleep(300);
    }
    await enterThreshold(operator, '100');
    await expect(bp(operator, 'threshold-invalid')).toHaveText(INVALID);
    await sleep(1_000);
    await openPrinterPage(operator);
    await openSettings(operator);
    await sleep(1_000);
    const texts = await shown();
    const findings = check(texts, catalog());
    expect(findings, 'texts not from Appendix B / C:\n' + findings.map((f) => `"${f.text}" (${f.unknown.join(', ')})`).join('\n')).toEqual([]);
    for (const must of ['Einstellungen ▸', 'Einstellungen ▾', 'Quick Settings', 'Countdown Timer', 'USB-Sync aktivieren', THRESHOLD(3), 'Warnung „fast leer“ ab (2 bis 60)', INVALID, 'E-Mail bei fast leer: aus', 'E-Mail bei letztem Blatt / Druck: an']) {
        expect(texts.some((t) => t.includes(must)), 'walk showed "' + must + '"').toBe(true);
    }
});

test('T-12b-ba, T-12b-bb 360 px phone · settings open, threshold entry open → no horizontal scrolling, every button, input and switch at least 48×48 (FR-12b.31, FR-12b.32)', async ({ operator }) => {
    for (const tab of [undefined, 'drucker'] as (Tab | undefined)[]) {
        await openPrinterPage(operator, tab);
        if (!tab) await openSettings(operator);
        await bp(operator, 'threshold-change').click();
        await expect(bp(operator, 'threshold-value')).toBeVisible();
        const l = await layout(operator);
        expect(l.width, 'page width').toBeLessThanOrEqual(360);
        expect(l.small, 'targets under 48×48').toEqual([]);
    }
});
