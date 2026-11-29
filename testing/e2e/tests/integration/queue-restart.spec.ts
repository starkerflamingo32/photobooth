// The stopped queue (FR-6.11, FR-6.18, FR-12b.43) and booth-printd restarts
// (FR-5.13, FR-12b.36, FR-12b.10) against booth-printd, real CUPS and the
// simulated SELPHY. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { openBooth, printFromResult, takePhoto } from '../../lib/booth';
import { bp, openPrinterPage, postDecision, postRelease, setAutoResume } from '../../lib/printer-page';

const T_UI = 2_000;
const T_BACKEND_GONE = 35_000;
const REAL_TIME = 'id: normal-real-time\nprinter: {tray: ok, ink: ok}\nclock: {scale: 1}\n';
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finished' || s.request?.phase === 'finishing';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function print(booth: Page) {
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
}

/** Paper Feed (02) with the operator deciding: auto-resume off. */
async function toPaperFeed(booth: Page, operator: Page) {
    await sim.scenario('empty-tray');
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await print(booth);
    return boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
}

test('T-6-p, T-12b-av queue stopped, no request, a job left in CUPS · tap "Warteschlange freigeben", cancel, then confirm → job cancelled, queue enabled, guests print again (FR-6.18, FR-12b.43)', async ({ booth, operator }) => {
    await sim.scenario('normal');
    await openPrinterPage(operator);
    await sim.disable();
    const lp = await sim.lp();
    const job = Number(/selphy-(\d+)/.exec(lp.stdout)?.[1]);
    expect(job, 'job left in the stopped queue: ' + lp.stdout).toBeGreaterThan(0);
    await expect(bp(operator, 'queue')).toBeVisible({ timeout: T_UI + 1_000 });
    await expect(bp(operator, 'release-btn')).toBeVisible();
    expect((await boothPrint.state()).busy, 'guests cannot print while stopped').toBe(true);

    // Nothing is sent on the tap or on "Abbrechen".
    await bp(operator, 'release-btn').click();
    await expect(bp(operator, 'release-confirm')).toBeVisible();
    await expect(bp(operator, 'release-confirm')).toContainText('Warteschlange freigeben? Aufträge, die noch in der Warteschlange stehen, werden gelöscht.');
    await bp(operator, 'release-no').click();
    await expect(bp(operator, 'release-confirm')).toBeHidden();
    await expect(bp(operator, 'release-btn')).toBeVisible();
    expect((await boothPrint.log()).filter((e) => String(e.event).startsWith('queue-release'))).toEqual([]);
    expect((await sim.cupsStatus()).enabled).toBe(false);

    await bp(operator, 'release-btn').click();
    await bp(operator, 'release-yes').click();
    await expect(bp(operator, 'release')).toBeHidden({ timeout: T_UI });
    await expect(bp(operator, 'queue')).toBeHidden({ timeout: T_UI });
    const cups = await sim.cupsStatus();
    expect(cups.enabled).toBe(true);
    expect(cups.jobs_not_completed.trim(), 'the left job is gone').toBe('');
    const rel = (await boothPrint.log()).filter((e) => e.event === 'queue-release');
    expect(rel).toHaveLength(1);
    expect(rel[0]).toMatchObject({ source: 'operator', cancelled: [job], enabled: true });
    await sleep(3_000);
    expect((await sim.state()).received, 'the left job was not printed').toHaveLength(0);

    await print(booth);
    await boothPrint.waitFor(finished, 'guest print after the release');
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo out');
    expect(x.received).toHaveLength(1);
});

test('T-6-q Paper Feed (02), copy waits · POST a queue release → refused, logged; queue stays stopped (FR-6.18)', async ({ booth, operator }) => {
    const err = await toPaperFeed(booth, operator);
    await expect(bp(operator, 'release')).toBeHidden();
    const r = await postRelease(operator);
    expect(r.body.ok).toBe(false);
    expect((await boothPrint.log()).filter((e) => e.event === 'queue-release-refused')).toHaveLength(1);
    const cups = await sim.cupsStatus();
    expect(cups.enabled).toBe(false);
    expect(cups.jobs_not_completed).toContain('selphy-' + copyOf(err)!.job);
    expect(copyOf(await boothPrint.state())!.stage).toBe('ERROR');
});

test('T-6-k queue stopped by the simulated backend · wait 5 min → queue stays stopped until the operator decides (FR-6.11)', async ({ booth, operator }) => {
    test.setTimeout(480_000);
    const err = await toPaperFeed(booth, operator);
    const end = Date.now() + 5 * 60_000;
    while (Date.now() < end) {
        expect((await sim.cupsStatus()).enabled, 'queue re-enabled without a decision').toBe(false);
        await sleep(15_000);
    }
    expect((await sim.cupsStatus()).enabled).toBe(false);
    expect((await boothPrint.log()).filter((e) => e.event === 'reconcile')).toEqual([]);
    // The operator decides: now the booth re-enables it.
    await sim.action('refill_paper');
    expect((await postDecision(operator, { decision: 'foto-da', request: err.request!.id, copy: 1 })).body.ok).toBe(true);
    await expect.poll(async () => (await sim.cupsStatus()).enabled, { timeout: 10_000 }).toBe(true);
});

test('T-5-k, T-9-q job pending in CUPS · restart booth-printd → AWAIT_OPERATOR, queue stays disabled; no printer query until T_backend_gone after the stop (FR-5.13, FR-9.15)', async ({ booth, operator }) => {
    test.setTimeout(180_000);
    await sim.scenarioText(REAL_TIME);
    await boothPrint.timeScale(1);
    await print(booth);
    const running = await boothPrint.waitFor((s) => ['FEEDING', 'LAYER_1'].includes(copyOf(s)?.stage ?? ''), 'printing');
    const job = copyOf(running)!.job!;
    const s = await boothPrint.restart();
    expect(copyOf(s)?.stage).toBe('AWAIT_OPERATOR');
    expect(s.busy).toBe(true);
    expect((await sim.cupsStatus()).enabled, 'disabled at the restart').toBe(false);
    const wait = (await boothPrint.log()).find((e) => e.event === 'query-wait-backend');
    expect(wait, 'the wait for the stopped backend is logged').toMatchObject({ why: 'restart', jobs: [job] });
    const disabled = (await boothPrint.log()).find((e) => e.event === 'queue-disabled' && e.reason === 'restart');
    expect(Number(wait!.until) - disabled!.t).toBeGreaterThanOrEqual(T_BACKEND_GONE / 1000 - 0.1);
    // The printer finishes the job it has; the queue still stays disabled.
    await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'job printed', 120_000);
    await sleep(3_000);
    expect((await sim.cupsStatus()).enabled, 'queue stays disabled until the operator decides').toBe(false);
    expect(copyOf(await boothPrint.state())!.stage).toBe('AWAIT_OPERATOR');
    await openPrinterPage(operator);
    expect((await postDecision(operator, { decision: 'foto-da', request: s.request!.id, copy: 1 })).body.ok).toBe(true);
    await expect.poll(async () => (await sim.cupsStatus()).enabled, { timeout: 10_000 }).toBe(true);
    const x = await sim.state();
    expect(x.received.map((r) => r.cups_job)).toEqual([job]);
    expect(x.queries.length, 'queries ran once the backend was gone').toBeGreaterThan(0);
    expect(Math.min(...x.queries.map((q) => q.t)), 'first query').toBeGreaterThanOrEqual(Number(wait!.until) - 0.05);
});

test('T-12b-x auto-resume off · restart booth-printd → still off; the next error waits for the operator (FR-12b.36)', async ({ booth, operator }) => {
    test.setTimeout(150_000);
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    const s = await boothPrint.restart();
    expect(s.auto_resume).toBe(false);
    await operator.reload();
    await expect(bp(operator, 'auto-resume')).toHaveText('Automatisch fortsetzen: aus', { timeout: T_UI });

    await sim.scenario('empty-tray');
    await print(booth);
    const err = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.source === 'printer-query'), 'query evidence');
    // The printer prints the held photo by itself: clean evidence, but the switch is off.
    await sim.action('refill_paper');
    await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'held photo printed');
    await sleep(5_000);
    const later = copyOf(await boothPrint.state())!;
    expect(later.stage, 'no automatic decision').toBe('ERROR');
    expect(later.decision).toBeNull();
    expect((await postDecision(operator, { decision: 'foto-da', request: err.request!.id, copy: 1 })).body.ok).toBe(true);
    await boothPrint.waitFor(finished, 'finished by the operator');
});

test('T-12b-am two requests, one with an operator decision · restart booth-printd → request list empty; both requests still in the log (FR-12b.10)', async ({ booth, operator }) => {
    test.setTimeout(150_000);
    await sim.scenario('normal');
    await print(booth);
    const first = await boothPrint.waitFor((s) => s.request?.phase === 'finished', 'request 1');
    const err = await toPaperFeed(booth, operator);
    await sim.action('refill_paper');
    // Loading the scenario reset the simulator's logs: the held photo is its first output.
    await sim.waitFor((x) => x.outputs.length === 1, 'held photo printed');
    expect((await postDecision(operator, { decision: 'foto-da', request: err.request!.id, copy: 1 })).body.ok).toBe(true);
    await boothPrint.waitFor((s) => s.request?.phase === 'finished', 'request 2');
    await expect(bp(operator, 'history').locator('li')).toHaveCount(2, { timeout: T_UI });

    const s = await boothPrint.restart();
    expect(s.history).toEqual([]);
    await operator.reload();
    await expect(bp(operator, 'stage')).not.toHaveText('…');
    await expect(bp(operator, 'history').locator('li'), 'empty list').toHaveText(['Noch keine'], { timeout: T_UI });
    const log = await boothPrint.log();
    const requests = log.filter((e) => e.event === 'request').map((e) => e.request);
    expect(requests, 'both requests in the log').toEqual([first.request!.id, err.request!.id]);
    expect(log.some((e) => e.event === 'decision' && e.request === err.request!.id && e.decision === 'foto-da'), 'the decision in the log').toBe(true);
    expect(log.some((e) => e.event === 'service-start'), 'the restart in the log').toBe(true);
});
