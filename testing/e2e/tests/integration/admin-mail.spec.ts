// The admin mail account (FSD §8c, FR-8c.28–8c.35) against booth-printd, real
// CUPS, the simulated SELPHY and the test mail server (testing/stack/mail-sink):
// guest account = login A (MAIL_SETTINGS), admin account = login B on the same
// server with another login and sender. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState, type LogEntry } from '../../lib/booth-print';
import { adminSet, openBooth, resultPhoto, takePhoto } from '../../lib/booth';
import { setMailTo } from '../../lib/printer-page';
import { MAIL_ADMIN_FROM, MAIL_ADMIN_LOGIN, MAIL_ADMIN_SETTINGS, MAIL_FROM, MAIL_STAFF, mailReady, mailSink } from '../../lib/mail';
import { mainLog } from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const GUEST_LOGIN = 'booth-test';
const GUEST = 'guest@mail-sink.test';
const ADMIN_PASSWORD = MAIL_ADMIN_SETTINGS['mail[admin_password]'];
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
/** {{T_mail_retry}} in the test stack: 30 s × SIM_TIME_SCALE, at least 2 s (Timing::scaled). */
const T_MAIL_RETRY = Math.max(2, 30 * Number(process.env.SIM_TIME_SCALE ?? '0.1'));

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

/** Guest account A as mailReady leaves it, plus admin account B (switch on unless told otherwise). */
async function adminAccount(admin: Page, extra: Record<string, string | number | boolean> = {}, cond: (s: BoothState) => boolean = (s) => s.mail?.account === 'admin') {
    await mailReady(admin);
    await adminSet(admin, { ...MAIL_ADMIN_SETTINGS, ...extra });
    await boothPrint.waitFor(cond, 'admin account read by booth-printd', 10_000);
}

/** One alert: another program's job hits the empty tray and stops the queue (FR-8c.3). */
async function alert() {
    await sim.scenario('empty-tray');
    await sim.lp();
    await boothPrint.waitFor((s) => s.cups.queue_stopped && s.request === null, 'queue stopped by a printer error');
}

/** The guest's "send" in upstream's mail dialog (api/sendPic.php from the booth page, as in the §8d tests). */
async function sendPic(page: Page, image: string, recipient: string) {
    const r = (await page.evaluate(
        `(async () => {
            const fd = new FormData();
            fd.append('image', ${JSON.stringify(image)});
            fd.append('recipient', ${JSON.stringify(recipient)});
            if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + '/sendPic.php', { method: 'POST', body: fd });
            return { status: res.status, body: await res.text() };
        })()`,
    )) as { status: number; body: string };
    expect(r.status, r.body).toBe(200);
    expect(JSON.parse(r.body).success, r.body).toBe(true);
}

test('T-8c-av guest account A, admin account B, switch on, recipient R · one alert; one guest photo mail → alert to R from B logged in as B; photo mail from A logged in as A (FR-8c.29)', async ({ booth, admin }) => {
    await adminAccount(admin, { 'mail[admin_to]': MAIL_STAFF }, (s) => s.mail?.account === 'admin' && s.mail.to === MAIL_STAFF);
    await alert();
    const [m] = await mailSink.waitFor(1, 'alert');
    expect([m.login, m.envelope_from, m.envelope_to]).toEqual([MAIL_ADMIN_LOGIN, MAIL_ADMIN_FROM, [MAIL_STAFF]]);
    expect(m.from).toContain(MAIL_ADMIN_FROM);
    const [sent] = await waitLog('mail-sent', 1, 'alert sent');
    expect([sent.account, sent.to]).toEqual(['admin', MAIL_STAFF]);

    // A photo mail is refused while "E-Mail aktivieren" is off (FR-12c.13).
    await adminSet(admin, { 'mail[enabled]': true });
    await sim.scenario('normal');
    await openBooth(booth);
    await takePhoto(booth);
    await sendPic(booth, await resultPhoto(booth), GUEST);
    const all = await mailSink.waitFor(2, 'photo mail');
    const photo = all.find((x) => x.envelope_to.includes(GUEST))!;
    expect([photo.login, photo.envelope_from]).toEqual([GUEST_LOGIN, MAIL_FROM]);
});

test('T-8c-aw admin account B, switch on · booth-mode test mail (bin/booth-print-mail) → sent through B, from B\'s address (FR-8c.29, FR-16b.14)', async ({ admin }) => {
    await adminAccount(admin);
    const r = await fetch(`${BASE}/api/booth/test.php?op=admin-mail`, { method: 'POST' });
    const body = await r.json();
    expect(body.exit, JSON.stringify(body)).toBe(0);
    const [m] = await mailSink.waitFor(1, 'test mail');
    expect([m.login, m.envelope_from, m.envelope_to]).toEqual([MAIL_ADMIN_LOGIN, MAIL_ADMIN_FROM, [MAIL_ADMIN_FROM]]);
    expect(m.subject).toBe('Photobooth: Event-Modus aktiv');
});

test('T-8c-ax admin account complete, switch off · one alert → through A from mail.fromAddress, no attempt through B (FR-8c.30)', async ({ admin }) => {
    await adminAccount(admin, { 'mail[admin_account]': false }, (s) => s.mail?.account === 'guest' && s.mail.admin_incomplete === false);
    await alert();
    const [m] = await mailSink.waitFor(1, 'alert');
    expect([m.login, m.envelope_from, m.envelope_to]).toEqual([GUEST_LOGIN, MAIL_FROM, [MAIL_FROM]]);
    const [sent] = await waitLog('mail-sent', 1, 'alert sent');
    expect(sent.account).toBe('guest');
    expect(await mailLog('mail-failed')).toEqual([]);
    await sleep(2_000);
    expect((await mailSink.messages()).map((x) => x.login)).toEqual([GUEST_LOGIN]);
});

test('T-8c-ay switch on, B refusing, A working · one alert → attempt 1 through B fails, attempt 2 through A at once (within 2 s) and sent (FR-8c.31)', async ({ admin }) => {
    await adminAccount(admin);
    await mailSink.mode('fail', MAIL_ADMIN_LOGIN);
    await alert();
    const [m] = await mailSink.waitFor(1, 'alert through A');
    expect([m.login, m.envelope_from, m.envelope_to]).toEqual([GUEST_LOGIN, MAIL_FROM, [MAIL_FROM]]);
    const [failed] = await waitLog('mail-failed', 1, 'B failed');
    const [sent] = await waitLog('mail-sent', 1, 'sent through A');
    expect([failed.account, sent.account]).toEqual(['admin', 'guest']);
    expect(sent.t - failed.t, 'A tried at once').toBeLessThan(2);
    await sleep(T_MAIL_RETRY * 1000 + 1_000);
    expect(await mailSink.messages(), 'no second mail').toHaveLength(1);
    expect(await mailLog('mail-failed')).toHaveLength(1);
});

test('T-8c-az switch on, A and B refusing · one alert; then B accepting → B, A at once, then T_mail_retry apart alternating; sent through B (FR-8c.31)', async ({ admin }) => {
    test.setTimeout(120_000);
    await adminAccount(admin);
    await mailSink.mode('fail');
    await alert();
    await waitLog('mail-failed', 4, 'four failed attempts', 60_000);
    await mailSink.mode('fail', GUEST_LOGIN);
    const [m] = await mailSink.waitFor(1, 'alert through B', 60_000);
    expect([m.login, m.envelope_from]).toEqual([MAIL_ADMIN_LOGIN, MAIL_ADMIN_FROM]);
    const [sent] = await waitLog('mail-sent', 1, 'sent');
    const attempts = [...(await mailLog('mail-failed')), sent];
    const accounts = attempts.map((e) => e.account);
    expect(accounts.slice(0, 4)).toEqual(['admin', 'guest', 'admin', 'guest']);
    accounts.forEach((a, i) => i > 0 && expect(a, `attempt ${i + 1} not the same account as the one before`).not.toBe(accounts[i - 1]));
    expect(sent.account).toBe('admin');
    expect(attempts[1].t - attempts[0].t, 'A at once after B').toBeLessThan(2);
    // Later attempts: not sooner than T_mail_retry after the attempt before ended.
    for (let i = 2; i < attempts.length; i++) {
        expect(attempts[i].t - attempts[i - 1].t, `attempt ${i + 1}`).toBeGreaterThanOrEqual(T_MAIL_RETRY - 0.5);
    }
    expect(await mailSink.messages()).toHaveLength(1);
});

test('T-8c-at alert waiting (server refusing) · change mail.admin_to in the admin panel · server accepts → the alert goes to the new recipient without a restart (FR-8c.23)', async ({ admin }) => {
    await mailReady(admin);
    await mailSink.mode('refuse');
    await alert();
    await waitLog('mail-failed', 1, 'first attempt refused');
    const start = (await mailLog('service-start')).length;
    await setMailTo(admin, MAIL_STAFF);
    await boothPrint.waitFor((s) => s.mail?.to === MAIL_STAFF && s.mail.to_set === true, 'recipient read by booth-printd', 10_000);
    await mailSink.mode('ok');
    const [m] = await mailSink.waitFor(1, 'alert to the new recipient', 30_000);
    expect(m.envelope_to).toEqual([MAIL_STAFF]);
    expect(m.envelope_from).toBe(MAIL_FROM);
    expect(await mailLog('service-start'), 'no restart').toHaveLength(start);
});

test('T-8c-ar admin login set, dev.loglevel 2 · api/settings.php as a guest; an alert with B refusing → both "secret"; B\'s password in no log (NFR-8c.34)', async ({ admin }) => {
    try {
        await adminAccount(admin, { 'dev[loglevel]': 2 });
        const js = await (await fetch(`${BASE}/api/settings.php`)).text();
        const config = JSON.parse(js.match(/const config = (\{.*?\});const environment/s)![1]);
        expect([config.mail.admin_username, config.mail.admin_password]).toEqual(['secret', 'secret']);
        expect(js).not.toContain(ADMIN_PASSWORD);
        expect(js).not.toContain(MAIL_ADMIN_LOGIN);

        const before = await mainLog();
        await mailSink.mode('fail', MAIL_ADMIN_LOGIN);
        await alert();
        await mailSink.waitFor(1, 'alert through A');
        await waitLog('mail-failed', 1, 'B refused');
        const added = (await mainLog()).filter((l) => !before.includes(l));
        expect(added.join('\n'), 'upstream main log').not.toContain(ADMIN_PASSWORD);
        expect(JSON.stringify(await boothPrint.log()), 'booth-printd log').not.toContain(ADMIN_PASSWORD);
    } finally {
        await adminSet(admin, { 'dev[loglevel]': 1 });
    }
});
