// Printer status page on the operator phone (FSD §12b) against booth-printd,
// real CUPS and the simulated SELPHY. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { adminSet, openBooth, printFromResult, resultPhoto, takePhoto, withMaxMulti } from '../../lib/booth';
import { bp, choice, openPrinterPage, postDecision, setAutoResume } from '../../lib/printer-page';

const T_UI = 2_000;
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const waitingErr = (s: BoothState) => copyOf(s)?.stage === 'ERROR';
const REAL_TIME = 'id: normal-real-time\nprinter: {tray: ok, ink: ok}\nclock: {scale: 1}\n';

/** Booth prints a fresh photo; the operator page is open with auto-resume off. */
async function printWithOperator(booth: Page, operator: Page, scenario: string | { text: string }) {
    if (typeof scenario === 'string') await sim.scenario(scenario);
    else await sim.scenarioText(scenario.text);
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
}

async function toError(booth: Page, operator: Page, scenario: string | { text: string } = 'empty-tray') {
    await printWithOperator(booth, operator, scenario);
    return boothPrint.waitFor(waitingErr, 'ERROR');
}

test('T-12b-c the menu shows "Drucker" next to gallery and admin panel; it opens the printer status page (FR-12b.13)', async ({ operator }) => {
    await operator.goto('/login/');
    const menu = operator.locator('a', { hasText: 'Drucker' });
    await expect(menu).toBeVisible();
    await expect(operator.locator('a', { hasText: /Admin/i }).first()).toBeVisible();
    await expect(operator.locator('a', { hasText: /Galerie|Gallery/i }).first()).toBeVisible();
    await menu.click();
    await expect(operator).toHaveURL(/\/printer\/?$/);
    await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
});

test('T-12b-ao the menu link opens the menu, session still valid (FR-12b.15)', async ({ operator }) => {
    await openPrinterPage(operator);
    await bp(operator, 'menu').click();
    await expect(operator).toHaveURL(/\/login\/?$/);
    await expect(operator.locator('a', { hasText: 'Drucker' })).toBeVisible();
});

test('T-12b-w fresh install: the switch "Automatisch fortsetzen" is shown and on (FR-12b.21)', async ({ operator }) => {
    await openPrinterPage(operator);
    const sw = bp(operator, 'auto-resume');
    await expect(sw).toHaveText('Automatisch fortsetzen: an');
    await expect(sw).toHaveAttribute('aria-pressed', 'true');
});

test('T-12b-z, T-12b-aa switch off on phone A, on on phone B: logged with time and browser; the other page follows within T_ui (FR-12b.38, FR-12b.39)', async ({ operator, operator2 }) => {
    const t0 = Date.now() / 1000;
    await openPrinterPage(operator);
    await openPrinterPage(operator2);
    await bp(operator, 'auto-resume').click();
    await expect(bp(operator2, 'auto-resume')).toHaveText('Automatisch fortsetzen: aus', { timeout: T_UI });
    await bp(operator2, 'auto-resume').click();
    await expect(bp(operator, 'auto-resume')).toHaveText('Automatisch fortsetzen: an', { timeout: T_UI });
    const log = await boothPrint.log();
    const changes = log.filter((e) => e.t >= t0 && e.event === 'auto-resume' && String(e.browser ?? '').startsWith('b-'));
    expect(changes.map((e) => e.on)).toEqual([false, true]);
    expect(new Set(changes.map((e) => String(e.browser).split(' ')[0])).size, 'two browsers').toBe(2);
    for (const c of changes) expect(typeof c.t).toBe('number');
});

test('T-12b-l, T-12b-u printing: no decisions offered; never a cancel or enable button (FR-12b.4, FR-12b.12)', async ({ booth, operator }) => {
    await boothPrint.timeScale(1);
    await printWithOperator(booth, operator, { text: REAL_TIME });
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_1' || copyOf(s)?.stage === 'LAYER_2', 'printing', 60_000);
    await expect(bp(operator, 'decide')).toBeHidden();
    await expect(operator.getByRole('button', { name: /abbrechen|cancel|freigeben|enable|fortsetzen$/i })).toHaveCount(0);
});

test('T-12b-f, T-12b-h, T-12b-r copy 2 of 3: stage and count, last backend message, updates within T_ui without reload (FR-12b.3, FR-12b.27, FR-12b.6)', async ({ booth, operator, admin }) => {
    test.setTimeout(240_000);
    await sim.scenarioText(REAL_TIME);
    await boothPrint.timeScale(1);
    await withMaxMulti(admin, 3, async () => {
        await openPrinterPage(operator);
        await openBooth(booth);
        await takePhoto(booth);
        const name = await resultPhoto(booth);
        const r = (await booth.evaluate(`(async () => {
            const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '3', [csrf.key]: csrf.token });
            return (await fetch('/api/print.php?' + q.toString())).json();
        })()`)) as { status: string };
        expect(r.status).toBe('ok');
        const url = operator.url();
        const s = await boothPrint.waitFor((s) => s.request?.copies.length === 2 && copyOf(s)?.stage === 'LAYER_2', 'copy 2 in LAYER_2', 150_000);
        const since = copyOf(s)!.stage_since * 1000;
        await expect(bp(operator, 'stage')).toHaveText('Magenta wird gedruckt (2/4)', { timeout: T_UI });
        expect(Date.now() - since).toBeLessThanOrEqual(T_UI + 500);
        await expect(bp(operator, 'copies')).toHaveText('Kopie 2 von 3');
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_3', 'LAYER_3', 30_000);
        await expect(bp(operator, 'message')).toHaveText('Letzte Druckermeldung: Printer state: Printing CYAN', { timeout: T_UI });
        expect(operator.url(), 'no reload').toBe(url);
    });
});

test('T-12b-k, T-12b-j Paper Feed (02): "Foto ist da" and "Foto fehlt", raw text, queue stopped; gone after the decision (FR-12b.4, FR-12b.26, FR-12b.29)', async ({ booth, operator }) => {
    await toError(booth, operator);
    await expect(choice(operator, 'foto-da')).toBeVisible({ timeout: T_UI });
    await expect(choice(operator, 'foto-fehlt')).toBeVisible();
    await expect(choice(operator, 'behoben')).toBeHidden();
    await expect(bp(operator, 'raw')).toHaveText('Paper Feed (02)');
    await expect(bp(operator, 'stage')).toHaveText('Papier leer oder Papiereinzug gestört');
    await expect(bp(operator, 'hint')).toContainText('Anzahl am Handy eingeben');
    await expect(bp(operator, 'queue')).toHaveText('Druckwarteschlange angehalten');
    await choice(operator, 'foto-da').click();
    await bp(operator, 'confirm-yes').click();
    await expect(bp(operator, 'queue')).toBeHidden({ timeout: T_UI + 2_000 });
    await expect(bp(operator, 'decide')).toBeHidden();
});

test('T-12b-k Incorrect media (0a): only "Behoben – nochmal drucken" (FR-12b.4)', async ({ booth, operator }) => {
    await toError(booth, operator, 'incorrect-media-0a');
    await expect(choice(operator, 'behoben')).toBeVisible({ timeout: T_UI });
    await expect(choice(operator, 'foto-da')).toBeHidden();
    await expect(choice(operator, 'foto-fehlt')).toBeHidden();
});

test('T-12b-m a tap sends nothing; the confirmation names the copy and sends it (FR-12b.25)', async ({ booth, operator }) => {
    await toError(booth, operator);
    let posts = 0;
    operator.on('request', (r) => { if (r.url().includes('/api/booth/decide.php')) posts++; });
    await choice(operator, 'foto-da').click();
    await expect(bp(operator, 'confirm-text')).toHaveText('Kopie 1 von 1: Foto ist da – bestätigen?');
    await operator.waitForTimeout(1_000);
    expect(posts).toBe(0);
    expect(copyOf(await boothPrint.state())?.stage).toBe('ERROR');
    await bp(operator, 'confirm-yes').click();
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE' || s.request?.phase !== 'printing', 'decision applied');
    expect(posts).toBe(1);
    expect(copyOf(await boothPrint.state())?.decision).toBe('foto-da');
});

test('T-12b-o, T-12b-p, T-12b-q two phones: the first decision wins, the second is logged as ignored, all pages show it (FR-12b.18, FR-12b.34, FR-12b.35)', async ({ booth, operator, operator2, stale }) => {
    await toError(booth, operator);
    await openPrinterPage(operator2);
    await openPrinterPage(stale);
    await choice(operator, 'foto-da').click();
    await choice(operator2, 'foto-fehlt').click();
    await expect(bp(operator2, 'confirm')).toBeVisible();
    await bp(operator, 'confirm-yes').click();
    await operator2.waitForTimeout(1_000);
    // Phone B sends its decision 1 s later, from the confirmation it still had open.
    const s0 = await boothPrint.state();
    const late = await postDecision(operator2, { decision: 'foto-fehlt', request: s0.request!.id, copy: 1, via: 'power-cycle', browser: 'phone-b' });
    expect(late.body.ok).toBe(false);
    expect(late.body.decided).toBe('foto-da');
    for (const p of [operator2, stale]) {
        await expect(bp(p, 'decided')).toHaveText('Bereits entschieden: Foto ist da', { timeout: T_UI });
        await expect(bp(p, 'decide')).toBeHidden();
    }
    const s = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
    expect(copyOf(s)?.decision).toBe('foto-da');
    const x = await sim.state();
    expect(x.received, 'job not resent').toHaveLength(1);
    const ignored = (await boothPrint.log()).filter((e) => e.event === 'decision-ignored' && e.browser && String(e.browser).startsWith('phone-b'));
    expect(ignored.length).toBeGreaterThanOrEqual(1);
});

test('T-12b-s, T-12b-t connection lost: "Keine Verbindung zur Booth" within T_ui, no decisions until fresh data (FR-12b.7, FR-12b.30)', async ({ booth, operator }) => {
    await toError(booth, operator);
    await expect(choice(operator, 'foto-da')).toBeVisible();
    let held = true;
    await operator.route('**/api/booth/state.php*', async (route) => {
        if (held) await route.abort('internetdisconnected');
        else await route.continue();
    });
    const cut = Date.now();
    await expect(bp(operator, 'offline')).toHaveText('Keine Verbindung zur Booth', { timeout: T_UI });
    expect(Date.now() - cut).toBeLessThanOrEqual(T_UI);
    await expect(bp(operator, 'decide')).toBeHidden();
    held = false;
    await expect(bp(operator, 'offline')).toBeHidden({ timeout: T_UI });
    await expect(choice(operator, 'foto-da')).toBeVisible();
});

test('T-12b-ab, T-12b-ae error still active: "Foto fehlt" shows the power-cycle prompt; closing it leaves the copy (FR-12b.22, FR-12b.23)', async ({ booth, operator }) => {
    await toError(booth, operator);
    await boothPrint.waitFor((s) => s.query.prompt === 'power-cycle' && s.query.last !== null, 'query: error still active');
    await expect(bp(operator, 'decide')).toHaveAttribute('data-prompt', 'power-cycle', { timeout: 2_000 });
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm-text')).toHaveText('Der Drucker hat das Foto vielleicht noch und druckt es nach dem Beheben. Bitte Drucker aus- und wieder einschalten.');
    await expect(bp(operator, 'confirm-yes')).toHaveText('Drucker wurde aus- und eingeschaltet – Foto fehlt bestätigen');
    await bp(operator, 'confirm-no').click();
    await expect(bp(operator, 'confirm')).toBeHidden();
    await operator.waitForTimeout(1_500);
    const s = await boothPrint.state();
    expect(copyOf(s)?.stage).toBe('ERROR');
    expect(copyOf(s)?.decisions ?? []).toHaveLength(0);
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-12b-ad power-cycle prompt confirmed: "Foto fehlt" applied, copy resent once (FR-12b.23)', async ({ booth, operator }) => {
    await toError(booth, operator, 'ink-sheet-0c');
    await boothPrint.waitFor((s) => s.query.prompt === 'power-cycle' && s.query.last !== null, 'query result');
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm-yes')).toHaveText('Drucker wurde aus- und eingeschaltet – Foto fehlt bestätigen');
    await sim.action('fix');
    await sim.action('power_cycle');
    await bp(operator, 'confirm-yes').click();
    const s = await boothPrint.waitFor((s) => copyOf(s)?.decision === 'foto-fehlt', 'decision applied');
    const d = copyOf(s)!.decisions.at(-1)!;
    expect(d.power_cycle_confirmed).toBe(true);
    await boothPrint.waitFor((s) => s.request?.phase === 'finished' || s.request?.phase === 'finishing', 'resent copy printed', 60_000);
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo');
    expect(x.received).toHaveLength(2);
});

test('T-12b-ac, T-12b-ar after a power cycle (unreachable, then Idle): "Foto fehlt" gets the normal confirmation, copy resent once (FR-12b.22, FR-12b.40)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await toError(booth, operator, 'ink-sheet-0c');
    await sim.action('fix');
    await sim.action('unplug');
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).some((e) => e.text.includes('printer not found')), 'unreachable seen');
    await sim.action('power_cycle');
    await sim.action('plug');
    await boothPrint.waitFor((s) => s.query.prompt === 'confirm', 'Idle after the power cycle');
    await expect(bp(operator, 'decide')).toHaveAttribute('data-prompt', 'confirm', { timeout: 2_000 });
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm-text')).toHaveText('Kopie 1 von 1: Foto fehlt – nochmal drucken?');
    await bp(operator, 'confirm-yes').click();
    await boothPrint.waitFor((s) => s.request?.phase === 'finished' || s.request?.phase === 'finishing', 'resent copy printed', 60_000);
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo');
    expect(x.received).toHaveLength(2);
});

const HOLDS_PHOTO = 'id: empty-tray-slow-self-print\nprinter: {tray: empty}\ntiming: {resume_after: {"02": 250}}\n';

test('T-12b-aq, T-12b-as wait prompt during the self-print delay; "Abbrechen und warten", the printer prints the held photo, one photo (FR-12b.40, FR-12b.41)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await toError(booth, operator, { text: HOLDS_PHOTO });
    await sim.action('refill_paper');
    await boothPrint.waitFor((s) => s.query.prompt === 'wait', 'Idle after the refill, nothing printed yet');
    // The page acts on its last poll: wait until it has the new evidence.
    await expect(bp(operator, 'decide')).toHaveAttribute('data-prompt', 'wait', { timeout: 2_000 });
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm-text')).toHaveText(
        'Hat der Drucker wirklich nicht gedruckt? Nach dem Beheben druckt er das Foto oft erst nach bis zu 20 Sekunden von selbst. Bitte 20 Sekunden warten.',
    );
    await expect(bp(operator, 'confirm-yes')).toHaveText('Trotzdem senden');
    await bp(operator, 'confirm-no').click();
    await expect(bp(operator, 'confirm-no')).toBeHidden();
    // The printer prints the held photo by itself (25 s simulated delay → 2.5 s).
    await expect(bp(operator, 'query')).toHaveText(/^Drucker hat gedruckt \(\d\d:\d\d:\d\d\)$/, { timeout: 60_000 });
    const s = await boothPrint.state();
    expect(copyOf(s)?.stage).toBe('ERROR');
    expect(copyOf(s)?.decisions ?? []).toHaveLength(0);
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length === 1, 'one photo');
    expect(x.received).toHaveLength(1);
});

test('T-12b-at wait prompt: "Trotzdem senden" applies "Foto fehlt" at once, copy resent once (FR-12b.41)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await toError(booth, operator, { text: 'id: empty-tray-no-self-print\nprinter: {tray: empty, self_print: false}\n' });
    await sim.action('refill_paper');
    await boothPrint.waitFor((s) => s.query.prompt === 'wait', 'Idle after the refill');
    // The page acts on its last poll: wait until it has the new evidence.
    await expect(bp(operator, 'decide')).toHaveAttribute('data-prompt', 'wait', { timeout: 2_000 });
    await choice(operator, 'foto-fehlt').click();
    await expect(bp(operator, 'confirm-yes')).toHaveText('Trotzdem senden');
    let posts = 0;
    operator.on('request', (r) => { if (r.url().includes('/api/booth/decide.php')) posts++; });
    await bp(operator, 'confirm-yes').click();
    const s = await boothPrint.waitFor((s) => copyOf(s)?.decision === 'foto-fehlt', 'applied');
    expect(posts, 'no further confirmation step').toBe(1);
    expect(copyOf(s)!.decisions.at(-1)!.wait_prompt).toBe(true);
    // The printer still holds the job (self_print off): the resend is its own job run.
    await boothPrint.waitFor((s) => s.request?.phase === 'finished' || s.request?.phase === 'finishing', 'printed', 60_000);
    const x = await sim.waitFor((x) => x.state === 'idle' && x.outputs.length >= 1, 'photo out');
    expect(x.outputs).toHaveLength(1);
});

test('T-12b-i query evidence: printing, a 17 s hang, Idle, each with its time and the no-answer period (FR-12b.28)', async ({ booth, operator }) => {
    await toError(booth, operator, { text: 'id: query-script\nprinter: {tray: empty}\nquery:\n  answers: ["printing:YELLOW", {hang: 17}, idle]\n' });
    const list = bp(operator, 'evidence');
    await expect(list).toContainText('Drucker druckt', { timeout: 30_000 });
    await expect(list).toContainText(/Drucker antwortet nicht \d\d:\d\d:\d\d/, { timeout: 30_000 });
    await expect(list).toContainText('Drucker bereit (Idle)', { timeout: 30_000 });
    const items = await list.locator('li').allTextContents();
    for (const t of items) expect(t).toMatch(/\d\d:\d\d:\d\d/);
});

test('T-12b-aw query evidence: the same result many times in a row → one entry with first and last time, no two neighbouring entries alike (FR-12b.28)', async ({ booth, operator }) => {
    // After the error the empty tray answers "Paper Feed" on every query.
    await toError(booth, operator);
    await boothPrint.waitFor((s) => (copyOf(s)?.evidence ?? []).filter((e) => e.source === 'printer-query').length >= 6, 'six query results');
    const list = bp(operator, 'evidence');
    await expect(list).toContainText(/\d\d:\d\d:\d\d–\d\d:\d\d:\d\d Druckerfehler: Paper Feed/, { timeout: 5_000 });
    const items = (await list.locator('li').allTextContents()).map((t) => t.replace(/^[\d:–]+ /, ''));
    for (let i = 1; i < items.length; i++) expect(items[i], 'entries ' + (i - 1) + ' and ' + i + ': ' + items.join(' | ')).not.toBe(items[i - 1]);
});

test('T-12b-y switch off, copy waiting with clean printed evidence; switching on decides "Foto ist da" (FR-12b.37)', async ({ booth, operator }) => {
    await toError(booth, operator);
    await sim.action('refill_paper');
    await boothPrint.waitFor((s) => s.query.outcome === 'printed', 'printed evidence', 60_000);
    expect(copyOf(await boothPrint.state())?.stage).toBe('ERROR');
    await bp(operator, 'auto-resume').click();
    const s = await boothPrint.waitFor((s) => copyOf(s)?.decision === 'foto-da', 'automatic decision', 10_000);
    expect(copyOf(s)?.decision_source).toBe('printer-query');
    await expect(bp(operator, 'decided')).toHaveText(/^Automatisch entschieden: Foto ist da – Drucker hat gedruckt/, { timeout: T_UI });
    expect((await sim.state()).received).toHaveLength(1);
});

test('T-12b-al the request list: printed and failed copies and the decision with its time (FR-12b.10)', async ({ booth, operator, admin }) => {
    test.setTimeout(180_000);
    await sim.scenario('normal');
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => s.request?.phase === 'finished', 'request 1');
    await withMaxMulti(admin, 2, async () => {
        await sim.scenario('empty-tray');
        await setAutoResume(operator, false);
        await openBooth(booth);
        const name = await (async () => { await takePhoto(booth); return resultPhoto(booth); })();
        await booth.evaluate(`(async () => {
            const q = new URLSearchParams({ filename: ${JSON.stringify(name)}, copies: '2', [csrf.key]: csrf.token });
            return (await fetch('/api/print.php?' + q.toString())).json();
        })()`);
        await boothPrint.waitFor(waitingErr, 'copy 1 Paper Feed');
        await sim.action('fix');
        await sim.action('power_cycle');
        await boothPrint.waitFor((s) => s.query.prompt !== null && s.query.last !== null, 'query');
        const s0 = await boothPrint.state();
        expect((await postDecision(operator, { decision: 'foto-fehlt', request: s0.request!.id, copy: 1, via: 'power-cycle', browser: 'phone' })).body.ok).toBe(true);
        await boothPrint.waitFor((s) => s.request?.phase === 'finished', 'request 2 finished', 120_000);
    });
    const items = bp(operator, 'history').locator('li');
    await expect(items).toHaveCount(2, { timeout: T_UI });
    await expect(items.nth(0)).toContainText('2 bestellt · 2 gedruckt · 1 fehlgeschlagen');
    await expect(items.nth(0)).toContainText(/\d\d:\d\d:\d\d Kopie 1: Foto fehlt \(Bedienung\)/);
    await expect(items.nth(1)).toContainText('1 bestellt · 1 gedruckt · 0 fehlgeschlagen');
});

test('T-12b-a, T-12b-b with the admin login on: not logged in, the page sends to the login page and a decision is refused and logged (FR-12b.2)', async ({ admin, operator, booth }) => {
    const t0 = Date.now() / 1000;
    await sim.scenario('normal');
    await adminSet(admin, { 'login[enabled]': true, 'login[username]': 'operator', 'login[password]': 'test-only-password' });
    try {
        for (const url of ['/quick-settings/', '/printer/']) {
            await operator.goto(url);
            await expect(operator, url).toHaveURL(/\/login\/?/);
            await expect(operator.locator('[data-bp="stage"]')).toHaveCount(0);
        }
        await openBooth(booth);
        const r = await postDecision(booth, { decision: 'foto-da', copy: 1, browser: 'intruder' });
        expect(r.status).toBe(403);
        expect(r.body.ok).toBe(false);
        const state = (await (await fetch((process.env.BOOTH_URL ?? 'http://host.docker.internal:18080') + '/api/booth/state.php')).json()) as { operator: boolean; state?: unknown };
        expect(state.operator).toBe(false);
        expect(state.state, 'no full state without login').toBeUndefined();
        const refused = (await boothPrint.log()).filter((e) => e.t >= t0 && e.event === 'operator-refused' && String(e.browser ?? '').startsWith('intruder'));
        expect(refused).toHaveLength(1);
        expect(refused[0].reason).toBe('not logged in');
        // With the login, the same page opens.
        await operator.goto('/login/');
        await operator.locator('input[name="username"]').fill('operator');
        await operator.locator('input[name="password"]').fill('test-only-password');
        await operator.locator('[type="submit"], button[name="submit"]').first().click();
        await operator.goto('/printer/');
        await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
    } finally {
        // Back to no login for the other tests (the admin page needs the login now).
        await admin.goto('/login/');
        if (await admin.locator('input[name="username"]').count()) {
            await admin.locator('input[name="username"]').fill('operator');
            await admin.locator('input[name="password"]').fill('test-only-password');
            await admin.locator('[type="submit"], button[name="submit"]').first().click();
        }
        await adminSet(admin, { 'login[enabled]': false });
    }
});
