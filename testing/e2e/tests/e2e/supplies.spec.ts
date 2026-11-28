// Supply counters end to end (FSD §8, FR-12b.11): the operator enters counts
// on the phone, the booth lowers them, the phone and the guest print screen
// warn. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, printScreen, takePhoto } from '../../lib/booth';
import { bp, choice, enterSupply, openPrinterPage, setAutoResume, setSupplies } from '../../lib/printer-page';

const T_UI = 2_000;
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const counts = (s: BoothState) => [s.supplies.paper, s.supplies.prints];
const finished = (s: BoothState) => s.request?.phase === 'finishing' || s.request?.phase === 'finished';
const JAM_MAGENTA = 'id: jam-magenta\nprinter: {tray: ok, ink: ok}\njobs:\n  - fault: {code: "0b", layer: MAGENTA, after: 2}\n';

async function print(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
}

/**
 * The copy stops with an error the printer loses the photo on; the operator
 * powers the printer off and on, then confirms "Foto fehlt" on the phone
 * through the prompt the page shows (FR-12b.40 "Trotzdem senden").
 */
async function fotoFehltOnPhone(booth: Page, operator: Page, scenario: string) {
    await sim.scenarioText(scenario);
    await setAutoResume(operator, false);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await sim.action('fix');
    await sim.action('power_cycle');
    await boothPrint.waitFor((s) => s.query.prompt === 'wait', 'Idle after the power cycle');
    await expect(bp(operator, 'decide')).toHaveAttribute('data-prompt', 'wait', { timeout: T_UI });
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm-yes')).toHaveText('Trotzdem senden');
    await bp(operator, 'confirm-yes').click();
    return boothPrint.waitFor((s) => copyOf(s)?.decision === 'foto-fehlt', '"Foto fehlt" applied');
}

test('T-8-c LOW_THRESHOLD 3, paper 4 · one print → warning on the phone and on the print screen (FR-8.2)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await setSupplies(operator, 4, 40);
    await expect(bp(operator, 'supply-warnings')).toBeHidden();
    await print(booth);
    await boothPrint.waitFor((s) => s.supplies.paper === 3, 'paper 3');
    await expect(printScreen(booth).locator('[data-bp="notice"]')).toHaveText('Papier fast leer – noch 3 Blatt', { timeout: T_UI });
    // Not a guest-style error: the screen still shows "Fertig".
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Fertig – bitte Foto entnehmen');
    await expect(bp(operator, 'supply-warnings')).toHaveText('Papier fast leer – noch 3 Blatt', { timeout: T_UI });
});

test('T-8-d phone: "Papier nachgefüllt", accept the default; then enter 12 during a print → paper 18, then 12 (FR-8.3)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await openPrinterPage(operator);
    await operator.locator('[data-supply="paper"]').click();
    await expect(bp(operator, 'entry-label')).toHaveText('Blatt im Papierfach');
    await expect(bp(operator, 'entry-value')).toHaveValue('18');
    await bp(operator, 'entry-save').click();
    await expect(bp(operator, 'paper')).toHaveText('Papier: 18 Blatt', { timeout: T_UI });
    // A print in real printer time, so the entry happens while it runs.
    await sim.scenarioText('id: normal-real-time\nprinter: {tray: ok, ink: ok}\nclock: {scale: 1}\n');
    await boothPrint.timeScale(1);
    await print(booth);
    await boothPrint.waitFor((s) => ['FEEDING', 'LAYER_1', 'LAYER_2'].includes(copyOf(s)?.stage ?? ''), 'printing', 30_000);
    await enterSupply(operator, 'paper', 12);
    const s = await boothPrint.state();
    expect(copyOf(s)?.stage, 'still printing').not.toBe('DONE');
    expect(s.supplies.paper).toBe(12);
    await expect(bp(operator, 'paper')).toHaveText('Papier: 12 Blatt', { timeout: T_UI });
});

test('T-8-e phone: "Farbkassette gewechselt", accept the default; then enter 30 → prints 56, then 30 (FR-8.11)', async ({ operator }) => {
    await openPrinterPage(operator);
    await operator.locator('[data-supply="prints"]').click();
    await expect(bp(operator, 'entry-label')).toHaveText('Drucke auf der Farbkassette');
    await expect(bp(operator, 'entry-value')).toHaveValue('56');
    await bp(operator, 'entry-save').click();
    await expect(bp(operator, 'prints')).toHaveText('Farbkassette: 56 Drucke', { timeout: T_UI });
    await enterSupply(operator, 'prints', 30);
    await expect(bp(operator, 'prints')).toHaveText('Farbkassette: 30 Drucke', { timeout: T_UI });
    expect((await boothPrint.state()).supplies.prints).toBe(30);
});

test('T-8-g paper 1 · one print reaches DONE → refill warning on the phone, staff notice on the print screen (FR-8.4)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await setSupplies(operator, 1, 40);
    await expect(bp(operator, 'supply-warnings')).toHaveText('Papier fast leer – noch 1 Blatt');
    await print(booth);
    await boothPrint.waitFor((s) => s.supplies.paper === 0, 'paper 0');
    await expect(printScreen(booth).locator('[data-bp="notice"]')).toHaveText('Papier laut Zähler leer – bitte nachfüllen', { timeout: T_UI });
    await expect(printScreen(booth).locator('[data-bp="text"]')).toHaveText('Fertig – bitte Foto entnehmen');
    await expect(bp(operator, 'supply-warnings')).toHaveText('Papier laut Zähler leer – bitte nachfüllen', { timeout: T_UI });
});

test('T-8-h paper 0 · guest presses Drucken → print sent and printed (FR-8.13)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await setSupplies(operator, 0, 40);
    await print(booth);
    const s = await boothPrint.waitFor(finished, 'printed');
    expect(copyOf(s)?.stage).toBe('DONE');
    expect(s.supplies.paper, 'stays 0 (FR-8.14)').toBe(0);
    await sim.waitFor((x) => x.outputs.length === 1, 'one photo');
});

test('T-8-o ERROR · "Foto fehlt" confirmed, the request finishes unanswered → "Blatt verbraucht?" with Ja / Nein, gone when the request finishes (FR-8.10)', async ({ booth, operator }) => {
    await setSupplies(operator, 10, 10);
    await fotoFehltOnPhone(booth, operator, JAM_MAGENTA);
    await expect(bp(operator, 'sheet')).toBeVisible({ timeout: T_UI });
    await expect(bp(operator, 'sheet').locator('.bp-question')).toHaveText('Blatt verbraucht?');
    await expect(operator.locator('[data-sheet="yes"]')).toHaveText('Ja');
    await expect(operator.locator('[data-sheet="no"]')).toHaveText('Nein');
    await expect(bp(operator, 'sheet-detail')).toContainText('Kopie 1 von 1, Foto fehlt um ');
    await boothPrint.waitFor(finished, 'resent copy DONE', 60_000);
    await expect(bp(operator, 'sheet')).toBeHidden({ timeout: T_UI });
    // FR-8.16: no answer → only the resent copy counted.
    expect(counts(await boothPrint.state())).toEqual([9, 9]);
});

test('T-8-p paper 10, prints 10, Paper jam (0b) in LAYER_2 · "Foto fehlt" → Ja → 9/9 before the resent copy, 8/8 after it (FR-8.15)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await setSupplies(operator, 10, 10);
    // Real printer time, so the answer comes before the resent copy is done.
    await boothPrint.timeScale(1);
    await fotoFehltOnPhone(booth, operator, JAM_MAGENTA.replace('jobs:', 'clock: {scale: 1}\njobs:'));
    await operator.locator('[data-sheet="yes"]').click();
    const s = await boothPrint.waitFor((s) => s.supplies.paper === 9, 'answer applied');
    expect(finished(s), 'before the resent copy is done').toBe(false);
    expect(counts(s), 'LAYER_1 was reported: ink panels used too').toEqual([9, 9]);
    await expect(bp(operator, 'sheet')).toBeHidden({ timeout: T_UI });
    await expect(bp(operator, 'paper')).toHaveText('Papier: 9 Blatt');
    const after = await boothPrint.waitFor(finished, 'resent copy DONE', 90_000);
    expect(counts(after)).toEqual([8, 8]);
});

test('T-8-r "Foto fehlt" → Nein → counts unchanged (FR-8.16)', async ({ booth, operator }) => {
    await setSupplies(operator, 10, 10);
    await fotoFehltOnPhone(booth, operator, JAM_MAGENTA);
    await operator.locator('[data-sheet="no"]').click();
    await expect(bp(operator, 'sheet')).toBeHidden({ timeout: T_UI });
    const log = await boothPrint.log();
    expect(log.some((e) => e.event === 'sheet-answer' && e.used === false)).toBe(true);
    const s = await boothPrint.waitFor(finished, 'resent copy DONE', 60_000);
    expect(counts(s), 'only the resent copy').toEqual([9, 9]);
});

test('T-12b-an printer status page, idle · set paper 18 and prints 50, correct paper to 17; then ERROR → "Foto fehlt" → 17 / 50 and "Blatt verbraucht?" on the same page (FR-12b.11)', async ({ booth, operator }) => {
    await openPrinterPage(operator);
    const url = operator.url();
    await enterSupply(operator, 'paper');
    await enterSupply(operator, 'prints', 50);
    await enterSupply(operator, 'paper', 17);
    await expect(bp(operator, 'paper')).toHaveText('Papier: 17 Blatt', { timeout: T_UI });
    await expect(bp(operator, 'prints')).toHaveText('Farbkassette: 50 Drucke');
    await fotoFehltOnPhone(booth, operator, JAM_MAGENTA);
    await expect(bp(operator, 'sheet')).toBeVisible({ timeout: T_UI });
    await expect(bp(operator, 'paper')).toHaveText('Papier: 17 Blatt');
    await expect(bp(operator, 'prints')).toHaveText('Farbkassette: 50 Drucke');
    expect(operator.url(), 'same page').toBe(url);
});
