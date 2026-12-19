// The print log (FR-14.1, FR-14.2) and the operator login (FR-12b.14, FR-12b.33,
// NFR-15.2) against booth-printd, real CUPS and the simulated SELPHY. Test IDs
// are the test plan's.
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState, type LogEntry } from '../../lib/booth-print';
import { login, openBooth, printFromResult, resultPhoto, takePhoto, withLogin, withMaxMulti } from '../../lib/booth';
import { bp, openPrinterPage, postDecision, setAutoResume } from '../../lib/printer-page';

const HOUR = 3600;
const SOURCES = ['cups', 'backend', 'printer-query', 'operator', 'timeout'];
const finished = (s: BoothState) => s.request?.phase === 'finished' || s.request?.phase === 'finishing';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

/**
 * FR-14.2, the counting rules of the User Manual ("After the event"), from
 * print.log lines alone: requested = the copies of every `request`; printed =
 * every change to `DONE`; failed = every "Foto fehlt" decision (an attempt
 * that gave no photo and was sent again) and every copy ended `CANCELLED`.
 */
function countFromLog(log: LogEntry[]) {
    return {
        requested: log.filter((e) => e.event === 'request').reduce((n, e) => n + Number(e.copies), 0),
        printed: log.filter((e) => e.to === 'DONE').length,
        failed: log.filter((e) => (e.event === 'decision' && e.decision === 'foto-fehlt') || e.to === 'CANCELLED').length,
    };
}

/**
 * The same counts by the User Manual's own recipe (§7 "After the event"): its ```sh block that starts with
 * `jq -s`, run as written with jq, in a folder holding these lines as data/booth-print/print.log (staff run it
 * in the Photobooth folder). A change of the log format or of the recipe that breaks it fails T-14-b.
 */
function countByManual(log: LogEntry[]) {
    const manual = readFileSync('/work/User-Manual.md', 'utf8');
    const recipe = [...manual.matchAll(/^```sh\n(jq -s [\s\S]*?)^```$/gm)].map((m) => m[1]);
    expect(recipe, "one jq recipe in the User Manual's §7").toHaveLength(1);
    const dir = mkdtempSync(join(tmpdir(), 'manual-count-'));
    mkdirSync(join(dir, 'data/booth-print'), { recursive: true });
    writeFileSync(join(dir, 'data/booth-print/print.log'), log.map((e) => JSON.stringify(e)).join('\n') + '\n');
    return JSON.parse(execFileSync('sh', ['-c', recipe[0]], { cwd: dir, encoding: 'utf8' }));
}

async function printCopies(booth: Page, copies: number) {
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    const r = (await booth.evaluate(`(async () => {
        const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '${copies}', [csrf.key]: csrf.token });
        return (await fetch('/api/print.php?' + q.toString())).json();
    })()`)) as { status: string };
    expect(r.status).toBe('ok');
}

async function operatorState(page: Page): Promise<{ operator: boolean }> {
    return (await page.evaluate(`(async () => (await fetch('/api/booth/state.php')).json())()`)) as { operator: boolean };
}

test('T-14-a, T-14-b 2 copies, copy 1 Paper Feed (02), "Foto fehlt" from phone A, phone B 1 s later, then one clean print and a restart → every event logged with time, job, copy k/N and source; counts from the log alone, also by the User Manual\'s jq recipe: 3 requested, 3 printed, 1 failed (FR-14.1, FR-14.2)', async ({ booth, operator, operator2, admin }) => {
    test.setTimeout(300_000);
    await sim.scenario('empty-tray');
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await openPrinterPage(operator2);
    let id = '';
    await withMaxMulti(admin, 2, async () => {
        await printCopies(booth, 2);
        const err = await boothPrint.waitFor((s) => s.request?.copies[0]?.stage === 'ERROR', 'copy 1 ERROR');
        id = err.request!.id;
        await boothPrint.waitFor((s) => (s.request?.copies[0]?.evidence ?? []).some((e) => e.source === 'printer-query'), 'printer query result');
        // Switched off and on: the held photo is lost; then paper in. Nothing comes out by itself.
        await sim.action('power_cycle');
        await sim.action('refill_paper');
        const a = await postDecision(operator, { decision: 'foto-fehlt', request: id, copy: 1, via: 'power-cycle', browser: 'phone-a' });
        expect(a.body.ok).toBe(true);
        await sleep(1_000);
        const b = await postDecision(operator2, { decision: 'foto-da', request: id, copy: 1, browser: 'phone-b' });
        expect(b.body.ok, 'phone B too late').toBe(false);
        const s = await boothPrint.waitFor(finished, 'both copies finished', 150_000);
        expect(s.request!.copies.map((c) => c.stage)).toEqual(['DONE', 'DONE']);
    });
    expect((await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 2, 'two photos')).outputs).toHaveLength(2);

    // FR-14.1
    const log = (await boothPrint.log()).filter((e) => e.request === id);
    const listed = log.filter((e) => e.to || ['message', 'message-unknown', 'evidence', 'decision', 'decision-ignored', 'printer-error'].includes(e.event));
    for (const e of listed) {
        const what = JSON.stringify(e);
        expect(typeof e.t, what).toBe('number');
        expect(typeof e.time, what).toBe('string');
        expect(typeof e.job, 'job ID: ' + what).toBe('number');
        expect(String(e.copy), 'copy k/N: ' + what).toMatch(/^[12]\/2$/);
        expect(SOURCES, 'source: ' + what).toContain(e.source);
    }
    for (const k of ['1/2', '2/2']) {
        const chain = log.filter((e) => e.copy === k && e.to);
        expect(chain[0]?.from ?? null, 'copy ' + k + ' starts with its acceptance').toBeNull();
        for (let i = 1; i < chain.length; i++) {
            expect(chain[i].from, 'copy ' + k + ': no stage change missing before ' + JSON.stringify(chain[i])).toBe(chain[i - 1].to);
        }
        expect(chain.at(-1)?.to).toBe('DONE');
    }
    const copy1 = log.filter((e) => e.copy === '1/2' && e.to).map((e) => e.to);
    expect(copy1).toContain('ERROR');
    expect(log.filter((e) => e.event === 'printer-error').map((e) => [e.copy, e.text, e.source])).toEqual([['1/2', 'Paper Feed (02)', 'cups']]);
    expect(log.filter((e) => e.source === 'backend' && e.copy === '2/2').length, 'backend messages of copy 2').toBeGreaterThan(0);
    expect(log.filter((e) => e.event === 'evidence' && e.copy === '1/2').length, 'query results').toBeGreaterThan(0);
    const decisions = log.filter((e) => e.event === 'decision');
    expect(decisions.map((e) => [e.copy, e.decision, e.source])).toEqual([['1/2', 'foto-fehlt', 'operator']]);
    expect(String(decisions[0].browser)).toMatch(/^phone-a /);
    const ignored = (await boothPrint.log()).filter((e) => e.event === 'decision-ignored' && String(e.browser ?? '').startsWith('phone-b'));
    expect(ignored, 'phone B logged as ignored').toHaveLength(1);
    expect(ignored[0]).toMatchObject({ decision: 'foto-da', source: 'operator' });

    // FR-14.2: one clean single print, a restart, then only the log file.
    await sim.scenario('normal');
    await openBooth(booth);
    await takePhoto(booth);
    expect((await printFromResult(booth)).body.status).toBe('ok');
    await boothPrint.waitFor(finished, 'single print finished');
    await boothPrint.restart();
    const all = await boothPrint.log();
    expect(all.some((e) => e.event === 'service-start'), 'the restart is in the log').toBe(true);
    expect(countFromLog(all)).toEqual({ requested: 3, printed: 3, failed: 1 });
    expect(countByManual(all), "the User Manual's jq recipe").toEqual({ requested: 3, printed: 3, failed: 1 });
});

test('T-12b-d logged in · 24 h later (session file and cookie aged), open the printer status page → page shown, still logged in; at 49 h upstream\'s 48 h limit logs out (FR-12b.14)', async ({ admin, operator }) => {
    await withLogin(admin, async () => {
        await login(operator);
        await operator.goto('/printer/');
        await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
        const cookie = (await operator.context().cookies()).find((c) => c.name === 'PHPSESSID');
        expect(cookie, 'session cookie').toBeTruthy();
        expect(cookie!.expires - Date.now() / 1000, 'cookie lasts at least 24 h').toBeGreaterThan(24 * HOUR + 60);

        const aged = await boothPrint.ageSessions(24);
        expect(aged.aged).toBeGreaterThan(0);
        expect(aged.max_lifetime).toBeGreaterThan(24 * HOUR);
        await operator.context().addCookies([{ ...cookie!, expires: cookie!.expires - 24 * HOUR }]);
        await operator.goto('/printer/');
        await expect(operator).toHaveURL(/\/printer\/?$/);
        await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
        expect((await operatorState(operator)).operator, 'still logged in').toBe(true);

        // The method can tell: past upstream's 48 h the session is gone. Leave the page first: its own
        // poll would redirect to the login and abort the goto below (CI 74a198f9: ERR_ABORTED).
        await operator.goto('about:blank');
        await boothPrint.ageSessions(49);
        await operator.goto('/printer/');
        await expect(operator).toHaveURL(/\/login\/?/);
    });
});

test('T-12b-e logged in, printer status page open for 30 min (browser clock) → still logged in, page still updating; upstream\'s menu page logs out after 60 s (FR-12b.33)', async ({ admin, operator, booth }) => {
    test.setTimeout(150_000);
    await sim.scenario('normal');
    await withLogin(admin, async () => {
        await login(operator);
        await operator.clock.install();
        // The method can tell: the menu page's own timer logs out.
        await operator.goto('/login/');
        await operator.clock.fastForward(61_000);
        // logout.php, then upstream's start page.
        await operator.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 10_000 });
        await operator.waitForLoadState('load');
        expect((await operatorState(operator)).operator, 'logged out by the menu page').toBe(false);

        await login(operator);
        await operator.goto('/printer/');
        await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
        await operator.clock.fastForward('30:00');
        await operator.clock.resume();
        await operator.waitForTimeout(2_000);
        await expect(operator).toHaveURL(/\/printer\/?$/);
        expect((await operatorState(operator)).operator, 'still logged in').toBe(true);
        await openBooth(booth);
        await takePhoto(booth);
        expect((await printFromResult(booth)).body.status).toBe('ok');
        await expect(bp(operator, 'stage'), 'the page still updates').not.toHaveText('Kein Druckauftrag', { timeout: 15_000 });
    });
    // The runner has no session: it sees the full state only with the login off again (FR-12b.2).
    await boothPrint.waitFor(finished, 'print finished');
});

test('T-15-d second host on the booth network (the test runner, not localhost), no session · printer status page and a decision → login page; decision refused and logged with that address (NFR-15.2)', async ({ admin, operator, booth }) => {
    const t0 = Date.now() / 1000;
    await withLogin(admin, async () => {
        await operator.goto('/printer/');
        await expect(operator).toHaveURL(/\/login\/?/);
        await expect(operator.locator('[data-bp="stage"]')).toHaveCount(0);
        await openBooth(booth);
        const r = await postDecision(booth, { decision: 'foto-da', copy: 1, browser: 'second-host' });
        expect(r.status).toBe(403);
        expect(r.body.ok).toBe(false);
        const refused = (await boothPrint.log()).filter((e) => e.t >= t0 && e.event === 'operator-refused' && String(e.browser ?? '').startsWith('second-host'));
        expect(refused).toHaveLength(1);
        expect(refused[0].reason).toBe('not logged in');
        const ip = /^second-host (\S+)/.exec(String(refused[0].browser))?.[1] ?? '';
        expect(ip, 'the request came from another host').toMatch(/^\d+\.\d+\.\d+\.\d+$/);
        expect(ip).not.toMatch(/^127\./);
    });
});
