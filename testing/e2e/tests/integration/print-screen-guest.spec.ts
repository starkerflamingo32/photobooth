// Guest-only print screen (FSD v0.49, FR-7.25–FR-7.29): one background, only
// the guest's text, "Foto wird gedruckt" while the printer prints again after
// an error, loading circle while printing, drawn check mark with the final
// "Fertig". Test IDs are the test plan's (testing/test-plan.yaml).
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, printScreen, recordPrintScreen, resultPhoto, takePhoto, withMaxMulti } from '../../lib/booth';
import { bp, openPrinterPage, postDecision, setAutoResume, setSupplies } from '../../lib/printer-page';

const T_UI = 2_000;
const REAL_TIME = 'clock: {scale: 1}\n';
// Upstream's full-screen overlay (assets/sass/components/_overlay.scss).
const OVERLAY_BG = 'rgba(0, 0, 0, 0.8)';
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finished' || s.request?.phase === 'finishing';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

/** A guest print from the result screen; waits for the previous screen to close first (see wording.spec.ts). */
async function guestPrint(booth: Page, copies = 1) {
    await boothPrint.screenClosed();
    await expect(printScreen(booth)).toBeHidden({ timeout: 10_000 });
    await booth.waitForLoadState('load');
    await openBooth(booth);
    await takePhoto(booth);
    if (copies === 1) {
        expect((await printFromResult(booth)).body.status).toBe('ok');
        return;
    }
    const name = await resultPhoto(booth);
    const r = (await booth.evaluate(`(async () => {
        const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '${copies}', [csrf.key]: csrf.token });
        return (await fetch('/api/print.php?' + q.toString())).json();
    })()`)) as { status: string };
    expect(r.status).toBe('ok');
}

async function decide(operator: Page, decision: 'foto-da' = 'foto-da') {
    const s = await boothPrint.state();
    const r = await postDecision(operator, { decision, request: s.request!.id, copy: copyOf(s)!.k });
    expect(r.body.ok, JSON.stringify(r.body)).toBe(true);
    await boothPrint.waitFor(finished, 'request finished after ' + decision, 90_000);
}

/** What shows below the text: 'spinner', 'check' or '' (none). */
const indicator = (booth: Page) =>
    booth.evaluate(`(() => {
        const n = document.querySelector('#booth-print-screen [data-bp="indicator"]');
        return n && !n.hidden ? (n.dataset.kind || '') : '';
    })()`) as Promise<string>;
const background = (booth: Page) =>
    booth.evaluate(`getComputedStyle(document.getElementById('booth-print-screen')).backgroundColor`) as Promise<string>;

test('T-7-y, T-7-ad one background and the loading circle: LAYER_2 circle, ERROR / AWAIT_OPERATOR none, "Fertig" check mark; background the same in all (FR-7.25, FR-7.28)', async ({ booth, operator }) => {
    test.setTimeout(300_000);
    await openPrinterPage(operator);
    // Real printer time, so LAYER_2 lasts long enough to look at.
    await sim.scenarioText('id: guest-real\nprinter: {tray: ok, ink: ok}\n' + REAL_TIME);
    await boothPrint.timeScale(1);
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_2', 'LAYER_2', 60_000);
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Magenta wird gedruckt (2/4)', { timeout: T_UI });
    expect(await indicator(booth), 'circle while printing').toBe('spinner');
    const bgPrinting = await background(booth);
    expect(bgPrinting).toBe(OVERLAY_BG);
    await boothPrint.waitFor((s) => s.request?.phase === 'finishing', '"Fertig"', 90_000);
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Fertig – bitte Foto entnehmen', { timeout: T_UI });
    await expect.poll(() => indicator(booth), { timeout: T_UI }).toBe('check');
    expect(await background(booth), 'no green "Fertig"').toBe(bgPrinting);
    await boothPrint.timeScale(Number(process.env.SIM_TIME_SCALE ?? 0.1));

    // ERROR: no circle, no red.
    await sim.scenarioText('id: guest-02\njobs:\n  - error: "02"\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await expect(printScreen(booth).locator('[data-bp="text"]')).toContainText('Papier', { timeout: T_UI });
    await sleep(1_000);
    expect(await indicator(booth), 'no circle during an error').toBe('');
    expect(await background(booth), 'no red error').toBe(bgPrinting);
    await sim.action('fix');
    await decide(operator);

    // AWAIT_OPERATOR (stall): no circle.
    await sim.scenarioText('id: guest-stall\ntiming: {layers: [10, 60, 70, 80]}\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'stall');
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Drucker reagiert nicht – bitte Personal rufen', { timeout: T_UI });
    await sleep(1_000);
    expect(await indicator(booth), 'no circle in AWAIT_OPERATOR').toBe('');
    expect(await background(booth)).toBe(bgPrinting);
    await decide(operator);
});

test('T-7-z the booth shows only the guest text: no staff hint, raw CUPS line or counter notice; those are on the printer page (FR-7.26)', async ({ booth, operator }) => {
    test.setTimeout(180_000);
    await setSupplies(operator, 2, 50);
    await sim.scenarioText('id: guest-only-02\njobs:\n  - error: "02"\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR Paper Feed (02)');
    // The whole screen's text is the guest text, nothing else.
    await expect(printScreen(booth)).toHaveText('Papiereinzug gestört', { timeout: T_UI });
    await expect(bp(operator, 'hint')).toContainText('Anzahl am Handy eingeben', { timeout: T_UI });
    await expect(bp(operator, 'supply-warnings')).toContainText('Papier fast leer – noch 2 Blatt', { timeout: T_UI });
    await expect(printScreen(booth)).not.toContainText('Für das Personal');
    await sim.action('fix');
    await decide(operator);

    await sim.scenarioText('id: guest-only-0d\njobs:\n  - error: "0d"\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR Unknown Error (0d)');
    await expect(printScreen(booth)).toHaveText('Druckerproblem – bitte Personal rufen', { timeout: T_UI });
    await expect(bp(operator, 'raw')).toContainText('(0d)', { timeout: T_UI });
    await sim.action('fix');
    await decide(operator);
});

test('T-7-aa ERROR, then the printer prints the held copy: booth "Foto wird gedruckt" (kept through a query hang), error text back after Idle; phone keeps the error and the decision (FR-7.27)', async ({ booth, operator }) => {
    test.setTimeout(300_000);
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await sim.scenario('empty-tray-laptop-hangs');
    // The scenario runs in real time: the booth's stall limits too, else SENT/FEEDING stalls after
    // 4 s while the printer still retries the feed (CI aa52e2ee: "Drucker reagiert nicht" before the 02).
    await boothPrint.timeScale(1);
    const log = await recordPrintScreen(booth);
    await guestPrint(booth);
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR', 60_000);
    const text = printScreen(booth).locator('[data-bp="text"]');
    // Wait for the error text itself: the booth polls, so it may still show SENT or FEEDING.
    await expect(text).toHaveText(/Papier leer|Papiereinzug gestört/, { timeout: T_UI });
    const errorText = (await text.textContent()) ?? '';
    await expect(bp(operator, 'stage')).toContainText(errorText, { timeout: T_UI });

    await sim.action('refill_paper');
    await boothPrint.waitFor((s) => s.query.printing, 'query reports printing', 120_000);
    await expect(text).toHaveText('Foto wird gedruckt', { timeout: T_UI });
    expect(await indicator(booth), 'circle while it prints again').toBe('spinner');
    // Only the booth changes: the tracker stays in ERROR, the phone keeps the error.
    expect(copyOf(await boothPrint.state())?.stage).toBe('ERROR');
    await expect(bp(operator, 'stage')).toContainText(errorText);
    await expect(bp(operator, 'stage')).not.toContainText('Foto wird gedruckt');

    // Printed and Idle: the error text is back (auto-resume off: the operator decides).
    await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'held copy printed', 180_000);
    await boothPrint.waitFor((s) => !s.query.printing && (s.query.last ?? '').startsWith('idle'), 'query reports idle', 60_000);
    await expect(text).toHaveText(errorText, { timeout: T_UI });
    const waiting = await boothPrint.state();
    expect(copyOf(waiting)?.stage).toBe('ERROR');
    expect(copyOf(waiting)?.decision ?? null).toBeNull();

    // A hang came between printing and Idle, and the booth did not flip back to the error for it.
    const q = (await boothPrint.log()).filter((e) => e.source === 'printer-query' && e.request === err.request!.id);
    const firstPrinting = q.findIndex((e) => e.result === 'printing');
    expect(firstPrinting, 'printing seen').toBeGreaterThanOrEqual(0);
    const firstIdle = q.findIndex((e, i) => i > firstPrinting && e.result === 'idle');
    expect(q.slice(firstPrinting, firstIdle).some((e) => e.result === 'no-answer'), 'a hang while it printed').toBe(true);
    const texts = log.map((e) => e.text).filter((t, i, a) => t !== '' && (i === 0 || a[i - 1] !== t));
    const at = texts.indexOf('Foto wird gedruckt');
    expect(texts.slice(at), 'one "Foto wird gedruckt" stretch, then the error').toEqual(['Foto wird gedruckt', errorText]);

    await decide(operator);
    const x = await sim.waitFor((x) => x.state === 'idle', 'printer idle');
    expect(x.outputs).toHaveLength(1);
    expect(x.received).toHaveLength(1);
});

test('T-7-ae 2 copies: no check mark after copy 1; after the last copy a drawn check mark, no circle (FR-7.29)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await sim.scenario('normal');
    await withMaxMulti(admin, 2, async () => {
        await guestPrint(booth, 2);
        await boothPrint.waitFor((s) => s.request?.phase === 'between', 'copy 1 done', 60_000);
        await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Kopie 1 von 2 fertig – bitte Foto entnehmen', { timeout: T_UI });
        expect(await indicator(booth), 'no check mark between copies').toBe('');
        await boothPrint.waitFor((s) => s.request?.phase === 'finishing', 'last copy done', 60_000);
        await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Fertig – bitte Foto entnehmen', { timeout: T_UI });
        await expect.poll(() => indicator(booth), { timeout: T_UI }).toBe('check');
        // The draw starts two frames after the check is shown (F-A4-2).
        await expect
            .poll(() => booth.evaluate(`getComputedStyle(document.querySelector('#booth-print-screen .bp-check path')).animationName`), { timeout: T_UI })
            .toBe('bp-draw');
        const anim = (await booth.evaluate(`(() => {
            const p = document.querySelector('#booth-print-screen .bp-check path');
            const s = getComputedStyle(p);
            return { name: s.animationName, duration: s.animationDuration, color: s.stroke, text: getComputedStyle(document.getElementById('booth-print-screen')).color };
        })()`)) as { name: string; duration: string; color: string; text: string };
        expect(anim.name, 'drawn by an animation').toBe('bp-draw');
        expect(anim.duration).toBe('0.6s');
        expect(anim.color, 'in the text colour').toBe(anim.text);
        await expect(printScreen(booth).locator('.bp-spinner')).toHaveCount(0);
        await boothPrint.waitFor((s) => s.request?.phase === 'finished', 'request finished', 30_000);
    });
});
