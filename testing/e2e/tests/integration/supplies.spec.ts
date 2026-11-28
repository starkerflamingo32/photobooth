// Supply counters (FSD §8) against booth-printd, real CUPS and the simulated
// SELPHY. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, resultPhoto, takePhoto, withMaxMulti } from '../../lib/booth';
import { bp, openPrinterPage, postDecision, postSupply, setAutoResume, setSupplies } from '../../lib/printer-page';

const T_UI = 2_000;
const T_RESUME = 5_000;
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const counts = (s: BoothState) => [s.supplies.paper, s.supplies.prints];
const finished = (s: BoothState) => s.request?.phase === 'finishing' || s.request?.phase === 'finished';

async function print(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
}

/** Paper Feed (02) with the operator deciding: auto-resume off. */
async function toPaperFeed(booth: Page, operator: Page) {
    await sim.scenario('empty-tray');
    await setAutoResume(operator, false);
    await print(booth);
    return boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
}

test('T-8-a paper 10 · one print reaches DONE → paper 9, prints 9; not lowered before DONE (FR-8.1)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await setSupplies(operator, 10, 10);
    await print(booth);
    const mid = await boothPrint.waitFor((s) => ['SENT', 'FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4'].includes(copyOf(s)?.stage ?? ''), 'printing');
    expect(counts(mid), 'still 10/10 while printing').toEqual([10, 10]);
    const done = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
    expect(counts(done)).toEqual([9, 9]);
    await expect(bp(operator, 'paper')).toHaveText('Papier: 9 Blatt', { timeout: T_UI });
    await expect(bp(operator, 'prints')).toHaveText('Farbkassette: 9 Drucke');
});

test('T-8-b, T-8-s paper 10 · Paper Feed (02), "Foto fehlt", resent within T_resume without an answer, DONE → paper 9 (FR-8.1, FR-8.17)', async ({ booth, operator }) => {
    await setSupplies(operator, 10, 10);
    const err = await toPaperFeed(booth, operator);
    // The printer loses the held photo and the tray is refilled: the copy must be sent again.
    await sim.action('power_cycle');
    await sim.action('refill_paper');
    const t0 = Date.now();
    const r = await postDecision(operator, { decision: 'foto-fehlt', request: err.request!.id, copy: 1, via: 'power-cycle' });
    expect(r.body.ok).toBe(true);
    await expect(bp(operator, 'sheet')).toBeVisible({ timeout: T_UI });
    await sim.waitFor((x) => x.received.length === 2, 'copy resent', T_RESUME);
    expect(Date.now() - t0, 'resent within T_resume, the question still open').toBeLessThanOrEqual(T_RESUME);
    expect((await boothPrint.state()).supplies.sheet_question).not.toBeNull();
    const s = await boothPrint.waitFor(finished, 'resent copy DONE', 60_000);
    expect(counts(s), 'one sheet out, unanswered question changes nothing (FR-8.16)').toEqual([9, 9]);
    expect(s.supplies.sheet_question).toBeNull();
});

test('T-8-f phone: set paper 18, then prints 30 → two log entries with time, new value and source operator (FR-8.12)', async ({ operator }) => {
    await openPrinterPage(operator);
    await postSupply(operator, 'paper', 18);
    await postSupply(operator, 'prints', 30);
    const set = (await boothPrint.log()).filter((e) => e.event === 'supply-set');
    expect(set.map((e) => [e.kind, e.value, e.source])).toEqual([
        ['paper', 18, 'operator'],
        ['prints', 30, 'operator'],
    ]);
    for (const e of set) expect(typeof e.time).toBe('string');
});

test('T-8-i paper 1, 2 copies requested, 3 sheets really in the tray → both copies printed (FR-8.13)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    await sim.scenarioText('id: three-sheets\nprinter: {tray: ok, ink: ok, paper_sheets: 3}\n');
    await setSupplies(operator, 1, 20);
    await withMaxMulti(admin, 2, async () => {
        await openBooth(booth);
        await takePhoto(booth);
        const name = await resultPhoto(booth);
        const r = (await booth.evaluate(`(async () => {
            const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '2', [csrf.key]: csrf.token });
            return (await fetch('/api/print.php?' + q.toString())).json();
        })()`)) as { status: string };
        expect(r.status).toBe('ok');
        const s = await boothPrint.waitFor(finished, 'both copies DONE', 90_000);
        expect(s.request!.copies.map((c) => c.stage)).toEqual(['DONE', 'DONE']);
        expect(counts(s), 'never below 0 (FR-8.14)').toEqual([0, 18]);
    });
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 2, 'two photos');
    expect(x.outputs).toHaveLength(2);
});

test('T-8-k paper 7 · restart booth-printd → paper 7 (FR-8.5)', async ({ operator }) => {
    await setSupplies(operator, 7, 40);
    const s = await boothPrint.restart();
    expect(counts(s)).toEqual([7, 40]);
    await operator.reload();
    await expect(bp(operator, 'paper')).toHaveText('Papier: 7 Blatt', { timeout: T_UI });
});

test('T-8-m fresh install · print → prints; counts "unbekannt" (FR-8.7)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await openPrinterPage(operator);
    await expect(bp(operator, 'paper')).toHaveText('Papier: unbekannt');
    await expect(bp(operator, 'prints')).toHaveText('Farbkassette: unbekannt');
    await print(booth);
    const s = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
    expect(counts(s)).toEqual([null, null]);
    await expect(bp(operator, 'paper')).toHaveText('Papier: unbekannt');
    await expect(bp(operator, 'supply-warnings')).toBeHidden();
});

test('T-8-n booth after the photobooth-setup run: print.limit = 0 (FR-8.8)', async ({ booth }) => {
    await openBooth(booth);
    // The configuration the booth page runs with (api/settings.php).
    expect(await booth.evaluate('config.print.limit')).toBe(0);
});

test('T-8-t paper 12, prints 40: both counts on the printer status page idle, printing and in ERROR (FR-8.9)', async ({ booth, operator }) => {
    await setSupplies(operator, 12, 40);
    const visible = async (what: string) => {
        await expect(bp(operator, 'paper'), what).toBeVisible();
        await expect(bp(operator, 'paper'), what).toHaveText('Papier: 12 Blatt');
        await expect(bp(operator, 'prints'), what).toHaveText('Farbkassette: 40 Drucke');
    };
    await visible('idle');
    await sim.scenarioText('id: jam\nprinter: {tray: ok, ink: ok}\njobs:\n  - fault: {code: "0b", layer: MAGENTA, after: 2}\n');
    await setAutoResume(operator, false);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_1' || copyOf(s)?.stage === 'LAYER_2', 'printing');
    await visible('printing');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await expect(bp(operator, 'decide')).toBeVisible({ timeout: T_UI });
    await visible('ERROR');
});

test('T-12b-g ERROR Paper Feed (02), paper count 5 → raw "Paper Feed (02)", "Papiereinzug gestört" and its staff hint (FR-12b.26, FR-8.6)', async ({ booth, operator }) => {
    await setSupplies(operator, 5, 30);
    await toPaperFeed(booth, operator);
    await expect(bp(operator, 'raw')).toHaveText('Paper Feed (02)', { timeout: T_UI });
    await expect(bp(operator, 'stage')).toHaveText('Papiereinzug gestört');
    await expect(bp(operator, 'hint')).toHaveText(
        'Papier prüfen und neu einlegen, Anzahl am Handy eingeben – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist.',
    );
});
