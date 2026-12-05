// Mail alerts on the printer status page end to end (FSD §8c, FR-8c.16,
// FR-8c.18, FR-8c.19): the switch, "not set up", and the outbox status.
// Test IDs are the test plan's.
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type LogEntry } from '../../lib/booth-print';
import { adminSet } from '../../lib/booth';
import { bp, openPrinterPage, postRelease } from '../../lib/printer-page';
import { MAIL_FROM, MAIL_SETTINGS, MAIL_STAFF, mailReady, mailSink } from '../../lib/mail';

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
    await openPrinterPage(operator);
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
        await openPrinterPage(operator);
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
    await openPrinterPage(operator);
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

test('T-8c-aa printer page "Empfänger ändern": an address, then "nope" (refused), then empty (the sender address); each printer error mailed to the address shown (FR-8c.22)', async ({ operator, admin }) => {
    await mailReady(admin);
    await openPrinterPage(operator);
    const shown = bp(operator, 'mail-to');
    await expect(shown).toHaveText(`E-Mail an ${MAIL_FROM} (Absenderadresse)`);
    await expect(bp(operator, 'mail-to-entry')).toBeHidden();

    // 1. An address: used for the next alert.
    await bp(operator, 'mail-to-change').click();
    await expect(bp(operator, 'mail-to-value')).toHaveValue('');
    await bp(operator, 'mail-to-value').fill(MAIL_STAFF);
    await bp(operator, 'mail-to-save').click();
    await expect(shown).toHaveText(`E-Mail an ${MAIL_STAFF}`);
    await expect(bp(operator, 'mail-to-entry')).toBeHidden();
    await queueStop();
    const [first] = await mailSink.waitFor(1, 'mail to the entered recipient');
    expect(first.envelope_to).toEqual([MAIL_STAFF]);

    // 2. Not an address: refused, the recipient unchanged.
    await bp(operator, 'mail-to-change').click();
    await expect(bp(operator, 'mail-to-value')).toHaveValue(MAIL_STAFF);
    await bp(operator, 'mail-to-value').fill('nope');
    await bp(operator, 'mail-to-save').click();
    await expect(bp(operator, 'mail-to-invalid')).toHaveText('Ungültige E-Mail-Adresse');
    await expect(bp(operator, 'mail-to-entry')).toBeVisible();
    expect((await boothPrint.state()).mail?.to).toBe(MAIL_STAFF);
    await bp(operator, 'mail-to-cancel').click();
    await expect(bp(operator, 'mail-to-entry')).toBeHidden();
    await expect(shown).toHaveText(`E-Mail an ${MAIL_STAFF}`);

    // 3. Empty: the sender address again.
    await bp(operator, 'mail-to-change').click();
    await bp(operator, 'mail-to-value').fill('');
    await bp(operator, 'mail-to-save').click();
    await expect(shown).toHaveText(`E-Mail an ${MAIL_FROM} (Absenderadresse)`);
    // A new stop: release the queue, then the next job hits the empty tray again.
    expect((await postRelease(operator)).body.ok).toBe(true);
    await boothPrint.waitFor((s) => !s.cups.queue_stopped, 'queue released');
    await sim.lp();
    await boothPrint.waitFor((s) => s.cups.queue_stopped, 'queue stopped again');
    const mails = await mailSink.waitFor(2, 'mail to the sender address');
    expect(mails[1].envelope_to).toEqual([MAIL_FROM]);
    expect(mails).toHaveLength(2);
    const changes = (await boothPrint.log()).filter((e) => e.event === 'mail-to');
    expect(changes.map((e) => [e.to ?? null, e.old ?? null])).toEqual([
        [MAIL_STAFF, null],
        [null, MAIL_STAFF],
    ]);
    expect((await boothPrint.log()).filter((e) => e.event === 'mail-to-refused')).toHaveLength(1);
});
