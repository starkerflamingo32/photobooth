// Mail alerts on the printer status page end to end (FSD §8c, FR-8c.16,
// FR-8c.18, FR-8c.19): the switch, "not set up", and the outbox status.
// Test IDs are the test plan's.
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type LogEntry } from '../../lib/booth-print';
import { adminSet } from '../../lib/booth';
import { bp, openPrinterPage, postRelease, setMailTo } from '../../lib/printer-page';
import { expectAdminLabels } from '../../lib/photo-mail';
import { MAIL_ADMIN_OFF, MAIL_ADMIN_SETTINGS, MAIL_FROM, MAIL_SETTINGS, MAIL_STAFF, mailReady, mailSink } from '../../lib/mail';

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const skipped = async (): Promise<LogEntry[]> => (await boothPrint.log()).filter((e) => e.event === 'mail-skipped');

/** Another program's job hits the empty tray: queue stopped by a printer error, no booth request (FR-8c.3). */
async function queueStop() {
    await sim.scenario('empty-tray');
    await sim.lp();
    await boothPrint.waitFor((s) => s.cups.queue_stopped && s.request === null, 'queue stopped by a printer error');
}

test('T-8c-r switch on by default; switched off on the page → a printer error sends no mail, logged as skipped (off) (FR-8c.16)', async ({ operator, admin }) => {
    await mailReady(admin);
    await openPrinterPage(operator, 'system');
    const sw = bp(operator, 'mail-alerts');
    await expect(sw).toHaveText('E-Mail bei Druckerproblemen: an');
    await expect(sw).toHaveAttribute('aria-pressed', 'true');
    await sw.click();
    await expect(sw).toHaveText('E-Mail bei Druckerproblemen: aus');
    await boothPrint.waitFor((s) => s.mail?.on === false, 'switch off in booth-printd');
    await queueStop();
    await expect.poll(async () => (await skipped()).length, { timeout: 10_000 }).toBe(1);
    const [entry] = await skipped();
    expect(entry.reason).toBe('off');
    expect(entry.kind).toBe('queue-stopped');
    await sleep(3_000);
    expect(await mailSink.messages()).toEqual([]);
    expect((await boothPrint.log()).filter((e) => e.event === 'mail-queued')).toEqual([]);
});

test('T-8c-t mail.host = smtp.example.com → page shows "E-Mail nicht eingerichtet …"; a printer error sends no mail, logged as skipped (not set up) (FR-8c.18)', async ({ operator, admin }) => {
    await mailReady(admin);
    try {
        await adminSet(admin, { 'mail[host]': 'smtp.example.com' });
        await boothPrint.waitFor((s) => s.mail?.configured === false, 'settings read as not set up', 10_000);
        await openPrinterPage(operator, 'system');
        await expect(bp(operator, 'mail-setup')).toHaveText('E-Mail nicht eingerichtet – SMTP-Server und Absender im Admin-Panel unter E-Mail eintragen');
        await expect(bp(operator, 'mail-to')).toBeHidden();
        await queueStop();
        await expect.poll(async () => (await skipped()).length, { timeout: 10_000 }).toBe(1);
        expect((await skipped())[0].reason).toBe('not-set-up');
        await sleep(3_000);
        expect(await mailSink.messages()).toEqual([]);
    } finally {
        await adminSet(admin, MAIL_SETTINGS);
        await boothPrint.waitFor((s) => s.mail?.configured === true, 'mail settings restored', 10_000);
    }
});

test('T-8c-u server refusing → page shows the address, "Nicht gesendet: 1 – neuer Versuch hh:mm:ss" and the error; server accepts → "Zuletzt gesendet: hh:mm:ss" (FR-8c.19)', async ({ operator, admin }) => {
    await mailReady(admin);
    await mailSink.mode('refuse');
    await openPrinterPage(operator, 'system');
    await expect(bp(operator, 'mail-to')).toHaveText('E-Mail an ' + MAIL_FROM + ' (Absenderadresse)');
    await expect(bp(operator, 'mail-setup')).toBeHidden();
    await queueStop();
    await expect(bp(operator, 'mail-waiting')).toHaveText(/^Nicht gesendet: 1 – neuer Versuch \d\d:\d\d:\d\d$/, { timeout: 20_000 });
    await expect(bp(operator, 'mail-error')).toHaveText(/^Fehler: .+/);
    await mailSink.mode('ok');
    await mailSink.waitFor(1, 'sent after the retry', 30_000);
    await expect(bp(operator, 'mail-sent')).toHaveText(/^Zuletzt gesendet: \d\d:\d\d:\d\d$/, { timeout: 5_000 });
    await expect(bp(operator, 'mail-waiting')).toBeHidden();
    await expect(bp(operator, 'mail-error')).toBeHidden();
});

test('T-8c-as recipient set in the admin panel · open the printer status page → "E-Mail an (address)" shown; no "Empfänger ändern", no entry (FR-8c.22)', async ({ operator, admin }) => {
    await mailReady(admin);
    await setMailTo(admin, MAIL_STAFF);
    await boothPrint.waitFor((s) => s.mail?.to === MAIL_STAFF && s.mail.to_set === true, 'recipient read by booth-printd', 10_000);
    await openPrinterPage(operator, 'system');
    await expect(bp(operator, 'mail-to')).toHaveText('E-Mail an ' + MAIL_STAFF);
    await expect(operator.getByText('Empfänger ändern')).toHaveCount(0);
    await expect(operator.locator('input[type="email"], [data-bp^="mail-to-"]')).toHaveCount(0);
});

test('T-8c-au admin browser · the admin panel\'s mail section → block "Konto für Admin-Mails", the switch off and the six settings with their defaults (FR-8c.28)', async ({ admin }) => {
    // mailReady puts the admin account back to the defaults (fresh-config defaults: unit AdminMailConfigTest).
    await mailReady(admin);
    await admin.goto('/admin/');
    await expect(admin.locator('#mail\\:mail_admin_heading')).toBeAttached();
    const field = (key: string) => admin.locator(`[name="mail[${key}]"]:not([type="hidden"])`);
    await expect(field('admin_account')).toHaveAttribute('type', 'checkbox');
    await expect(field('admin_account')).not.toBeChecked();
    await expect(field('admin_port')).toHaveValue('587');
    await expect(field('admin_secure')).toHaveValue('tls');
    for (const key of ['admin_host', 'admin_username', 'admin_password', 'admin_fromAddress', 'admin_to']) {
        await expect(field(key), key).toHaveValue('');
    }
    // The block follows upstream's SMTP settings, in the same view.
    const ids = await admin.evaluate(() => [...document.querySelectorAll('.adminSettingCard')].map((e) => e.id).filter((id) => id.startsWith('mail:')));
    expect(ids.indexOf('mail:mail_admin_heading')).toBeGreaterThan(ids.indexOf('mail:mail_host'));
    await expectAdminLabels(admin, {
        'mail:mail_admin_heading': 'Konto für Admin-Mails',
        'mail:mail_admin_account': 'Separates Mailkonto für Admin-Mails verwenden',
        'mail:mail_admin_to': 'Empfänger der Admin-Mails',
    });
});

test('T-8c-bb switch on, admin sender empty; then photobooth@example.com · printer error → sent through A, page shows "Admin-Mailkonto unvollständig – Versand über Gast-Konto"; A not set up too → no alert, "E-Mail nicht eingerichtet" (FR-8c.32)', async ({ operator, admin }) => {
    await mailReady(admin);
    try {
        await adminSet(admin, { ...MAIL_ADMIN_SETTINGS, 'mail[admin_fromAddress]': '' });
        await boothPrint.waitFor((s) => s.mail?.admin_incomplete === true, 'admin account incomplete', 10_000);
        await openPrinterPage(operator, 'system');
        await expect(bp(operator, 'mail-admin-incomplete')).toHaveText('Admin-Mailkonto unvollständig – Versand über Gast-Konto');
        await expect(bp(operator, 'mail-account')).toHaveText('Versand über Gast-Konto');
        await queueStop();
        const [first] = await mailSink.waitFor(1, 'alert through A');
        expect([first.login, first.envelope_from]).toEqual(['booth-test', MAIL_FROM]);

        await adminSet(admin, { 'mail[admin_fromAddress]': 'photobooth@example.com' });
        await openPrinterPage(operator, 'system');
        await expect(bp(operator, 'mail-admin-incomplete')).toHaveText('Admin-Mailkonto unvollständig – Versand über Gast-Konto');
        expect((await postRelease(operator)).body.ok).toBe(true);
        await boothPrint.waitFor((s) => !s.cups.queue_stopped, 'queue released');
        await sim.lp();
        const mails = await mailSink.waitFor(2, 'second alert through A');
        expect([mails[1].login, mails[1].envelope_from]).toEqual(['booth-test', MAIL_FROM]);

        await adminSet(admin, { 'mail[host]': 'smtp.example.com' });
        await boothPrint.waitFor((s) => s.mail?.configured === false, 'neither account can send', 10_000);
        await openPrinterPage(operator, 'system');
        await expect(bp(operator, 'mail-setup')).toHaveText(/^E-Mail nicht eingerichtet/);
        await expect(bp(operator, 'mail-admin-incomplete')).toBeHidden();
        expect((await postRelease(operator)).body.ok).toBe(true);
        await boothPrint.waitFor((s) => !s.cups.queue_stopped, 'queue released');
        await sim.lp();
        await expect.poll(async () => (await skipped()).length, { timeout: 10_000 }).toBe(1);
        expect((await skipped())[0].reason).toBe('not-set-up');
        await sleep(3_000);
        expect(await mailSink.messages()).toHaveLength(2);
    } finally {
        await adminSet(admin, { ...MAIL_SETTINGS, ...MAIL_ADMIN_OFF });
    }
});

test('T-8c-bc switch on, account complete; then switch off · printer status page → "Versand über Admin-Konto"; then "Versand über Gast-Konto" (FR-8c.33)', async ({ operator, admin }) => {
    await mailReady(admin);
    await adminSet(admin, MAIL_ADMIN_SETTINGS);
    await boothPrint.waitFor((s) => s.mail?.account === 'admin', 'admin account', 10_000);
    await openPrinterPage(operator, 'system');
    await expect(bp(operator, 'mail-account')).toHaveText('Versand über Admin-Konto');
    await expect(bp(operator, 'mail-admin-incomplete')).toBeHidden();
    await adminSet(admin, { 'mail[admin_account]': false });
    // The open page follows within T_ui.
    await expect(bp(operator, 'mail-account')).toHaveText('Versand über Gast-Konto', { timeout: 10_000 });
});

test('T-8c-bd admin browser · "Empfänger der Admin-Mails" R, save, alert; "nope", save; cleared, save, alert → alert to R; "nope" not saved, the setting marked; cleared → alert to A\'s sender address (FR-8c.35)', async ({ operator, admin }) => {
    await mailReady(admin);
    const input = admin.locator('[name="mail[admin_to]"]');
    const fill = async (to: string) => {
        await admin.goto('/admin/');
        await input.evaluate((el: HTMLInputElement, to) => {
            el.value = to;
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }, to);
    };
    const save = async () => {
        const reloaded = admin.waitForEvent('framenavigated', { predicate: (f) => f === admin.mainFrame(), timeout: 15_000 });
        await admin.locator('#save-admin-btn').click();
        await reloaded;
        await admin.waitForLoadState('load');
    };

    await fill(MAIL_STAFF);
    await save();
    await boothPrint.waitFor((s) => s.mail?.to === MAIL_STAFF && s.mail.to_set === true, 'recipient R', 10_000);
    await queueStop();
    const [first] = await mailSink.waitFor(1, 'alert to R');
    expect(first.envelope_to).toEqual([MAIL_STAFF]);

    await fill('nope');
    let posted = 0;
    admin.on('request', (r) => r.url().includes('/api/admin.php') && r.method() === 'POST' && posted++);
    await admin.locator('#save-admin-btn').click();
    await expect(admin.locator('#mail\\:mail_admin_to')).toHaveClass(/\brequired\b/);
    await sleep(1_000);
    expect(posted, 'nothing saved').toBe(0);
    await admin.goto('/admin/');
    await expect(input).toHaveValue(MAIL_STAFF);
    expect((await boothPrint.state()).mail?.to).toBe(MAIL_STAFF);

    await fill('');
    await save();
    await boothPrint.waitFor((s) => s.mail?.to === MAIL_FROM && s.mail.to_set === false, 'recipient cleared', 10_000);
    await openPrinterPage(operator, 'system');
    expect((await postRelease(operator)).body.ok).toBe(true);
    await boothPrint.waitFor((s) => !s.cups.queue_stopped, 'queue released');
    await sim.lp();
    const mails = await mailSink.waitFor(2, "alert to A's sender address");
    expect([mails[1].login, mails[1].envelope_to]).toEqual(['booth-test', [MAIL_FROM]]);
});
