// WebDAV only over HTTPS with a checked certificate (FSD NFR-15.14–15.16), against the test WebDAV server's
// TLS listeners (testing/stack/webdav/tls.conf). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, printFromResult, resultPhoto, takePhoto } from '../../lib/booth';
import { WEBDAV, WEBDAV_TLS, boothFile, davGet, davLog, mainLog, restoreUploads, uploadsSettled, webdavOn } from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
// Appendix C text (de) or its en translation: the test stack's panel language is en.
const REFUSED = /^(WebDAV-Adresse muss mit https:\/\/ beginnen|The WebDAV address must start with https:\/\/)$/;

// Log level 1 as in event mode (FR-16b.12): level 0 writes errors only, not the refusal WARNINGs.
test.describe.configure({ mode: 'serial' });

test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await restoreUploads(page);
    await adminSet(page, { 'adminpanel[view]': 'basic' });
    await page.close();
});

async function hook(op: string, query = ''): Promise<Record<string, any>> {
    const r = await fetch(`${BASE}/api/booth/test.php?op=${op}${query}`, { method: 'POST' });
    const body = await r.json();
    expect(body.ok, `${op}: ${JSON.stringify(body)}`).toBe(true);
    return body;
}

/** Takes a photo with the WebDAV upload as set; returns its name, upload result and the new main log lines. */
async function photo(booth: Page) {
    const before = await mainLog();
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    const settled = await uploadsSettled(name);
    const added = (await mainLog()).filter((l) => !before.includes(l));
    return { name, settled, added };
}

test('T-15-o http:// address by hand, then an https:// one redirecting to http:// · nothing sent over HTTP, one WARNING each, photo flow goes on (NFR-15.14)', async ({ booth, admin }) => {
    await webdavOn(admin, {}, { 'ftp[enabled]': false, 'dev[loglevel]': 1 });

    // (a) An http:// address written into the config file by hand (the panel would refuse it).
    await hook('webdav-url', '&url=' + encodeURIComponent(`${WEBDAV}/dav/`));
    const httpBefore = (await davLog('http')).length;
    const plain = await photo(booth);
    expect(plain.settled.sections.webdav, 'upload failed').toBe('failed');
    expect((await davLog('http')).length, 'no request on the HTTP side').toBe(httpBefore);
    const plainWarn = plain.added.filter((l) => l.includes('[WARNING]') && l.includes('WebDAV upload refused') && l.includes(plain.name));
    expect(plainWarn, plain.added.join('\n')).toHaveLength(1);
    expect(plainWarn[0]).toContain('not https://');
    await boothFile(booth, 'images', plain.name);
    const print = await printFromResult(booth);
    expect(print.status, 'a print is possible').toBe(200);

    // (b) An https:// address whose server redirects every request to http://.
    await hook('webdav-url', '&url=' + encodeURIComponent(`${WEBDAV_TLS}/redirect/dav/`));
    const tlsBefore = (await davLog('tls-443')).length;
    const redirected = await photo(booth);
    expect(redirected.settled.sections.webdav).toBe('failed');
    expect((await davLog('http')).length, 'no request on the HTTP side after the redirect').toBe(httpBefore);
    expect((await davLog('tls-443')).slice(tlsBefore).some((l) => l.status === 302), 'the redirect was answered over TLS').toBe(true);
    const warn = redirected.added.filter((l) => l.includes('[WARNING]') && l.includes('WebDAV upload refused') && l.includes(redirected.name));
    expect(warn, redirected.added.join('\n')).toHaveLength(1);
    expect(warn[0]).toContain('redirect to http://');
});

test('T-15-p valid https:// address · photo on the WebDAV server, sent over TLS (NFR-15.14)', async ({ booth, admin }) => {
    const folder = await webdavOn(admin, {}, { 'ftp[enabled]': false });
    const httpBefore = (await davLog('http')).length;
    const tlsBefore = (await davLog('tls-443')).length;
    const { name, settled } = await photo(booth);
    expect(settled.sections.webdav).toBe('done');
    // Counted before this runner reads the photo back over plain HTTP (davGet).
    expect((await davLog('http')).length, 'nothing over plain HTTP').toBe(httpBefore);
    const puts = (await davLog('tls-443')).slice(tlsBefore).filter((l) => l.method === 'PUT');
    expect(puts.some((l) => l.path.endsWith(`/images/${name}`) && l.auth), 'PUT over TLS with the login').toBe(true);
    expect((await davGet(`${folder}/images/${name}`)).sha256).toBe(await boothFile(booth, 'images', name));
});

for (const [label, port] of [
    ['self-signed', 8444],
    ['expired', 8445],
    ['other host', 8446],
] as const) {
    test(`T-15-q ${label} certificate · handshake ended, no upload, no login sent, WARNING, photo flow goes on (NFR-15.15)`, async ({ booth, admin }) => {
        await webdavOn(admin, { url: `${WEBDAV_TLS}:${port}/dav/` }, { 'ftp[enabled]': false, 'dev[loglevel]': 1 });
        const { name, settled, added } = await photo(booth);
        expect(settled.sections.webdav).toBe('failed');
        expect(await davLog(`tls-${port}`), 'no request reached the server').toEqual([]);
        const warn = added.filter((l) => l.includes('[WARNING]') && l.includes('WebDAV upload refused') && l.includes(name));
        expect(warn, added.join('\n')).toHaveLength(1);
        expect(warn[0]).toContain('certificate refused');
        await boothFile(booth, 'images', name);
    });
}

test('T-15-r admin panel · http:// and host-only addresses refused with the Appendix C text, old value kept; " https://…" saved trimmed (NFR-15.16)', async ({ admin }) => {
    await adminSet(admin, { 'adminpanel[view]': 'advanced', 'webdav[url]': 'https://dav.example/old/' });
    for (const typed of ['http://dav.example', 'dav.example']) {
        await admin.goto('/admin/');
        const input = admin.locator('input[name="webdav[url]"]');
        await input.fill(typed);
        let posted = false;
        const watch = (r: { url(): string; method(): string }) => {
            if (r.url().includes('/api/admin.php') && r.method() === 'POST') posted = true;
        };
        admin.on('request', watch);
        await admin.locator('#save-admin-btn').click();
        const note = admin.locator('[id="webdav:url"] .booth-webdav-https');
        await expect(note).toBeVisible();
        await expect(note).toHaveText(REFUSED);
        await admin.waitForTimeout(1_500);
        admin.off('request', watch);
        expect(posted, `${typed}: not sent to the server`).toBe(false);
        await admin.goto('/admin/');
        await expect(input).toHaveValue('https://dav.example/old/');
    }

    // The server refuses it too (a form sent past the panel's check).
    await admin.goto('/admin/');
    const status = await admin.evaluate(async () => {
        const data = new FormData(document.querySelector('form') as HTMLFormElement);
        data.set('webdav[url]', 'http://dav.example/');
        data.append('type', 'config');
        // @ts-expect-error page globals
        if (typeof csrf !== 'undefined') data.append(csrf.key, csrf.token);
        const r = await fetch('../api/admin.php', { method: 'POST', body: data });
        return (await r.json()).status;
    });
    expect(status).toBe('success');
    await admin.goto('/admin/');
    await expect(admin.locator('input[name="webdav[url]"]')).toHaveValue('https://dav.example/old/');

    // Leading space: trimmed, then saved.
    await adminSet(admin, { 'webdav[url]': ' https://dav.example/new/' });
    await admin.goto('/admin/');
    await expect(admin.locator('input[name="webdav[url]"]')).toHaveValue('https://dav.example/new/');
});
