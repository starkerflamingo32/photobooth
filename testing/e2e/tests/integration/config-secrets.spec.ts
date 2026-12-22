// No passwords or PINs in the configuration the booth sends to pages (FSD NFR-15.12). Test IDs are the test plan's.
import type { APIRequestContext } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { LOGIN, adminSet, login, openBooth, resultPhoto, takePhoto, withLogin } from '../../lib/booth';
import { uploadsSettled } from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const QR_LOGIN = 'qr-guest-login-4711';
const PIN = '7351';
const RENTAL_PIN = '8642';
const STAFF_PIN = '730264';
// Any password_hash() output (bcrypt, argon2): a 4-digit PIN's hash is found again offline in seconds.
const HASH = /\$(2[aby]|argon2i|argon2id)\$/;

test.describe.configure({ mode: 'serial' });

/** The page configuration as api/settings.php sends it, parsed. */
async function pageConfig(request: APIRequestContext): Promise<{ raw: string; config: Record<string, any> }> {
    const r = await request.get(`${BASE}/api/settings.php`);
    expect(r.status()).toBe(200);
    const raw = await r.text();
    const m = /const config = (\{.*?\});/s.exec(raw);
    expect(m, 'config in settings.php').not.toBeNull();
    return { raw, config: JSON.parse(m![1]) };
}

test('T-15-l passwords and PINs set · not in api/settings.php with or without a session; QR login sent; admin panel, upload and login still work (NFR-15.12)', async ({ admin, booth, playwright }) => {
    await admin.goto('/admin/');
    const secrets = {
        ftp: await admin.locator('input[name="ftp[password]"]').inputValue(),
        mail: await admin.locator('input[name="mail[password]"]').inputValue(),
        adminMail: 'test-only-admin-mail-4712',
        backupMail: 'test-only-backup-mail-4713',
    };
    expect(secrets.ftp, 'FTP password set in the test stack').not.toBe('');
    expect(secrets.mail, 'mail password set in the test stack').not.toBe('');

    await withLogin(admin, async () => {
        await login(admin);
        await adminSet(admin, {
            'login[pin]': PIN,
            'login[rental_keypad]': true,
            'login[rental_pin]': RENTAL_PIN,
            'login[staff_pin]': STAFF_PIN,
            'mail[admin_password]': secrets.adminMail,
            'mail[backup_password]': secrets.backupMail,
            'qr[login_password]': QR_LOGIN,
        });

        const anonymous = await playwright.request.newContext();
        const answers = { 'no session': await pageConfig(anonymous), 'admin session': await pageConfig(admin.request) };
        await anonymous.dispose();
        for (const [who, { raw, config }] of Object.entries(answers)) {
            for (const [name, value] of Object.entries({ ...secrets, login: LOGIN.password })) {
                expect(raw.includes(value), `${who}: ${name} password not sent`).toBe(false);
            }
            expect(raw, `${who}: no password or PIN hash`).not.toMatch(HASH);
            expect(config.login.password, who).toBe('secret');
            expect(config.login.pin, who).toBe('secret');
            expect(config.login.rental_pin, who).toBe('secret');
            expect(config.login.staff_pin, who).toBe('secret');
            expect(raw.includes(STAFF_PIN), `${who}: staff PIN not sent`).toBe(false);
            expect(config.mail.password, who).toBe('secret');
            expect(config.ftp.password, who).toBe('secret');
            expect(config.qr.login_password, `${who}: QR login is for guests`).toBe(QR_LOGIN);
        }

        // An unchanged save keeps every password (the form has them from the server, not from settings.php).
        await adminSet(admin, { 'qr[login_password]': QR_LOGIN });
        await admin.goto('/admin/');
        expect(await admin.locator('input[name="ftp[password]"]').inputValue()).toBe(secrets.ftp);
        expect(await admin.locator('input[name="mail[password]"]').inputValue()).toBe(secrets.mail);

        // Login with the password still works.
        const fresh = await admin.context().browser()!.newContext({ baseURL: BASE });
        const page = await fresh.newPage();
        await login(page);
        await page.goto('/admin/');
        await expect(page.locator('#save-admin-btn')).toBeAttached();
        await fresh.close();
    });

    // The FTP upload with the kept password still works.
    await openBooth(booth);
    await takePhoto(booth);
    const settled = await uploadsSettled(await resultPhoto(booth));
    expect(Object.values(settled.sections), 'upload done').toContain('done');

    await adminSet(admin, { 'login[rental_keypad]': false, 'mail[admin_password]': '', 'mail[backup_password]': '', 'qr[login_password]': '' });
});
