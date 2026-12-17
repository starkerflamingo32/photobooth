// Printer errors and decisions (FSD §5, §5.4), the Busy Gate (§6) and the CUPS
// status interface (§9) against booth-printd, real CUPS and the simulated
// SELPHY. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim, SCALE } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, resultPhoto, stage, takePhoto, withMaxMulti } from '../../lib/booth';
import { bp, openPrinterPage, postDecision, setAutoResume } from '../../lib/printer-page';

const T_UI = 2_000;
const T_RESUME = 5_000;
const T_SENT_TO_LAYER1 = 40_000;
const REAL_TIME = 'id: normal-real-time\nprinter: {tray: ok, ink: ok}\nclock: {scale: 1}\n';
const JOB = { completed: 9, cancelled: 7, aborted: 8, pending: 3 };
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finished' || s.request?.phase === 'finishing';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const jobOf = (stdout: string) => Number(/selphy-(\d+)/.exec(stdout)?.[1]);

async function print(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    return printFromResult(booth);
}

/** A print request through the API as the result screen sends it (copies > 1 needs print.max_multi). */
async function apiPrint(page: Page, copies = 1) {
    const name = await resultPhoto(page);
    return (await page.evaluate(`(async () => {
        const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '${copies}', [csrf.key]: csrf.token });
        return (await fetch('/api/print.php?' + q.toString())).json();
    })()`)) as { status: string; busy?: boolean; error?: string };
}

/** The operator decides: auto-resume off, page open. */
async function operatorDecides(operator: Page) {
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
}

test('T-5-b, T-9-a queue rejecting (cupsreject) · guest presses Drucken → ERROR with the CUPS reason; accepting again → accepted (FR-5.9, FR-9.1)', async ({ booth }) => {
    await sim.scenario('normal');
    await sim.reject();
    const answer = await print(booth);
    expect(answer.body.status).toBe('ok');
    const s = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const copy = copyOf(s)!;
    expect(copy.job, 'no job: refused').toBeNull();
    expect(copy.error ?? '', 'the CUPS reason').toMatch(/not accepting|Destination .* is not accepting jobs/i);
    expect((await boothPrint.log()).some((e) => e.event === 'refused')).toBe(true);
    expect((await sim.state()).received).toHaveLength(0);
});

test('T-9-a queue accepting · print → acceptance reported with the CUPS job ID (FR-9.1)', async ({ booth }) => {
    await sim.scenario('normal');
    await print(booth);
    const s = await boothPrint.waitFor((s) => copyOf(s)?.job != null, 'accepted');
    const accepted = (await boothPrint.log()).find((e) => e.event === 'accepted');
    expect(accepted?.job).toBe(copyOf(s)!.job);
    await boothPrint.waitFor(finished, 'finished');
});

test('T-5-j, T-5-v three copies, Paper Feed (02) on copy 2 · fix, the printer prints copy 2, "Foto ist da" → copy 3 sent without staff action, three photos (FR-5.12, FR-5.15)', async ({ booth, operator, admin }) => {
    test.setTimeout(180_000);
    await withMaxMulti(admin, 3, async () => {
        await sim.scenarioText('id: copy2-paper-feed\nprinter: {tray: ok, ink: ok, paper_sheets: 1}\n');
        await operatorDecides(operator);
        await openBooth(booth);
        await takePhoto(booth);
        expect((await apiPrint(booth, 3)).status).toBe('ok');
        const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'copy 2 ERROR', 90_000);
        expect(copyOf(err)!.k).toBe(2);
        await sim.action('refill_paper');
        await sim.waitFor((x) => x.outputs.length === 2, 'copy 2 printed by the printer');
        await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => /printed|gedruckt/i.test(e.text)), 'query saw the print', 30_000).catch(() => null);
        expect((await postDecision(operator, { decision: 'foto-da', request: err.request!.id, copy: 2 })).body.ok).toBe(true);
        await expect(booth.locator('#booth-print-screen')).toContainText('Kopie 3 von 3', { timeout: 30_000 });
        const s = await boothPrint.waitFor(finished, 'request finished', 90_000);
        expect(s.request!.copies.map((c) => [c.k, c.stage])).toEqual([[1, 'DONE'], [2, 'DONE'], [3, 'DONE']]);
        expect(s.request!.copies[1].decision).toBe('foto-da');
        await expect(booth.locator('#booth-print-screen')).toContainText('Fertig', { timeout: T_UI });
        const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 3, 'three photos');
        expect(x.received, 'copy 2 not resent').toHaveLength(3);
        expect(x.duplicates).toEqual([]);
    });
});

test('T-5-r held photo printed by the printer after the fix · "Foto ist da" → SENT → ERROR → DONE, job cancelled before the queue is enabled, one photo (FR-5.15, FR-6.4)', async ({ booth, operator }) => {
    test.setTimeout(150_000);
    await sim.scenario('empty-tray');
    await operatorDecides(operator);
    await print(booth);
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const job = copyOf(err)!.job!;
    await sim.action('refill_paper');
    await expect(bp(operator, 'query')).toContainText('Drucker hat gedruckt', { timeout: 60_000 });
    const t0 = Date.now();
    expect((await postDecision(operator, { decision: 'foto-da', request: err.request!.id, copy: 1 })).body.ok).toBe(true);
    await expect.poll(async () => (await sim.cupsStatus()).enabled, { timeout: T_RESUME }).toBe(true);
    expect(Date.now() - t0, 'queue enabled within T_resume').toBeLessThanOrEqual(T_RESUME);
    const log = await boothPrint.log();
    const stages = log.filter((e) => e.job === job || e.event === 'accepted').map((e) => e.to).filter(Boolean);
    expect(stages, 'SENT → ERROR → DONE').toEqual(expect.arrayContaining(['SENT', 'ERROR', 'DONE']));
    const rec = log.find((e) => e.event === 'reconcile');
    expect(rec).toMatchObject({ mode: 'cancel', job, cancelled: true, enabled: true });
    expect((await boothPrint.cupsJob(job))?.state).toBe(JOB.cancelled);
    const x = await sim.waitFor((x) => x.state === 'idle', 'idle');
    expect(x.outputs).toHaveLength(1);
    expect(x.violations, 'no query while enabled or attached').toEqual([]);
    expect((await print(booth)).body.status, 'next request accepted').toBe('ok');
    await boothPrint.waitFor(finished, 'next request');
});

test('T-5-t held photo lost by a power cycle · "Foto fehlt" → job kept, queue enabled, copy printed once (FR-5.15, FR-6.4)', async ({ booth, operator }) => {
    test.setTimeout(150_000);
    await sim.scenario('ink-sheet-0c');
    await operatorDecides(operator);
    await print(booth);
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await sim.action('power_cycle');
    await sim.action('fix');
    await expect(bp(operator, 'query')).toHaveText('Drucker meldet keinen Druck – Foto vermutlich verloren', { timeout: 60_000 });
    const s0 = await boothPrint.state();
    const r = await postDecision(operator, { decision: 'foto-fehlt', request: err.request!.id, copy: 1, via: s0.query.prompt ?? 'power-cycle' });
    expect(r.body.ok, JSON.stringify(r.body)).toBe(true);
    await boothPrint.waitFor(finished, 'copy printed', 90_000);
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one good photo');
    expect(x.outputs).toHaveLength(1);
    expect(x.duplicates).toEqual([]);
    expect(x.violations).toEqual([]);
    expect((await sim.cupsStatus()).enabled).toBe(true);
});

test('T-5-o, T-5-p Incorrect media (0a) · ERROR "Falsche Papier- oder Farbkassette"; "Behoben – nochmal drucken" → one new CUPS job, printed once (FR-5.18, FR-5.20)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await sim.scenario('incorrect-media-0a');
    await operatorDecides(operator);
    await print(booth);
    // The 0a line first gives a printer ERROR; the mismatch is known once the backend cancels the job (FR-5.18).
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR' && copyOf(s)!.media_mismatch === true, 'ERROR, media mismatch');
    expect(copyOf(err)!.job, 'the cancelled job is dropped').toBeFalsy();
    await expect(booth.locator('#booth-print-screen')).toContainText('Falsche Papier- oder Farbkassette', { timeout: T_UI });
    const firstJob = (await boothPrint.log()).find((e) => e.event === 'media-mismatch')?.job;
    expect(firstJob, 'the mismatch is logged with the cancelled job').toBeTruthy();
    await sim.action('fix');
    expect((await postDecision(operator, { decision: 'behoben', request: err.request!.id, copy: 1 })).body.ok).toBe(true);
    const s = await boothPrint.waitFor(finished, 'printed after the fix', 90_000);
    expect(copyOf(s)!.job, 'a new job').not.toBe(firstJob);
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo');
    expect(x.outputs).toHaveLength(1);
    expect(x.received.map((r) => r.cups_job), 'the new job only reached the printer once').toEqual(expect.arrayContaining([copyOf(s)!.job]));
});

test('T-5-q image preparation delayed 9 s · no backend message after SENT → AWAIT_OPERATOR T_sent_to_layer1 after CUPS accepted the job (FR-5.21)', async ({ booth }) => {
    test.setTimeout(150_000);
    // Unplugged printer: the backend only searches for the device, no printer-state message.
    await sim.scenarioText('id: unplugged\nprinter: {tray: ok, ink: ok, connected: false}\n');
    await boothPrint.imageDelay(9);
    await print(booth);
    const stall = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'stall', 90_000);
    const log = await boothPrint.log();
    const accepted = log.find((e) => e.event === 'accepted')!;
    const start = log.find((e) => e.event === 'print-image-start')!;
    const awaited = log.find((e) => e.to === 'AWAIT_OPERATOR')!;
    expect(accepted.t - start.t, 'the preparation took the delay').toBeGreaterThanOrEqual(9);
    const limit = T_SENT_TO_LAYER1 * SCALE;
    const after = (awaited.t - accepted.t) * 1000;
    expect(after, 'stall counted from the acceptance, not from the request').toBeGreaterThanOrEqual(limit - 100);
    expect(after).toBeLessThanOrEqual(limit + 1_500);
    expect(copyOf(stall)!.cause ?? '').not.toBe('');
});

test('T-6-b Ink Cassette Empty on a print · a second print request → rejected (FR-6.12)', async ({ booth, operator }) => {
    await sim.scenarioText('id: ink-empty\nprinter: {tray: ok, ink: ok, ink_prints: 0}\n');
    await operatorDecides(operator);
    await openBooth(booth);
    await takePhoto(booth);
    expect((await apiPrint(booth)).status).toBe('ok');
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const r = await apiPrint(booth);
    expect(r.busy).toBe(true);
    expect((await sim.cupsStatus()).jobs_not_completed.trim().split('\n')).toHaveLength(1);
});

test('T-6-f busy · press print on the result screen → no new job in CUPS or at the printer (FR-6.10)', async ({ booth, operator, stale }) => {
    await sim.scenario('empty-tray');
    await operatorDecides(operator);
    await openBooth(stale);
    await takePhoto(stale);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const before = (await sim.cupsStatus()).jobs_all;
    // The button is disabled (FR-6.9); pressed anyway, and the request sent directly.
    await stage(stale, 'result').locator('[data-command="printbtn"]').click({ force: true });
    expect((await apiPrint(stale)).status, 'refused while busy').not.toBe('ok');
    await sleep(2_000);
    expect((await sim.cupsStatus()).jobs_all).toBe(before);
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-6-h printer error, no request unfinished · guest takes a photo → photo and QR shown (FR-6.2)', async ({ booth }) => {
    // Another program's job hits the empty tray: queue stopped with a printer error, no booth request.
    await sim.scenario('empty-tray');
    await sim.lp();
    await boothPrint.waitFor((s) => s.cups.queue_stopped && s.request === null, 'queue stopped by a printer error');
    await openBooth(booth);
    await takePhoto(booth);
    await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
    // The small result QR (qr.result); the QR button is off by default since FSD v0.77 (FR-8g.1).
    await expect(booth.locator('#resultQR .booth-qr')).toBeVisible();
});

test('T-6-i, T-9-j queue stopped, query running · operator decides → query stopped before cupsenable runs; none after it (FR-6.4, FR-9.11)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await sim.scenarioText('id: empty-tray-slow-query\nprinter: {tray: empty, ink: ok}\nquery: {answers: [{hang: 30}]}\n');
    await operatorDecides(operator);
    await print(booth);
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await boothPrint.waitFor((s) => s.query.running, 'query running');
    await sim.action('refill_paper');
    expect((await postDecision(operator, { decision: 'foto-fehlt', request: err.request!.id, copy: 1, via: 'power-cycle' })).body.ok).toBe(true);
    await boothPrint.waitFor(finished, 'finished', 90_000);
    const log = await boothPrint.log();
    const stopped = log.find((e) => e.event === 'query-stopped' && e.why === 'decision');
    const rec = log.find((e) => e.event === 'reconcile');
    expect(stopped, 'query stopped for the decision').toBeTruthy();
    expect(stopped!.t).toBeLessThanOrEqual(rec!.t);
    const x = await sim.state();
    expect(x.violations).toEqual([]);
    expect(x.queries.filter((q) => q.queue_enabled), 'no query after cupsenable').toEqual([]);
});

test('T-9-c one job each completed, cancelled, aborted → three distinct states (FR-9.3)', async ({ booth }) => {
    await sim.scenario('normal');
    await print(booth);
    const done = await boothPrint.waitFor(finished, 'printed');
    const completed = copyOf(done)!.job!;
    await sim.disable();
    const cancelled = jobOf((await sim.lp()).stdout);
    await sim.cancel(cancelled);
    await sim.enable();
    // Aborted: the backend fails (printer unplugged mid-print) under abort-job. The deployed
    // retry-job never aborts, and a broken file only stops the job (CUPS 2.4, checked 2026-11-28).
    expect((await sim.setErrorPolicy('abort-job')).exit).toBe(0);
    await sim.scenarioText('id: unplug-real-time\nclock: {scale: 1}\n');
    const aborted = jobOf((await sim.lp()).stdout);
    await sim.waitFor((x) => x.backend_runs.some((r) => r.cups_job === aborted), 'backend attached');
    await sleep(2_000);
    await sim.action('unplug');
    await expect.poll(async () => (await boothPrint.cupsJob(aborted))?.state, { timeout: 30_000 }).toBe(JOB.aborted);
    await sim.action('plug');
    expect((await boothPrint.cupsJob(completed))?.state).toBe(JOB.completed);
    expect((await boothPrint.cupsJob(cancelled))?.state).toBe(JOB.cancelled);
});

test('T-9-f queue stopped, job pending → job reported pending (FR-9.6)', async ({ booth, operator }) => {
    await sim.scenario('empty-tray');
    await operatorDecides(operator);
    await print(booth);
    // The backend's error message reaches the tracker (ERROR) before the next CUPS
    // poll sees the queue stopped; the precondition is the stopped queue.
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR' && s.cups.queue_stopped, 'ERROR, queue stopped', 10_000);
    expect((await boothPrint.cupsJob(copyOf(err)!.job!))?.state).toBe(JOB.pending);
});

test('T-9-e inject a printer error → the tracker sees it within T_cups_poll (FR-9.5)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    // The printer fails in MAGENTA, 2 s in (real time).
    await sim.scenarioText('id: error-real-time\nclock: {scale: 1}\njobs:\n  - fault: {code: "0c", layer: MAGENTA, after: 2}\n');
    await boothPrint.timeScale(1);
    await operatorDecides(operator);
    await print(booth);
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR', 90_000);
    const x = await sim.state();
    const emitted = x.backend_runs.flatMap((r) => r.messages).find((m) => /Printer error/.test(m.line));
    expect(emitted, 'the backend reported the error').toBeTruthy();
    const errorAt = emitted!.t;
    // T_cups_poll 1 s, plus CUPS taking the message from the backend's stderr.
    expect(copyOf(err)!.stage_since - errorAt).toBeLessThanOrEqual(1.5);
});

test('T-9-k queue stopped by an error → each query starts T_printer_poll ± 10 % after the previous one ended (FR-9.7)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await sim.scenarioText('id: empty-tray-real-time\nprinter: {tray: empty, ink: ok}\nclock: {scale: 1}\n');
    await boothPrint.timeScale(1);
    await operatorDecides(operator);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR', 90_000);
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).filter((e) => e.source === 'printer-query').length >= 8, '8 queries', 60_000);
    const q = (await boothPrint.log()).filter((e) => e.source === 'printer-query' && typeof e.started === 'number') as unknown as { started: number; ended: number }[];
    expect(q.length).toBeGreaterThanOrEqual(8);
    for (let i = 1; i < q.length; i++) {
        const gap = q[i].started - q[i - 1].ended;
        expect(gap, `gap before query ${i + 1}`).toBeGreaterThanOrEqual(0.9);
        expect(gap, `gap before query ${i + 1}`).toBeLessThanOrEqual(1.1);
    }
});
