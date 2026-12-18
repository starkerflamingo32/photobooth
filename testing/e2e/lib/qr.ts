// QR code (FSD §8g): admin defaults, the slow test WebDAV proxy and helpers
// shared by the integration and e2e QR tests.
import { expect, type Page } from '@playwright/test';
import jsQR from 'jsqr';
import { PNG } from 'pngjs';
import { WEBDAV, WEBDAV_TLS } from './webdav';

/** The QR settings of a fresh config (§8g.2), plus the test stack's result position. */
export const QR_DEFAULTS: Record<string, string | boolean> = {
    'qr[enabled]': true,
    'qr[result]': 'right right--bottom',
    'qr[short_text]': '',
    'qr[show_button]': false,
    'qr[show_login]': false,
    'qr[login_user_label]': 'Benutzer',
    'qr[login_user]': '',
    'qr[login_password_label]': 'Passwort',
    'qr[login_password]': '',
};

/** WebDAV endpoint through the slow proxy: each PUT held `ms` (testing/stack/webdav/slow.php). */
export const slowDav = (ms: number) => `${WEBDAV_TLS}:8443/slow/${ms}/dav/`;

/** The PUTs the slow proxy has finished: time (ms), status, path. */
export async function slowLog(): Promise<{ t: number; status: number; path: string }[]> {
    const text = await (await fetch(`${process.env.WEBDAV_SLOW_RUNNER_URL ?? `${WEBDAV}:8098`}/log`)).text();
    return text
        .split('\n')
        .filter(Boolean)
        .map((l) => {
            const [t, status, path] = l.split(' ');
            return { t: Number(t), status: Number(status), path };
        });
}

/** The FTP password the admin panel holds now (to put it back after a test). */
export async function ftpPassword(admin: Page): Promise<string> {
    await admin.goto('/admin/');
    const value = await admin.locator('input[name="ftp[password]"]').inputValue();
    expect(value, 'FTP password set in the test stack').not.toBe('');
    return value;
}

/** The QR code text in a PNG, or null when none is found. */
export function tryDecode(png: Buffer): string | null {
    const img = PNG.sync.read(png);
    const code = jsQR(new Uint8ClampedArray(img.data.buffer, img.data.byteOffset, img.data.length), img.width, img.height);
    return code ? code.data : null;
}
