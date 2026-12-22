// The guest backup mail account (FSD §8e, FR-8e.10–8e.15, NFR-8e.16) against upstream's
// api/sendPic.php and the test mail server: main account = MAIL_SETTINGS, backup account = another
// login and sender on the same server. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet } from '../../lib/booth';
import {
    MAIL_BACKUP_FROM, MAIL_BACKUP_LOGIN, MAIL_BACKUP_OFF, MAIL_BACKUP_SETTINGS, MAIL_FROM, MAIL_SETTINGS, MAIL_SILENT_PORT,
    mailReady, mailSink,
} from '../../lib/mail';
import {
    GUEST, MAIL_TEXT, T_MAIL_DONE, expectAdminLabels, mailDialog, mailLayer, mailMessage, openMailDialog, photoView, recipient,
    sendButton,
} from '../../lib/photo-mail';
import { mainLog } from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const MAIN_LOGIN = MAIL_SETTINGS['mail[username]'];
/** Appendix A. */
const T_MAIL_CONNECT = 8_000;

test.describe.configure({ mode: 'serial' });

test.beforeEach(async ({ admin }) => {
    await adminSet(admin, { 'mail[enabled]': true, ...MAIL_BACKUP_SETTINGS });
    await mailReady(admin);
});

test.afterEach(async ({ admin }) => {
    await mailSink.mode('ok');
    await adminSet(admin, { ...MAIL_SETTINGS, ...MAIL_BACKUP_OFF, 'dev[loglevel]': 1 });
});

/** Take a photo, open the mail dialog and send to the guest; resolves with the answer of api/sendPic.php. */
async function sendPhoto(booth: Page): Promise<any> {
    await photoView(booth);
    await openMailDialog(booth);
    return send(booth);
}

async function send(booth: Page): Promise<any> {
    await recipient(booth).fill(GUEST);
    const answer = booth.waitForResponse((r) => r.url().includes('/api/sendPic.php'), { timeout: 60_000 });
    await sendButton(booth).click();
    return (await answer).json();
}

async function expectNotSent(booth: Page) {
    await expect(mailLayer(booth)).toBeHidden();
    await expect(mailMessage(booth)).toHaveText(MAIL_TEXT.failed);
    await expect(recipient(booth)).toHaveValue(GUEST);
}

test('T-8e-q fresh config · admin mail section → block "Ersatzkonto für Gast-Mails", the switch off, six settings with their defaults, before the admin account (FR-8e.10)', async ({ admin }) => {
    // The defaults of a fresh config: unit test GuestMailAccountsTest.
    await adminSet(admin, MAIL_BACKUP_OFF);
    await admin.goto('/admin/');
    const field = (key: string) => admin.locator(`[name="mail[${key}]"]:not([type="hidden"])`);
    await expect(field('backup_account')).toHaveAttribute('type', 'checkbox');
    await expect(field('backup_account')).not.toBeChecked();
    await expect(field('backup_port')).toHaveValue('587');
    await expect(field('backup_secure')).toHaveValue('tls');
    for (const key of ['backup_host', 'backup_username', 'backup_password', 'backup_fromAddress']) {
        await expect(field(key), key).toHaveValue('');
    }
    const ids = await admin.evaluate(() => [...document.querySelectorAll('.adminSettingCard')].map((e) => e.id).filter((id) => id.startsWith('mail:')));
    expect(ids.indexOf('mail:mail_backup_heading')).toBeGreaterThan(ids.indexOf('mail:mail_port'));
    expect(ids.indexOf('mail:mail_backup_heading')).toBeLessThan(ids.indexOf('mail:mail_admin_heading'));
    await expectAdminLabels(admin, {
        'mail:mail_backup_heading': 'Ersatzkonto für Gast-Mails',
        'mail:mail_backup_account': 'Ersatzkonto für Gast-Mails verwenden',
    });
});

test('T-8e-r main account failing · send → "E-Mail gesendet"; one mail, through the backup account and from its address, same attachments (FR-8e.11)', async ({ booth }) => {
    expect((await sendPhoto(booth)).success).toBe(true);
    const [viaMain] = await mailSink.waitFor(1, 'through the main account');
    expect([viaMain.login, viaMain.envelope_from]).toEqual([MAIN_LOGIN, MAIL_FROM]);
    await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 2_000 });

    await mailSink.reset();
    await mailSink.mode('fail', MAIN_LOGIN);
    expect((await sendPhoto(booth)).success).toBe(true);
    await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sent);
    await booth.waitForTimeout(2_000);
    const mails = await mailSink.messages();
    expect(mails).toHaveLength(1);
    expect([mails[0].login, mails[0].envelope_from, mails[0].envelope_to]).toEqual([MAIL_BACKUP_LOGIN, MAIL_BACKUP_FROM, [GUEST]]);
    expect(mails[0].from).toContain(MAIL_BACKUP_FROM);
    expect(mails[0].tls).toBe(true);
    expect([mails[0].subject, mails[0].body]).toEqual([viaMain.subject, viaMain.body]);
    expect(mails[0].attachments.map((a) => a.content_type)).toEqual(viaMain.attachments.map((a) => a.content_type));
    expect(mails[0].attachments.length).toBeGreaterThan(0);
});

test('T-8e-s both accounts failing · send → "E-Mail konnte nicht gesendet werden …", the address kept (FR-8e.11)', async ({ booth }) => {
    await mailSink.mode('fail');
    const answer = await sendPhoto(booth);
    expect(answer.code).toBe('send');
    expect(answer.error, 'both tried').toMatch(/451.*451/);
    await expectNotSent(booth);
    expect(await mailSink.messages()).toHaveLength(0);
});

test('T-8e-t main account failing · backup account switched off; then on without its sender address → not sent both times (FR-8e.11)', async ({ booth, admin }) => {
    await mailSink.mode('fail', MAIN_LOGIN);
    await adminSet(admin, { 'mail[backup_account]': false });
    expect((await sendPhoto(booth)).code).toBe('send');
    await expectNotSent(booth);
    await adminSet(admin, { 'mail[backup_account]': true, 'mail[backup_fromAddress]': '' });
    expect((await sendPhoto(booth)).code).toBe('send');
    await expectNotSent(booth);
    expect(await mailSink.messages()).toHaveLength(0);
});

test('T-8e-u main account\'s server takes the whole mail and closes without an answer · send → "not sent"; one mail, none through the backup account (FR-8e.12)', async ({ booth }) => {
    await mailSink.mode('drop', MAIN_LOGIN);
    expect((await sendPhoto(booth)).code).toBe('send');
    await expectNotSent(booth);
    await booth.waitForTimeout(2_000);
    expect((await mailSink.messages()).map((m) => m.login)).toEqual([MAIN_LOGIN]);
});

test('T-8e-v main account\'s server silent · send → "E-Mail gesendet" through the backup account T_mail_connect to T_mail_connect + 5 s later (FR-8e.13)', async ({ booth, admin }) => {
    await adminSet(admin, { 'mail[port]': MAIL_SILENT_PORT });
    await photoView(booth);
    await openMailDialog(booth);
    const sentAt = Date.now();
    expect((await send(booth)).success).toBe(true);
    const took = Date.now() - sentAt;
    expect(took).toBeGreaterThanOrEqual(T_MAIL_CONNECT - 1_000);
    expect(took).toBeLessThanOrEqual(T_MAIL_CONNECT + 5_000);
    await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sent);
    expect((await mailSink.messages()).map((m) => m.login)).toEqual([MAIL_BACKUP_LOGIN]);
});

test('T-8e-x sent through the backup account · the main account accepts again, next photo → through the main account (FR-8e.14)', async ({ booth }) => {
    await mailSink.mode('fail', MAIN_LOGIN);
    expect((await sendPhoto(booth)).success).toBe(true);
    await mailSink.mode('ok');
    await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 2_000 });
    expect((await sendPhoto(booth)).success).toBe(true);
    expect((await mailSink.waitFor(2, 'both mails')).map((m) => m.login)).toEqual([MAIL_BACKUP_LOGIN, MAIN_LOGIN]);
});

test('T-8e-y dev.loglevel 0, main account failing · send → one main log line: account main, the server\'s answer with its code, sent via backup (FR-8e.15)', async ({ booth, admin }) => {
    await adminSet(admin, { 'dev[loglevel]': 0 });
    await mailSink.mode('fail', MAIN_LOGIN);
    const before = (await mainLog()).filter((l) => l.includes('photo mail: account failed')).length;
    expect((await sendPhoto(booth)).success).toBe(true);
    const lines = (await mainLog()).filter((l) => l.includes('photo mail: account failed'));
    expect(lines).toHaveLength(before + 1);
    const line = lines[lines.length - 1];
    expect(line).toContain('"account":"main"');
    expect(line).toContain('mail-sink temporary failure');
    expect(line).toContain('451');
    expect(line).toContain('"sent_via":"backup"');
});

test('T-8e-z dev.loglevel 2, both accounts failing · api/settings.php as a guest; send → both "secret"; no mail password in the main log (NFR-8e.16)', async ({ booth, admin }) => {
    await adminSet(admin, { 'dev[loglevel]': 2 });
    const js = await (await fetch(`${BASE}/api/settings.php`)).text();
    const config = JSON.parse(js.match(/const config = (\{.*?\});const environment/s)![1]);
    expect([config.mail.backup_username, config.mail.backup_password]).toEqual(['secret', 'secret']);
    expect(js).not.toContain(MAIL_BACKUP_SETTINGS['mail[backup_password]']);
    expect(js).not.toContain(MAIL_BACKUP_LOGIN);

    const before = await mainLog();
    await mailSink.mode('fail');
    expect((await sendPhoto(booth)).code).toBe('send');
    const added = (await mainLog()).filter((l) => !before.includes(l)).join('\n');
    expect(added).toContain('photo mail: account failed');
    for (const secret of [MAIL_BACKUP_SETTINGS['mail[backup_password]'], MAIL_SETTINGS['mail[password]']]) {
        expect(added).not.toContain(secret);
    }
});
