// Mail alerts (FSD §8c) against booth-printd, real CUPS, the simulated SELPHY
// and the test mail server (testing/stack/mail-sink). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState, type LogEntry } from '../../lib/booth-print';
import { openBooth, printFromResult, recordPrintScreen, resultPhoto, takePhoto } from '../../lib/booth';
import { openPrinterPage, setMailAlerts, setMailTo, setSupplies } from '../../lib/printer-page';
import { MAIL_FROM, MAIL_STAFF, mailKeep, mailReady, mailSend, mailSink } from '../../lib/mail';

const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const finished = (s: BoothState) => s.request?.phase === 'finishing' || s.request?.phase === 'finished';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
/** {{T_mail_retry}} in the test stack: 30 s × SIM_TIME_SCALE, at least 2 s (Timing::scaled). */
const T_MAIL_RETRY = Math.max(2, 30 * Number(process.env.SIM_TIME_SCALE ?? '0.1'));

async function print(booth: Page): Promise<string> {
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
    return name;
}

const mailLog = async (event: string): Promise<LogEntry[]> => (await boothPrint.log()).filter((e) => e.event === event);

async function waitLog(event: string, n: number, what: string, timeoutMs = 30_000): Promise<LogEntry[]> {
    const end = Date.now() + timeoutMs;
    for (;;) {
        const l = await mailLog(event);
        if (l.length >= n) return l;
        if (Date.now() > end) throw new Error(`timeout waiting for ${n} × ${event}: ${what}`);
        await sleep(250);
    }
}

test('T-8c-a, T-8c-j mail set up, paper 10 · No Ink (07) → one mail "Photobooth: Farbkassette fehlt" with hint, raw line, photo, copy, counts; from and to the sender address over STARTTLS with login (FR-8c.1, FR-8c.8)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await sim.scenario('no-ink');
    await setSupplies(operator, 10, 10);
    const photo = await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
    const [m] = await mailSink.waitFor(1, 'printer error mail');
    expect(m.subject).toBe('Photobooth: Farbkassette fehlt');
    const lines = m.body.split('\n');
    expect(lines[0]).toBe('Farbkassette fehlt');
    expect(m.body).toContain('Was tun: Farbkassette einsetzen');
    expect(m.body).toMatch(/^Druckermeldung: .*No Ink \(07\)$/m);
    expect(m.body).toContain(`Foto: ${photo}, Kopie 1 von 1`);
    expect(m.body).toContain('Papier: 10 Blatt\nFarbkassette: 10 Drucke');
    expect(m.body).toMatch(/Zeit: \d\d\.\d\d\.\d{4} \d\d:\d\d:\d\d/);
    // FR-8c.8: the booth's own address, through the configured server with STARTTLS and login.
    expect(m.envelope_from).toBe(MAIL_FROM);
    expect(m.envelope_to).toEqual([MAIL_FROM]);
    expect(m.from).toContain(MAIL_FROM);
    expect(m.tls, 'STARTTLS').toBe(true);
    expect(m.login).toBe('booth-test');
    // The error lasts (CUPS polls, printer queries): still one mail (FR-8c.7).
    await sleep(5_000);
    expect(await mailSink.messages()).toHaveLength(1);
    expect(await mailLog('mail-queued')).toHaveLength(1);
});

test('T-8c-c copy stalls → one mail "Drucker reagiert nicht – bitte Personal rufen" (FR-8c.2)', async ({ booth, admin }) => {
    await mailReady(admin);
    await sim.scenarioText('id: mail-stall\ntiming: {layers: [10, 60, 70, 80]}\n');
    const photo = await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'AWAIT_OPERATOR', 'stall');
    const [m] = await mailSink.waitFor(1, 'stall mail');
    expect(m.subject).toBe('Photobooth: Drucker reagiert nicht – bitte Personal rufen');
    expect(m.body).toContain(`Foto: ${photo}, Kopie 1 von 1`);
    expect(m.body).not.toContain('Druckerfehler');
    await sleep(3_000);
    expect(await mailSink.messages()).toHaveLength(1);
});

test('T-8c-d no request · a printer error stops the queue → one mail naming the error and the queue release (FR-8c.3)', async ({ admin }) => {
    await mailReady(admin);
    // Another program's job hits the empty tray: queue stopped with a printer error, no booth request.
    await sim.scenario('empty-tray');
    await sim.lp();
    await boothPrint.waitFor((s) => s.cups.queue_stopped && s.request === null, 'queue stopped by a printer error');
    const [m] = await mailSink.waitFor(1, 'queue stop mail');
    expect(m.subject).toBe('Photobooth: Druckwarteschlange angehalten – Papier leer oder Papiereinzug gestört');
    expect(m.body).toMatch(/^Druckermeldung: .*Paper Feed \(02\)$/m);
    expect(m.body).toContain('auf der Druckerseite „Warteschlange freigeben“');
    // The stop lasts over many CUPS polls: still one mail (FR-8c.7).
    await sleep(5_000);
    expect(await mailSink.messages()).toHaveLength(1);
});

test('T-8c-e paper 4, prints 10 · one print reaches DONE → one mail "Papier fast leer – noch 3 Blatt", none for the ink (FR-8c.4)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await sim.scenario('normal');
    await setSupplies(operator, 4, 10);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
    const [m] = await mailSink.waitFor(1, 'low mail');
    expect(m.subject).toBe('Photobooth: Papier fast leer – noch 3 Blatt');
    expect(m.body).toContain('Papier: 3 Blatt\nFarbkassette: 9 Drucke');
    expect(m.body).toContain('Nach dem Nachfüllen die Anzahl auf der Druckerseite eingeben.');
    await sleep(3_000);
    expect((await mailSink.messages()).map((x) => x.subject)).toEqual(['Photobooth: Papier fast leer – noch 3 Blatt']);
});

test('T-8c-g paper 1 · one print reaches DONE → one mail "Papier laut Zähler leer – bitte nachfüllen", no low mail (FR-8c.5)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await sim.scenario('normal');
    await setSupplies(operator, 1, 20);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
    await mailSink.waitFor(1, 'empty mail');
    await sleep(3_000);
    expect((await mailSink.messages()).map((x) => x.subject)).toEqual(['Photobooth: Papier laut Zähler leer – bitte nachfüllen']);
});

test('T-8c-ad paper 2, prints 10 · one print reaches DONE → one mail "Photobooth: Papier – nur noch 1 Blatt" with time, counts and the refill line, no low mail, none for the ink (FR-8c.24)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await sim.scenario('normal');
    await setSupplies(operator, 2, 10);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'DONE');
    const [m] = await mailSink.waitFor(1, 'last mail');
    expect(m.subject).toBe('Photobooth: Papier – nur noch 1 Blatt');
    expect(m.body).toMatch(/^Papier – nur noch 1 Blatt\nZeit: \d\d\.\d\d\.\d{4} \d\d:\d\d:\d\d\nPapier: 1 Blatt\nFarbkassette: 9 Drucke\nNach dem Nachfüllen die Anzahl auf der Druckerseite eingeben\.\n/);
    await sleep(3_000);
    expect((await mailSink.messages()).map((x) => x.subject)).toEqual(['Photobooth: Papier – nur noch 1 Blatt']);
});

test('T-8c-k mail server never answers · a print runs every stage on time while the attempt hangs (FR-8c.9)', async ({ booth, operator, admin }) => {
    test.setTimeout(120_000);
    await mailReady(admin);
    // Hold one attempt through a whole print: T_mail_send 60 s for this test.
    await mailSend(60);
    await mailSink.mode('hang');
    await sim.scenario('normal');
    await setSupplies(operator, 4, 10);
    await print(booth);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'first print DONE');
    await waitLog('mail-queued', 1, 'low alert');
    await boothPrint.waitFor((s) => s.mail?.sending === true, 'send attempt running');

    // The second print while the attempt hangs.
    const screen = await recordPrintScreen(booth);
    await print(booth);
    const sent = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'SENT' || copyOf(s)?.stage === 'FEEDING', 'second print sent');
    expect(sent.mail?.sending, 'the send attempt still runs').toBe(true);
    const t0 = Date.now();
    const done = await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'second print DONE', 30_000);
    expect(done.mail?.sending, 'the attempt still ran at DONE').toBe(true);
    // The simulated print takes ~5.6 s (B-1 timeline × 0.1); the hanging mail adds nothing.
    expect(Date.now() - t0).toBeLessThan(5_600 + 4_000);
    const texts = screen.map((e) => e.text);
    // FEEDING lasts ~1 s in the simulator, shorter than the screen's poll can always catch.
    for (const t of ['Druck gestartet – Gelb wird gedruckt (1/4)', 'Magenta wird gedruckt (2/4)', 'Cyan wird gedruckt (3/4)', 'Schutzschicht wird aufgetragen (4/4)', 'Fertig – bitte Foto entnehmen']) {
        expect(texts, 'every stage shown').toContain(t);
    }
});

test('T-8c-l mail server never answers · the attempt is stopped after T_mail_send (20 s), logged as failed (FR-8c.10)', async ({ admin }) => {
    test.setTimeout(90_000);
    await mailReady(admin);
    // Real-time booth limits: T_mail_send 20 s.
    await boothPrint.timeScale(1);
    await mailSink.mode('hang');
    await sim.scenario('empty-tray');
    await sim.lp();
    const queued = (await waitLog('mail-queued', 1, 'queue stop alert'))[0];
    const [failed] = await waitLog('mail-failed', 1, 'attempt stopped', 40_000);
    const took = failed.t - queued.t;
    expect(took).toBeGreaterThanOrEqual(20);
    expect(took).toBeLessThanOrEqual(22);
    expect(String(failed.error)).toContain('no answer after 20 s');
    expect(failed.level).toBe('warning');
});

test('T-8c-m mail server refuses, then accepts · two alerts retried T_mail_retry after the failure, both arrive in queue order (FR-8c.11)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await mailSink.mode('refuse');
    await sim.scenario('normal');
    // Paper and ink both enter the low level with one print: two alerts, paper first.
    await setSupplies(operator, 4, 4);
    await print(booth);
    await boothPrint.waitFor(finished, 'print finished');
    const [failed] = await waitLog('mail-failed', 1, 'first attempt refused');
    await mailSink.mode('ok');
    const mails = await mailSink.waitFor(2, 'both alerts after the retry', 30_000);
    expect(mails.map((m) => m.subject)).toEqual(['Photobooth: Papier fast leer – noch 3 Blatt', 'Photobooth: Farbkassette fast leer – noch 3 Drucke']);
    const retryAfter = mails[0].time - failed.t;
    expect(retryAfter).toBeGreaterThanOrEqual(T_MAIL_RETRY - 0.2);
    expect(retryAfter).toBeLessThanOrEqual(T_MAIL_RETRY + 2);
    expect(await mailLog('mail-failed'), 'no retry loop').toHaveLength(1);
});

test('T-8c-p one alert waiting (server refusing) · restart booth-printd, server accepts → the alert is sent once after the restart (FR-8c.14)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await mailSink.mode('refuse');
    await sim.scenario('normal');
    await setSupplies(operator, 4, 10);
    await print(booth);
    await boothPrint.waitFor(finished, 'print finished');
    await waitLog('mail-failed', 1, 'refused');
    const restarted = await boothPrint.restart();
    expect(restarted.mail?.waiting, 'still waiting after the restart').toBe(1);
    await mailSink.mode('ok');
    await mailSink.waitFor(1, 'sent after the restart', 30_000);
    await sleep(2_000);
    expect((await mailSink.messages()).map((m) => m.subject)).toEqual(['Photobooth: Papier fast leer – noch 3 Blatt']);
});

test('T-8c-v alert waiting (server refusing) · operator refills the paper → dropped as resolved, not sent when the server accepts (FR-8c.20)', async ({ booth, operator, admin }) => {
    await mailReady(admin);
    await mailSink.mode('refuse');
    await sim.scenario('normal');
    await setSupplies(operator, 4, 10);
    await print(booth);
    await boothPrint.waitFor(finished, 'print finished');
    await waitLog('mail-failed', 1, 'low alert refused');
    await setSupplies(operator, 18, 10);
    const [dropped] = await waitLog('mail-dropped', 1, 'resolved');
    expect([dropped.kind, dropped.reason, dropped.level]).toEqual(['low', 'resolved', undefined]);
    expect((await boothPrint.state()).mail?.waiting).toBe(0);
    await mailSink.mode('ok');
    await sleep((T_MAIL_RETRY + 2) * 1000);
    expect(await mailSink.messages()).toEqual([]);
});

test('T-8c-q queued, failed, dropped, sent and skipped alerts are logged with kind and cause; failed and dropped as warnings (FR-8c.15)', async ({ booth, operator, admin }) => {
    test.setTimeout(180_000);
    await mailReady(admin);
    await mailKeep(10);
    await sim.scenarioText('id: mail-log\nprinter: {tray: ok, ink: ok}\n');
    // 1. Refused until T_mail_keep (10 s here): queued, failed, dropped.
    await mailSink.mode('refuse');
    await setSupplies(operator, 4, 20);
    await print(booth);
    await boothPrint.waitFor(finished, 'print 1 finished');
    const [dropped] = await waitLog('mail-dropped', 1, 'expired', 30_000);
    expect([dropped.kind, dropped.reason, dropped.level]).toEqual(['low', 'expired', 'warning']);
    // 2. Server back: sent.
    await mailSink.mode('ok');
    await setSupplies(operator, 1, 20);
    await print(booth);
    await boothPrint.waitFor(finished, 'print 2 finished');
    const [sent] = await waitLog('mail-sent', 1, 'empty alert sent');
    expect(sent.kind).toBe('empty');
    // 3. Switch off: skipped.
    await openPrinterPage(operator);
    await setMailAlerts(operator, false);
    await setSupplies(operator, 4, 20);
    await print(booth);
    await boothPrint.waitFor(finished, 'print 3 finished');
    const [skipped] = await waitLog('mail-skipped', 1, 'switch off');
    expect([skipped.kind, skipped.reason]).toEqual(['low', 'off']);

    const queued = await mailLog('mail-queued');
    expect(queued.map((e) => e.kind)).toEqual(['low', 'empty']);
    const failed = await mailLog('mail-failed');
    expect(failed.length).toBeGreaterThanOrEqual(1);
    for (const e of failed) {
        expect(e.level).toBe('warning');
        expect(e.kind).toBe('low');
        expect(String(e.error)).not.toBe('');
    }
    for (const e of [...queued, ...failed, dropped, sent, skipped]) expect(typeof e.time).toBe('string');
    expect((await mailSink.messages()).map((m) => m.subject)).toEqual(['Photobooth: Papier laut Zähler leer – bitte nachfüllen']);
});

test('T-8c-s switch off · restart booth-printd → still off; the change logged with time and browser (FR-8c.17)', async ({ operator }) => {
    await openPrinterPage(operator);
    await setMailAlerts(operator, false);
    const s = await boothPrint.restart();
    expect(s.mail?.on).toBe(false);
    const [change] = (await boothPrint.log()).filter((e) => e.event === 'mail-alerts');
    expect(change.on).toBe(false);
    expect(String(change.browser)).toMatch(/^test-setup /);
    expect(typeof change.time).toBe('string');
    await openPrinterPage(operator);
    await expect(operator.locator('[data-bp="mail-alerts"]')).toHaveText('E-Mail bei Druckerproblemen: aus');
});

test('T-8c-y recipient set through the printer page endpoint · one alert → received by the recipient only, from the sender address; mail-sent names it (FR-8c.8)', async ({ operator, admin }) => {
    await mailReady(admin);
    await openPrinterPage(operator);
    expect((await setMailTo(operator, MAIL_STAFF)).ok).toBe(true);
    await boothPrint.waitFor((s) => s.mail?.to === MAIL_STAFF && s.mail?.to_set === true, 'recipient set');
    await sim.scenario('empty-tray');
    await sim.lp();
    const [m] = await mailSink.waitFor(1, 'queue stop mail');
    expect(m.envelope_to).toEqual([MAIL_STAFF]);
    expect(m.to).toContain(MAIL_STAFF);
    expect(m.envelope_from).toBe(MAIL_FROM);
    expect(m.from).toContain(MAIL_FROM);
    const [sent] = await waitLog('mail-sent', 1, 'sent');
    expect(sent.to).toBe(MAIL_STAFF);
});
