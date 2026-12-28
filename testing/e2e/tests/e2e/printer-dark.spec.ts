// Printer status page palettes (FSD §12b, FR-12b.46–12b.48, NFR-12b.49): the
// browser's colour setting chooses light or dark, a change applies at once, the
// state colours keep their meaning, every text has a contrast of at least 4.5 : 1.
// Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, takePhoto } from '../../lib/booth';
import { bp, choice, openPrinterPage, openSettings, openTab, setAutoResume, setSupplies, type Tab } from '../../lib/printer-page';
import { mailReady, mailSink } from '../../lib/mail';

type Scheme = 'light' | 'dark';
const T_UI = 2_000;
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;

/** The palette table of FSD §12b as computed CSS colours. */
const rgb = (hex: string) => `rgb(${[1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(', ')})`;
const PALETTE = {
    light: { bg: '#f3f4f6', card: '#ffffff', text: '#111827', ok: '#15803d', warn: '#b45309', error: '#b91c1c', onFill: '#ffffff' },
    dark: { bg: '#111827', card: '#1f2937', text: '#f3f4f6', ok: '#22c55e', warn: '#f59e0b', error: '#f87171', onFill: '#111827' },
};

const css = (page: Page, selector: string, prop: string) =>
    page.locator(selector).first().evaluate((el, prop) => getComputedStyle(el).getPropertyValue(prop), prop);

/**
 * Every visible element with its own text: its colour against the first
 * non-transparent background behind it (WCAG 2.1 relative luminance).
 */
async function lowContrast(page: Page): Promise<string[]> {
    return (await page.evaluate(`(() => {
        const parse = (c) => (c.match(/[\\d.]+/g) || []).map(Number);
        const lum = ([r, g, b]) => {
            const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
            return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
        };
        const behind = (el) => {
            for (let e = el; e; e = e.parentElement) {
                const c = parse(getComputedStyle(e).backgroundColor);
                if (c.length >= 3 && (c.length < 4 || c[3] > 0)) return c;
            }
            return [255, 255, 255];
        };
        const low = [];
        for (const el of document.body.querySelectorAll('*')) {
            const own = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim() !== '');
            const r = el.getBoundingClientRect();
            if (!own || r.width === 0 || r.height === 0 || getComputedStyle(el).visibility === 'hidden') continue;
            const a = lum(parse(getComputedStyle(el).color));
            const b = lum(behind(el));
            const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
            if (ratio < 4.5) low.push(el.textContent.trim().slice(0, 50) + ' ' + ratio.toFixed(2));
        }
        return low;
    })()`)) as string[];
}

/** An ERROR copy waiting for the operator, queue stopped, paper low and a mail alert waiting with its error. */
async function errorState(booth: Page, operator: Page, admin: Page) {
    await mailReady(admin);
    await mailSink.mode('refuse');
    await sim.scenario('empty-tray');
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await setSupplies(operator, 2, 50);
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR' && s.cups.queue_stopped, 'ERROR, queue stopped');
    await expect(choice(operator, 'foto-da')).toBeVisible();
    await expect(bp(operator, 'supply-warnings')).toBeVisible();
    await expect(bp(operator, 'mail-error')).toHaveText(/^Fehler: /, { timeout: 20_000 });
}

test('T-12b-bc colour setting dark · printer page with ERROR, supply warning, settings open → dark palette, inputs dark; light → light palette; no palette switch on the page (FR-12b.46)', async ({ booth, operator, admin }) => {
    await errorState(booth, operator, admin);
    for (const scheme of ['dark', 'light'] as Scheme[]) {
        const p = PALETTE[scheme];
        await operator.emulateMedia({ colorScheme: scheme });
        await openPrinterPage(operator);
        await openSettings(operator);
        await bp(operator, 'threshold-change').click();
        await expect(bp(operator, 'threshold-value')).toBeVisible();
        expect(await lowContrast(operator), scheme + ' texts under 4.5 : 1').toEqual([]);
        expect(await css(operator, 'body', 'background-color'), scheme + ' page').toBe(rgb(p.bg));
        expect(await css(operator, '[data-bp="supplies"]', 'background-color'), scheme + ' card').toBe(rgb(p.card));
        expect(await css(operator, 'body', 'color'), scheme + ' text').toBe(rgb(p.text));
        expect(await css(operator, '[data-bp="threshold-value"]', 'background-color'), scheme + ' input').toBe(rgb(p.card));
        expect(await css(operator, '[data-bp="threshold-value"]', 'color'), scheme + ' input text').toBe(rgb(p.text));
    }
    await expect(operator.locator('button, [role="switch"], a').filter({ hasText: /dunkel|hell|dark|light|design|farbschema/i })).toHaveCount(0);
});

test('T-12b-bd page open light, settings and threshold entry open with a typed value · colour setting → dark → dark within T_ui, no reload, entry still open with the value (FR-12b.47)', async ({ operator }) => {
    await operator.emulateMedia({ colorScheme: 'light' });
    await openPrinterPage(operator);
    await openSettings(operator);
    await bp(operator, 'threshold-change').click();
    await bp(operator, 'threshold-value').fill('7');
    let loads = 0;
    operator.on('framenavigated', (f) => f === operator.mainFrame() && loads++);
    await operator.emulateMedia({ colorScheme: 'dark' });
    await expect.poll(() => css(operator, 'body', 'background-color'), { timeout: T_UI }).toBe(rgb(PALETTE.dark.bg));
    expect(loads, 'no page load').toBe(0);
    await expect(bp(operator, 'threshold-value')).toBeVisible();
    await expect(bp(operator, 'threshold-value')).toHaveValue('7');
});

test('T-12b-be, T-12b-bf each palette · idle, supply warning, ERROR with decisions and confirmation, mail waiting, settings with an invalid entry → state colours green/amber/red; every text at least 4.5 : 1 (FR-12b.48, NFR-12b.49)', async ({ booth, operator, admin }) => {
    test.setTimeout(240_000);
    const low: string[] = [];
    const contrast = async (what: string) => {
        for (const scheme of ['light', 'dark'] as Scheme[]) {
            await operator.emulateMedia({ colorScheme: scheme });
            for (const tab of ['uebersicht', 'aufnahme', 'teilen', 'system', 'drucker'] as Tab[]) {
                await openTab(operator, tab);
                low.push(...(await lowContrast(operator)).map((x) => `${scheme} · ${what} · ${tab}: ${x}`));
            }
        }
    };
    await operator.emulateMedia({ colorScheme: 'light' });
    await openPrinterPage(operator);
    await contrast('idle');
    // Printing: real time, so the page stays in a layer while it is measured.
    await sim.scenarioText('id: dark-printing\nprinter: {tray: ok, ink: ok}\nclock: {scale: 1}\n');
    await boothPrint.timeScale(1);
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => /^LAYER/.test(copyOf(s)?.stage ?? ''), 'printing a layer');
    await contrast('printing');
    await boothPrint.waitFor((s) => s.request === null || s.request.phase === 'finished', 'print done', 120_000);
    await errorState(booth, operator, admin);
    await contrast('ERROR, queue stopped, supply warning, mail waiting');

    // FR-12b.48: the same elements carry the same state colour in both palettes.
    for (const scheme of ['light', 'dark'] as Scheme[]) {
        const p = PALETTE[scheme];
        await operator.emulateMedia({ colorScheme: scheme });
        expect(await css(operator, '[data-choice="foto-da"]', 'background-color'), scheme + ' ok button').toBe(rgb(p.ok));
        expect(await css(operator, '[data-choice="foto-da"]', 'color'), scheme + ' text on ok').toBe(rgb(p.onFill));
        expect(await css(operator, '[data-choice="foto-fehlt"]', 'background-color'), scheme + ' warning button').toBe(rgb(p.warn));
        expect(await css(operator, '[data-bp="supply-warnings"]', 'border-left-color'), scheme + ' supply warning').toBe(rgb(p.warn));
        expect(await css(operator, '[data-bp="current"]', 'border-top-color'), scheme + ' ERROR card').toBe(rgb(p.error));
    }

    await choice(operator, 'foto-da').click();
    await expect(bp(operator, 'confirm')).toBeVisible();
    await contrast('confirmation');
    await bp(operator, 'confirm-no').click();
    await bp(operator, 'threshold-change').click();
    await bp(operator, 'threshold-value').fill('99');
    await bp(operator, 'threshold-save').click();
    await expect(bp(operator, 'threshold-invalid')).toBeVisible();
    await contrast('settings, invalid entry refused');
    expect(low, 'texts under 4.5 : 1').toEqual([]);
});
