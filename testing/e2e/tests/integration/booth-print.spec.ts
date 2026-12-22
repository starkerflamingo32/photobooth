// Booth print stack (Phase 2, increment 1): booth-printd driving real CUPS and
// the simulated SELPHY, entered through upstream's api/print.php. Test IDs are
// the test plan's (testing/test-plan.yaml).
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, resultPhoto, takePhoto, withMaxMulti } from '../../lib/booth';
import { bp, openPrinterPage, postDecision } from '../../lib/printer-page';

/** A print request the way the result screen sends it (same session, CSRF token), from any open page. */
async function apiPrint(page: Page, filename: string, copies = 1) {
    // `csrf` is a top-level const of the page (not a window property), so the code runs as a string.
    const args = JSON.stringify({ filename, copies: String(copies) });
    const code = `(async () => {
        const q = new URLSearchParams({ ...${args}, [csrf.key]: csrf.token });
        const r = await fetch('/api/print.php?' + q.toString());
        return r.json();
    })()`;
    // The print screen loads the start page when a request finishes (FR-7.15);
    // a request sent from a page that is just being replaced is sent again.
    for (let attempt = 0; ; attempt++) {
        try {
            await page.waitForLoadState();
            return (await page.evaluate(code)) as { status: string; busy?: boolean; error?: string; request?: string };
        } catch (e) {
            if (attempt >= 3 || !/context was destroyed|navigat/i.test(String(e))) throw e;
            await page.waitForTimeout(500);
        }
    }
}

const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finished' || s.request?.phase === 'finishing';

async function photo(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    return resultPhoto(booth);
}

test('T-9-g one print through the result screen: each backend stage reaches the tracker in order, DONE, one photo (FR-9.10, FR-5.2, FR-5.3)', async ({ booth }) => {
    await sim.scenario('normal');
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
    const stages: string[] = [];
    const s = await boothPrint.waitFor((s) => {
        const st = copyOf(s)?.stage;
        if (st && stages.at(-1) !== st) stages.push(st);
        return finished(s);
    }, 'request finished');
    // Polled every 250 ms: the short SENT / FEEDING steps (0.1 s at SIM_TIME_SCALE 0.1) may be
    // between two polls, the ~1.1 s layers may not. Order must be the canonical one.
    const order = ['SENT', 'FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4', 'DONE'];
    expect(stages).toEqual(order.filter((x) => stages.includes(x)));
    expect(stages).toEqual(expect.arrayContaining(['LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4', 'DONE']));
    expect(stages.at(-1)).toBe('DONE');
    expect(s.busy).toBe(false);
    const sim1 = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'photo out');
    expect(sim1.received).toHaveLength(1);
});

test('T-6-a a second request while a print runs is rejected and creates no CUPS job (FR-6.1, FR-6.10)', async ({ booth }) => {
    await sim.scenario('normal');
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_1', 'printing');
    const second = await apiPrint(booth, name);
    expect(second.status).toBe('error');
    expect(second.busy).toBe(true);
    expect(second.error).toBe('Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist');
    await boothPrint.waitFor(finished, 'first request finished');
    const s = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'photo out');
    expect(s.received).toHaveLength(1);
});

test('stale page: a request from a page loaded before the print started is rejected on the server (part of FR-6.8)', async ({ booth, stale }) => {
    await sim.scenario('normal');
    const name = await photo(booth);
    await openBooth(stale);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'FEEDING' || copyOf(s)?.stage === 'LAYER_1', 'printing');
    const fromStale = await apiPrint(stale, name);
    expect(fromStale.busy).toBe(true);
    await boothPrint.waitFor(finished, 'request finished');
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-9-b Paper Feed (02) reaches the tracker with its text; new requests rejected without a CUPS job (FR-9.2, FR-6.12)', async ({ booth }) => {
    await sim.scenario('empty-tray');
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    // The backend's error message reaches the tracker just before CUPS stops the queue.
    const s = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR' && s.cups.queue_stopped, 'ERROR, queue stopped', 10_000);
    expect(copyOf(s)?.error).toBe('Paper Feed (02)');
    const again = await apiPrint(booth, name);
    expect(again.busy).toBe(true);
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-5-i three copies: one CUPS job at a time, three photos (FR-5.11)', async ({ booth, admin }) => {
    test.setTimeout(150_000);
    await sim.scenario('normal');
    await withMaxMulti(admin, 3, () => fiveI(booth));
});

async function fiveI(booth: Page) {
    const name = await photo(booth);
    expect((await apiPrint(booth, name, 3)).status).toBe('ok');
    let maxJobs = 0;
    const end = Date.now() + 90_000;
    while (Date.now() < end) {
        const pending = (await sim.cupsStatus()).jobs_not_completed.trim();
        maxJobs = Math.max(maxJobs, pending ? pending.split('\n').length : 0);
        if (finished(await boothPrint.state())) break;
        await new Promise((r) => setTimeout(r, 200));
    }
    expect(maxJobs).toBe(1);
    const s = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 3, 'three photos out');
    expect(s.received).toHaveLength(3);
    expect((await boothPrint.state()).request?.copies.map((c) => c.stage)).toEqual(['DONE', 'DONE', 'DONE']);
}

test('T-6-l auto-resume: held photo printed after the refill, "Foto ist da" applied, job cancelled, one photo (FR-6.15, FR-6.4)', async ({ booth }) => {
    await sim.scenario('empty-tray');
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    // Queries run while the queue is stopped: the printer still reports the error.
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.source === 'printer-query'), 'query evidence');
    await sim.action('refill_paper');
    const s = await boothPrint.waitFor(finished, 'request finished by auto-resume', 90_000);
    const copy = copyOf(s)!;
    expect(copy.stage).toBe('DONE');
    expect(copy.decision).toBe('foto-da');
    expect(copy.decision_source).toBe('printer-query');
    const x = await sim.waitFor((x) => x.state === 'idle', 'printer idle');
    expect(x.outputs).toHaveLength(1);
    expect(x.received).toHaveLength(1);
    await expect.poll(async () => (await sim.cupsStatus()).enabled, { timeout: 10_000 }).toBe(true);
    expect((await sim.cupsStatus()).jobs_not_completed.trim()).toBe('');
    // A new request is accepted afterwards.
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor(finished, 'next request finished');
});

// Acceptance A-1 (2026-11-29, F-A1-2): the laptop's query answered with a valid
// printer state, `Media type: None` and exit 1; the booth must still use it.
for (const [scenario, fix, error] of [
    ['empty-tray-laptop-query', 'refill_paper', 'Paper Feed (02)'],
    ['no-ink-laptop-query', 'insert_ink', 'No Ink (07)']
] as const) {
    test(`T-6-r auto-resume with the laptop's query answers (exit 1, Media type None), ${scenario}: "Foto ist da" applied, one photo (FR-6.15, FR-9.8)`, async ({ booth }) => {
        await sim.scenario(scenario);
        const name = await photo(booth);
        expect((await apiPrint(booth, name)).status).toBe('ok');
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
        expect(copyOf(await boothPrint.state())?.error).toBe(error);
        await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.source === 'printer-query'), 'query evidence');
        await sim.action(fix);
        const s = await boothPrint.waitFor(finished, 'request finished by auto-resume', 90_000);
        const copy = copyOf(s)!;
        expect(copy.stage).toBe('DONE');
        expect(copy.decision).toBe('foto-da');
        expect(copy.decision_source).toBe('printer-query');
        const x = await sim.waitFor((x) => x.state === 'idle', 'printer idle');
        expect(x.outputs).toHaveLength(1);
        expect(x.queries.some((q: { exit?: number }) => q.exit === 1), 'the simulator answered with exit 1').toBe(true);
        // FR-14.1: every query's own lines and exit code are logged.
        const logged = (await boothPrint.log()).filter((e) => e.source === 'printer-query' && (e.event === 'evidence' || e.event === 'query'));
        expect(logged.length).toBeGreaterThan(0);
        expect(logged.every((e) => e.exit === 1 && Array.isArray(e.output) && e.output.some((l: string) => l.startsWith('INFO: Printer state:')))).toBe(true);
    });
}

// Acceptance A-2 (2026-11-30, F-A2-1): the real SELPHY's query hangs ~17 s at
// layer changes while it prints the held photo; such hangs must not block (a).
test('T-6-t auto-resume with the laptop\'s query hanging at layer changes while the held photo prints: "Foto ist da" applied, one photo (FR-6.15 v0.47, FR-9.9)', async ({ booth }) => {
    test.setTimeout(300_000);
    await sim.scenario('empty-tray-laptop-hangs');
    // The scenario runs in real time: the booth's stall limits too, else SENT/FEEDING stalls after
    // 4 s while the printer still retries the feed (CI aa52e2ee: "Drucker reagiert nicht" before the 02).
    await boothPrint.timeScale(1);
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR', 60_000);
    expect(copyOf(await boothPrint.state())?.error).toBe('Paper Feed (02)');
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.source === 'printer-query'), 'query evidence');
    await sim.action('refill_paper');
    const s = await boothPrint.waitFor(finished, 'request finished by auto-resume', 240_000);
    const copy = copyOf(s)!;
    expect(copy.stage).toBe('DONE');
    expect(copy.decision).toBe('foto-da');
    expect(copy.decision_source).toBe('printer-query');
    const x = await sim.waitFor((x) => x.state === 'idle', 'printer idle');
    expect(x.outputs).toHaveLength(1);
    expect(x.received).toHaveLength(1);
    // The point of the test: at least one query hung while the held photo printed.
    expect(x.queries.some((q: { result?: string }) => q.result === 'hang'), 'the simulator hung a query').toBe(true);
    // The test stack stops a query earlier than the laptop (T_query_hang), so the
    // booth logs the stop, not the libusb line: any *no answer* while it printed.
    const log = (await boothPrint.log()).filter((e) => e.source === 'printer-query' && e.request === s.request!.id);
    const firstPrinting = log.findIndex((e) => e.result === 'printing');
    expect(firstPrinting, 'printing seen').toBeGreaterThanOrEqual(0);
    expect(log.slice(firstPrinting).some((e) => e.result === 'no-answer'), 'a hang between printing and idle').toBe(true);
});

test('T-9-t, T-6-u cable pulled while printing: ERROR "Drucker nicht verbunden", queue held, no automatic decision, one photo after "Foto ist da" (FR-9.16, FR-6.15 v0.48)', async ({ booth, operator }) => {
    test.setTimeout(240_000);
    // Real time: the cable is pulled at a known layer, and CUPS's retry interval is real seconds.
    await sim.scenarioText('id: unplug-mid-print\nclock: {scale: 1}\n');
    await boothPrint.timeScale(1);
    await openPrinterPage(operator);
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    // Any colour layer: the photo is half printed (the laptop's cable was pulled at magenta).
    await boothPrint.waitFor((s) => ['LAYER_1', 'LAYER_2', 'LAYER_3'].includes(copyOf(s)?.stage ?? ''), 'printing a colour layer', 60_000);
    await sim.action('unplug');
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR after the cable is pulled', 30_000);
    expect(copyOf(err)?.error).toContain('libusb error -4');
    // Booth and phone show the Appendix B text, not the stall text.
    await expect(booth.locator('#booth-print-screen')).toContainText('Drucker nicht verbunden', { timeout: 10_000 });
    await expect(bp(operator, 'stage')).toContainText('Drucker nicht verbunden', { timeout: 10_000 });
    const held = (await boothPrint.log()).filter((e) => e.event === 'queue-disabled' && e.reason === 'not-connected');
    expect(held, 'the booth stopped the queue itself').toHaveLength(1);
    // The SELPHY finishes the photo without the cable (A-3 print 18); then the cable goes back in.
    await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'photo finished without the cable', 120_000);
    await sim.action('plug');
    // Longer than CUPS's JobRetryInterval (30 s): with the queue running, retry-job would resend the job now.
    await new Promise((r) => setTimeout(r, 40_000));
    const waiting = await boothPrint.state();
    expect(copyOf(waiting)?.stage, 'still waiting for the operator').toBe('ERROR');
    expect(copyOf(waiting)?.decision ?? null, 'no automatic decision (auto-resume on)').toBeNull();
    const before = await sim.state();
    expect(before.received, 'job not resent while waiting').toHaveLength(1);
    expect((await postDecision(operator, { decision: 'foto-da', request: err.request!.id, copy: 1 })).body.ok).toBe(true);
    await boothPrint.waitFor(finished, 'request finished', 30_000);
    const x = await sim.waitFor((x) => x.state === 'idle', 'printer idle');
    expect(x.outputs).toHaveLength(1);
    expect(x.received).toHaveLength(1);
});

// R21, finding F-A7-2: a resend right after power-on starts the printer before a
// jammed cassette can be released, so only the operator resends.
for (const [scenario, error] of [
    ['ink-sheet-0c', 'Unknown Error (0c)'],
    ['paper-jam-0b', 'Paper jam (0b)']
] as const) {
    test(`T-6-m auto-resume on, ${error}, power cycle: nothing sent until the operator's "Foto fehlt", then one photo (FR-6.15, R21)`, async ({ booth, operator }) => {
        test.setTimeout(120_000);
        await openPrinterPage(operator);
        await sim.scenario(scenario);
        const name = await photo(booth);
        expect((await apiPrint(booth, name)).status).toBe('ok');
        const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
        expect(copyOf(err)?.error).toBe(error);
        await sim.action('fix');
        // Switched off: the query cannot find the printer; then on again, Idle, held photo lost.
        await sim.action('unplug');
        await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.text.includes('printer not found')), 'unreachable seen');
        await sim.action('power_cycle');
        await sim.action('plug');
        await boothPrint.waitFor((s) => s.query.prompt === 'confirm', 'Idle after the power cycle');
        // Longer than two more queries: still nothing decided or sent.
        const queries = (await sim.state()).queries.length;
        await sim.waitFor((x) => x.queries.length >= queries + 2, 'two more queries');
        const waiting = copyOf(await boothPrint.state())!;
        expect(waiting.stage).toBe('ERROR');
        expect(waiting.decision ?? null).toBeNull();
        expect((await sim.state()).received).toHaveLength(1);
        const r = await postDecision(operator, { decision: 'foto-fehlt', request: err.request!.id, copy: 1, via: 'confirm' });
        expect(r.body.ok, JSON.stringify(r.body)).toBe(true);
        const s = await boothPrint.waitFor(finished, 'request finished after the resend', 90_000);
        expect(copyOf(s)!.decision).toBe('foto-fehlt');
        expect(copyOf(s)!.decision_source).not.toBe('printer-query');
        const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo out');
        expect(x.outputs).toHaveLength(1);
        expect(x.received).toHaveLength(2);
    });
}

test('T-6-v auto-resume: paper error, printer off and on, "Foto fehlt" applied, copy printed once (FR-6.15)', async ({ booth }) => {
    test.setTimeout(120_000);
    await sim.scenario('empty-tray');
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await sim.action('unplug');
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.text.includes('printer not found')), 'unreachable seen');
    await sim.action('power_cycle');
    await sim.action('refill_paper');
    await sim.action('plug');
    const s = await boothPrint.waitFor(finished, 'request finished after the resend', 90_000);
    expect(copyOf(s)!.decision).toBe('foto-fehlt');
    expect(copyOf(s)!.decision_source).toBe('printer-query');
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo out');
    expect(x.outputs).toHaveLength(1);
});

test('T-9-i no printer status query while the queue is enabled or a backend is attached (FR-9.11)', async ({ booth }) => {
    await sim.scenario('normal');
    const name = await photo(booth);
    expect((await apiPrint(booth, name)).status).toBe('ok');
    await boothPrint.waitFor(finished, 'request finished');
    // The rig fails the test on any recorded violation; also no query at all here.
    expect((await sim.state()).queries).toHaveLength(0);
});
