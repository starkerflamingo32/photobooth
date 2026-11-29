// Wording walks (FR-7.3, FR-12b.9): walk the guest print screen and the
// printer status page through their states and check every text shown against
// FSD Appendix B / C (lib/wording.ts). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, resultPhoto, takePhoto, withMaxMulti } from '../../lib/booth';
import { bp, choice, openPrinterPage, postDecision, setAutoResume, setSupplies } from '../../lib/printer-page';
import { catalog, check, collectTexts } from '../../lib/wording';

const REAL_TIME = 'clock: {scale: 1}\n';
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finished' || s.request?.phase === 'finishing';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function guestPrint(booth: Page, copies = 1) {
    // When the print screen closes, the open booth page reloads itself to the start screen (FR-7.22).
    // A navigation of ours during that reload is aborted; a page loaded while "Fertig" still shows
    // reloads mid-countdown. So: screen closed in booth-printd, and the open page done with its reload.
    await boothPrint.screenClosed();
    await expect(booth.locator('#booth-print-screen')).toBeHidden({ timeout: 10_000 });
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

/** The operator's decision on the waiting copy, then the request runs to its end. */
async function decide(operator: Page, decision: 'foto-da' | 'behoben' = 'foto-da') {
    const s = await boothPrint.state();
    const r = await postDecision(operator, { decision, request: s.request!.id, copy: copyOf(s)!.k, browser: 'walk' });
    expect(r.body.ok, JSON.stringify(r.body)).toBe(true);
    await boothPrint.waitFor(finished, 'request finished after ' + decision, 90_000);
}

/** A print that stops with `scenario`'s error; the screen shows it for a while; then cleared. */
async function errorStep(booth: Page, operator: Page, scenario: string, decision: 'foto-da' | 'behoben' = 'foto-da') {
    await sim.scenarioText(scenario);
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR: ' + scenario.split('\n')[0]);
    await sleep(1_500);
    await sim.action('fix');
    await decide(operator, decision);
}

function expectAppendixOnly(texts: string[], must: string[]) {
    const cat = catalog();
    const findings = check(texts, cat);
    expect(findings, 'texts not from Appendix B / C:\n' + findings.map((f) => `"${f.text}" (${f.unknown.join(', ')})`).join('\n')).toEqual([]);
    // The walk reached its states.
    for (const m of must) expect(texts.some((t) => t.includes(m)), 'walk showed "' + m + '"').toBe(true);
}

test('T-7-q walk the guest print screen: every stage, error, information text and the busy rejection → every text from Appendix B (German); only the raw CUPS line may be English (FR-7.3)', async ({ booth, operator, stale, admin }, testInfo) => {
    test.setTimeout(900_000);
    const shown = await collectTexts(booth, '#booth-print-screen');
    await openPrinterPage(operator);
    await setAutoResume(operator, false);

    // Every stage and "Fertig" (single print); "Kopie k von N" and the copy hint (2 copies).
    await sim.scenario('normal');
    await guestPrint(booth);
    await boothPrint.waitFor(finished, 'single print');
    await withMaxMulti(admin, 2, async () => {
        await guestPrint(booth, 2);
        await boothPrint.waitFor((s) => finished(s) && s.request?.copies.length === 2, 'two copies', 120_000);
    });
    await sleep(3_500);

    // Errors (Appendix B, printer errors): Paper Feed with the count unknown, > 0 and 0, then the others.
    const feed = 'id: walk-02\njobs:\n  - error: "02"\n';
    await errorStep(booth, operator, feed);
    await setSupplies(operator, 5, 50);
    await errorStep(booth, operator, feed);
    await setSupplies(operator, 0, 50);
    await errorStep(booth, operator, feed);
    await setSupplies(operator, 18, 56);
    for (const code of ['03', '07', '09', '06', '08', '05', '0d']) {
        await errorStep(booth, operator, `id: walk-${code}\njobs:\n  - error: "${code}"\n`);
    }
    await errorStep(booth, operator, 'id: walk-0c\njobs:\n  - fault: {code: "0c", layer: MAGENTA, after: 2}\n');
    await errorStep(booth, operator, 'id: walk-0b\njobs:\n  - fault: {code: "0b", layer: CYAN, after: 3}\n');
    await errorStep(booth, operator, 'id: walk-0a\nprinter: {wrong_media: true}\n', 'behoben');

    // Information texts: stall, completed before LAYER_4, counter low and zero.
    await sim.scenarioText('id: walk-stall\ntiming: {layers: [10, 60, 70, 80]}\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'stall');
    await sleep(1_500);
    await decide(operator);
    await sim.scenario('normal');
    expect((await sim.setFastReturn(1)).ok).toBe(true);
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'completed before LAYER_4');
    await sleep(1_500);
    await decide(operator);
    expect((await sim.setFastReturn(0)).ok).toBe(true);
    await setSupplies(operator, 4, 4);
    await guestPrint(booth);
    await boothPrint.waitFor(finished, 'print to a low count');
    await sleep(1_000);
    await setSupplies(operator, 1, 1);
    await guestPrint(booth);
    await boothPrint.waitFor(finished, 'print to an empty count');
    await sleep(1_000);
    await setSupplies(operator, 18, 56);

    // AWAIT_OPERATOR after a restart; CANCELLED; printer unplugged.
    await sim.scenarioText('id: walk-real\n' + REAL_TIME);
    await boothPrint.timeScale(1);
    await guestPrint(booth);
    await boothPrint.waitFor((s) => ['FEEDING', 'LAYER_1'].includes(copyOf(s)?.stage ?? ''), 'printing');
    await boothPrint.restart();
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'AWAIT_OPERATOR');
    await sleep(1_500);
    await decide(operator);
    await boothPrint.timeScale(1); // a restart drops the test settings
    await sim.scenarioText('id: walk-cancel\n' + REAL_TIME);
    await guestPrint(booth);
    const running = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'FEEDING', 'feeding');
    await sim.cancel(copyOf(running)!.job!);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'CANCELLED', 'CANCELLED');
    await boothPrint.waitFor(finished, 'cancelled request finished');
    await sleep(1_500);
    await boothPrint.timeScale(Number(process.env.SIM_TIME_SCALE ?? 0.1));
    await sim.scenarioText('id: walk-unplugged\nprinter: {connected: false}\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'no printer: AWAIT_OPERATOR', 90_000);
    await sleep(1_500);
    await decide(operator);
    await sim.action('plug');

    // The busy rejection, on a second booth page that has not seen the booth get busy.
    const busy = await collectTexts(stale, '.overlay');
    await sim.scenario('empty-tray');
    await openBooth(stale);
    await takePhoto(stale);
    await stale.route('**/api/booth/state.php*', () => undefined);
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await stale.locator('.stage[data-stage="result"] [data-command="printbtn"]').click({ force: true });
    await expect(stale.locator('.overlay')).toHaveText('Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist');
    await decide(operator);

    // The staff label is CSS generated content (::before), not in the text the walk collects.
    const label = (await booth.evaluate(`(() => {
        for (const sheet of document.styleSheets) {
            for (const rule of sheet.cssRules) {
                if (rule.selectorText && rule.selectorText.includes('.bp-hint::before')) return rule.style.content;
            }
        }
        return null;
    })()`)) as string | null;
    expect(label, 'staff hint label (Appendix B)').toBe('"Für das Personal: "');

    const texts = [...(await shown()), ...(await busy())];
    await testInfo.attach('print-screen-texts.json', { body: JSON.stringify(texts.sort(), null, 1), contentType: 'application/json' });
    expectAppendixOnly(texts, [
        'Druckauftrag gesendet', 'Papier wird eingezogen', 'Druck gestartet – Gelb wird gedruckt (1/4)', 'Schutzschicht wird aufgetragen (4/4)',
        'Fertig – bitte Foto entnehmen', 'Kopie 1 von 2 fertig – bitte Foto entnehmen', 'Kopie 2 von 2',
        'Papier leer oder Papiereinzug gestört', 'Papiereinzug gestört', 'Papier leer', 'Papierkassette fehlt', 'Farbkassette fehlt',
        'Papier- oder Farbkassette fehlt', 'Farbkassette leer', 'Falsche Farbkassette', 'Falsche Papierkassette', 'Druckerproblem – bitte Personal rufen',
        'Problem mit der Farbkassette', 'Papierstau', 'Falsche Papier- oder Farbkassette',
        'Drucker reagiert nicht – bitte Personal rufen', 'Druckstatus unklar – bitte Personal rufen', 'Papier fast leer – noch 3 Blatt',
        'Papier laut Zähler leer – bitte nachfüllen', 'Druck wird geprüft – bitte Personal rufen', 'Druck abgebrochen',
        'Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist',
    ]);
});

test('T-12b-ai walk the printer status page: idle, printing, ERROR with decisions, confirmation, prompts, "Blatt verbraucht?", counter entry, queue release, warnings → every text from Appendix C (German); raw CUPS message excepted (FR-12b.9)', async ({ booth, operator }, testInfo) => {
    test.setTimeout(600_000);
    const shown = await collectTexts(operator, 'body');
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await setAutoResume(operator, true);
    await setAutoResume(operator, false);

    // Counter entry, opened and cancelled, then saved.
    await operator.locator('[data-supply="paper"]').click();
    await expect(bp(operator, 'entry')).toBeVisible();
    await bp(operator, 'entry-cancel').click();
    await operator.locator('[data-supply="prints"]').click();
    await bp(operator, 'entry-save').click();
    await setSupplies(operator, 10, 10);

    // Printing.
    await sim.scenario('normal');
    await guestPrint(booth);
    await boothPrint.waitFor(finished, 'printed');

    // ERROR with decisions, the confirmation, cancelled; the printer prints the held photo; "Foto ist da".
    await sim.scenario('empty-tray');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR' && s.query.last !== null, 'ERROR with a query result');
    await choice(operator, 'foto-da').click();
    await expect(bp(operator, 'confirm')).toBeVisible();
    await bp(operator, 'confirm-no').click();
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm')).toBeVisible();
    await bp(operator, 'confirm-no').click();
    await sim.action('refill_paper');
    await expect(bp(operator, 'query')).toContainText('Drucker hat gedruckt', { timeout: 60_000 });
    await choice(operator, 'foto-da').click();
    await bp(operator, 'confirm-yes').click();
    await boothPrint.waitFor(finished, '"Foto ist da"');

    // Power cycle, "Foto fehlt" through the wait prompt, "Blatt verbraucht?" → Nein.
    await sim.scenarioText('id: walk-jam\njobs:\n  - fault: {code: "0b", layer: MAGENTA, after: 2}\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await sim.action('fix');
    await sim.action('power_cycle');
    await boothPrint.waitFor((s) => s.query.prompt !== null && s.query.last !== null, 'prompt');
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm')).toBeVisible();
    await bp(operator, 'confirm-yes').click();
    await expect(bp(operator, 'sheet')).toBeVisible({ timeout: 5_000 });
    await operator.locator('[data-sheet="no"]').click();
    await boothPrint.waitFor(finished, 'resent copy');

    // Incorrect media: "Behoben – nochmal drucken".
    await sim.scenarioText('id: walk-0a\nprinter: {wrong_media: true}\n');
    await guestPrint(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', '0a');
    await expect(choice(operator, 'behoben')).toBeVisible();
    await sim.action('fix');
    await choice(operator, 'behoben').click();
    await bp(operator, 'confirm-yes').click();
    await boothPrint.waitFor(finished, 'Behoben');

    // Queue stopped with a job left: the release, cancelled and then confirmed.
    await sim.scenario('normal');
    await sim.disable();
    await sim.lp();
    await expect(bp(operator, 'release-btn')).toBeVisible({ timeout: 5_000 });
    await bp(operator, 'release-btn').click();
    await bp(operator, 'release-no').click();
    await bp(operator, 'release-btn').click();
    await bp(operator, 'release-yes').click();
    await expect(bp(operator, 'queue')).toBeHidden({ timeout: 5_000 });

    // FAST_RETURN warning; connection lost.
    expect((await sim.setFastReturn(null)).ok).toBe(true);
    await boothPrint.restart();
    await expect(bp(operator, 'fast-return')).toBeVisible({ timeout: 5_000 });
    expect((await sim.setFastReturn(0)).ok).toBe(true);
    await boothPrint.restart();
    await operator.route('**/api/booth/state.php*', (route) => route.abort('internetdisconnected'));
    await expect(bp(operator, 'offline')).toBeVisible({ timeout: 10_000 });
    await operator.unroute('**/api/booth/state.php*');
    await expect(bp(operator, 'offline')).toBeHidden({ timeout: 10_000 });

    const texts = await shown();
    await testInfo.attach('printer-page-texts.json', { body: JSON.stringify(texts.sort(), null, 1), contentType: 'application/json' });
    expectAppendixOnly(texts, [
        'Kein Druckauftrag', 'Druckerabfragen', 'Aufträge seit dem Start', 'Automatisch fortsetzen: aus', 'Automatisch fortsetzen: an',
        'Papier nachgefüllt', 'Farbkassette gewechselt', 'Speichern', 'Abbrechen', 'Foto ist da', 'Foto fehlt',
        'Kopie 1 von 1: Foto ist da – bestätigen?', 'Drucker hat gedruckt', 'Blatt verbraucht?', 'Behoben – nochmal drucken',
        'Druckwarteschlange angehalten', 'Warteschlange freigeben', 'Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt', 'Keine Verbindung zur Booth',
        'Letzte Druckermeldung:',
    ]);
});
