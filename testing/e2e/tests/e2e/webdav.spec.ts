// WebDAV photo upload (FSD §8f) the way staff and guests use it: staff set it
// up in the admin panel's WebDAV section, a guest takes a photo and opens the
// QR code with a phone. Test server: testing/stack/webdav. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect, snap } from '../../lib/fixtures';
import { adminSet, openBooth, resultPhoto, takePhoto } from '../../lib/booth';
import {
    DAV_ENDPOINT,
    PUBLIC_SITE,
    WEBDAV,
    WEBDAV_PASSWORD,
    WEBDAV_USER,
    boothFile,
    davGet,
    runnerUrl,
    fresh,
    resultQr,
    restoreUploads,
    sha256,
    webdavOn,
    webdavSettings,
} from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ browser }) => {
    // The WebDAV section is an "advanced" section, as upstream's FTP section.
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, { 'adminpanel[view]': 'advanced' });
    await page.close();
});

test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await restoreUploads(page);
    await adminSet(page, { 'adminpanel[view]': 'basic' });
    await page.close();
});

/** Texts of FR-8f.1/8f.6 in the booth's UI language (resources/lang). */
const TEXTS = {
    de: {
        section: 'WebDAV-Server',
        connected: 'Erfolgreich mit dem WebDAV-Server verbunden.',
        failed: 'Verbindung zum WebDAV-Server nicht möglich!',
        missing: 'Fehlende Parameter! Füllen Sie alle erforderlichen Eingaben aus.',
    },
    en: {
        section: 'WebDAV Server',
        connected: 'Successfully connected to the WebDAV server.',
        failed: 'Unable to connect to the WebDAV server!',
        missing: 'Missing parameters! Fill all required input.',
    },
};
async function texts(page: Page) {
    const lang = (await page.evaluate('config.ui.language')) as string;
    expect(Object.keys(TEXTS), `texts for UI language ${lang}`).toContain(lang);
    return TEXTS[lang as keyof typeof TEXTS];
}

const card = (admin: Page, key: string) => admin.locator(`[id="webdav:${key}"]`);
const field = (admin: Page, key: string) => admin.locator(`[name="webdav[${key}]"]:not([type="hidden"])`);
/** The visible on/off switch of a checkbox setting (the input itself is hidden). */
const toggle = (admin: Page, section: string, key: string) => admin.locator(`[id="${section}:${key}"] label.adminCheckbox`);
const checkbox = (admin: Page, section: string, key: string) =>
    admin.locator(`input[type="checkbox"][name="${section}[${key}]"]`);

async function openWebdavSection(admin: Page) {
    await admin.goto('/admin/');
    const nav = admin.locator('#nav-webdav');
    await expect(nav).toBeVisible();
    await nav.click();
    await expect(admin.locator('#webdav')).toBeVisible();
}

test('T-8f-a admin panel · "WebDAV-Server" section with exactly the settings of FR-8f.1 as cards, off and empty by default (FR-8f.1)', async ({ admin }) => {
    await adminSet(admin, webdavSettings());
    await openWebdavSection(admin);
    const t = await texts(admin);
    await expect(admin.locator('#nav-webdav')).toHaveText(t.section);
    await expect(admin.locator('#webdav h1')).toHaveText(t.section);
    const keys = ['enabled', 'url', 'username', 'password', 'test_connection', 'path', 'useForQr', 'website', 'delete'];
    for (const key of keys) {
        await expect(card(admin, key), `card ${key}`).toBeVisible();
        await expect(card(admin, key)).toHaveClass(/adminSettingCard/);
    }
    await expect(admin.locator('#webdav .adminSettingCard')).toHaveCount(keys.length);
    for (const key of ['enabled', 'useForQr', 'delete']) {
        await expect(checkbox(admin, 'webdav', key), `${key} off`).not.toBeChecked();
    }
    for (const key of ['url', 'username', 'password', 'path', 'website']) {
        await expect(field(admin, key), `${key} empty`).toHaveValue('');
    }
    // Gone since v0.88 (OD15): no base folder, title, URL template, gallery page or template location.
    for (const key of ['baseFolder', 'folder', 'title', 'urlTemplate', 'create_webpage', 'template_location']) {
        await expect(admin.locator(`[name="webdav[${key}]"]`), `no ${key}`).toHaveCount(0);
    }
    await expect(admin.locator('#test-webdav-connection')).toBeVisible();
    await card(admin, 'enabled').scrollIntoViewIfNeeded();
    await snap(admin, 'admin-webdav-section.png');
});

test('T-8f-h "Verbindung testen" · unsaved values: connected; wrong password: no connection; empty URL: missing, URL marked; nothing saved (FR-8f.6)', async ({ admin }) => {
    await adminSet(admin, webdavSettings());
    await openWebdavSection(admin);
    const t = await texts(admin);
    const press = async () => {
        const dialog = admin.waitForEvent('dialog');
        await admin.locator('#test-webdav-connection').click();
        const d = await dialog;
        const message = d.message();
        await d.accept();
        return message;
    };
    await field(admin, 'url').fill(DAV_ENDPOINT);
    await field(admin, 'username').fill(WEBDAV_USER);
    await field(admin, 'password').fill(WEBDAV_PASSWORD);
    expect(await press()).toBe(t.connected);
    await snap(admin, 'admin-webdav-connected.png');

    await field(admin, 'password').fill('wrong-password');
    expect(await press()).toBe(t.failed);

    await field(admin, 'url').fill('');
    expect(await press()).toBe(t.missing);
    await expect(card(admin, 'url')).toHaveClass(/required/);

    // The test saved nothing: a fresh page shows the stored (default) values.
    await admin.goto('/admin/');
    await expect(field(admin, 'url')).toHaveValue('');
    await expect(field(admin, 'username')).toHaveValue('');
});

test('T-8f-j WebDAV QR on, folder of several levels, Webseite …/photo.php?f= · the QR is Webseite + folder slugs + file name and opens the photo on a phone (FR-8f.7)', async ({ booth, admin, operator }) => {
    const id = fresh('qr');
    // A webspace's download script (test site /photo.php): it sends the file below the WebDAV root named by f.
    const website = `${PUBLIC_SITE}/photo.php?f=`;
    await webdavOn(admin, { path: `booth-tests/${id}/Party Gäste`, useForQr: true, website });
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    const url = await resultQr(booth);
    await snap(booth, 'result-screen-webdav-qr.png');
    expect(url, 'Webseite + folder levels as slugs + name, no slash after =').toBe(`${website}booth-tests/${id}/party-gaste/${name}`);
    // The guest's phone opens the address (operator role: a phone-sized browser).
    const res = await operator.goto(runnerUrl(url));
    expect(res?.status(), 'photo loads on the phone').toBe(200);
    expect(sha256(await res!.body()), 'the phone gets the photo').toBe(await boothFile(booth, 'images', name));
    expect((await davGet(`booth-tests/${id}/party-gaste/${name}`)).status).toBe(200);
    await snap(operator, 'phone-webdav-photo.png');
});

test('T-8f-l QR switches · WebDAV on switches FTP off at once, saved so; FTP on again switches WebDAV off (FR-8f.8)', async ({ admin }) => {
    await adminSet(admin, { ...webdavSettings({ enabled: true, url: DAV_ENDPOINT }), 'ftp[enabled]': true, 'ftp[useForQr]': true });
    await openWebdavSection(admin);
    await expect(checkbox(admin, 'ftp', 'useForQr')).toBeChecked();
    await toggle(admin, 'webdav', 'useForQr').click();
    await expect(checkbox(admin, 'webdav', 'useForQr')).toBeChecked();
    await expect(checkbox(admin, 'ftp', 'useForQr'), 'FTP QR off at once').not.toBeChecked();

    const saved = admin.waitForResponse((r) => r.url().includes('/api/admin.php') && r.request().method() === 'POST');
    const reloaded = admin.waitForEvent('framenavigated', { predicate: (f) => f === admin.mainFrame(), timeout: 15_000 });
    await admin.locator('#save-admin-btn').click();
    // The panel reloads at once; its body may be gone by then (as in lib/booth.ts adminSet).
    const body = await (await saved).json().catch(() => ({}));
    expect(body.status ?? 'success', JSON.stringify(body)).toBe('success');
    await reloaded;
    await admin.waitForLoadState('load');
    await expect(checkbox(admin, 'webdav', 'useForQr'), 'saved: WebDAV on').toBeChecked();
    await expect(checkbox(admin, 'ftp', 'useForQr'), 'saved: FTP off').not.toBeChecked();

    await admin.locator('#nav-ftp').click();
    await toggle(admin, 'ftp', 'useForQr').click();
    await expect(checkbox(admin, 'ftp', 'useForQr')).toBeChecked();
    await expect(checkbox(admin, 'webdav', 'useForQr'), 'WebDAV QR off at once').not.toBeChecked();
});

test('T-8f-ab Webseite · a changed value without https:// is refused with its text, the old value kept; https:// saved trimmed; an unchanged http:// value kept (FR-8f.16)', async ({ admin }) => {
    // Appendix C, translation key website_https_required: German or English, by the panel's language.
    const REFUSED = /^(Webseite muss mit https:\/\/ beginnen|Website must start with https:\/\/)$/;
    await adminSet(admin, webdavSettings({ website: 'https://example.de/old/' }));
    const ftpBefore = await (async () => {
        await admin.goto('/admin/');
        return admin.locator('input[name="ftp[website]"]').inputValue();
    })();
    expect(ftpBefore, "the stack's FTP Webseite is http:// (photobooth-setup)").toMatch(/^http:\/\//);

    for (const bad of ['http://example.de/', 'example.de/']) {
        await admin.goto('/admin/');
        await field(admin, 'website').fill(bad);
        let saved = false;
        admin.on('request', (r) => {
            if (r.url().includes('/api/admin.php') && r.method() === 'POST') saved = true;
        });
        await admin.locator('#save-admin-btn').click();
        const note = card(admin, 'website').locator('.booth-website-refused');
        await expect(note, `${bad}: refused`).toBeVisible();
        await expect(note).toHaveText(REFUSED);
        await snap(admin, 'T-8f-ab-refused');
        await admin.waitForTimeout(500);
        expect(saved, `${bad}: not sent`).toBe(false);
        await admin.goto('/admin/');
        await expect(field(admin, 'website'), `${bad}: old value kept`).toHaveValue('https://example.de/old/');
    }

    // The server refuses it as well (a save without the panel's check).
    const answer = (await admin.evaluate(`(async () => {
        const data = new FormData(document.querySelector('form'));
        data.set('webdav[website]', 'http://example.de/direct/');
        data.append('type', 'config');
        data.append(csrf.key, csrf.token);
        const res = await fetch('../api/admin.php', { method: 'POST', body: data });
        return res.status;
    })()`)) as number;
    expect(answer).toBe(200);
    await admin.goto('/admin/');
    await expect(field(admin, 'website'), 'server kept the old value').toHaveValue('https://example.de/old/');

    // https:// is saved, trimmed; the unchanged http:// FTP Webseite stays as it was.
    await adminSet(admin, { 'webdav[website]': '  https://example.de/p.php?f= ' });
    await admin.goto('/admin/');
    await expect(field(admin, 'website')).toHaveValue('https://example.de/p.php?f=');
    await expect(admin.locator('input[name="ftp[website]"]'), 'unchanged http:// value kept').toHaveValue(ftpBefore);

    await adminSet(admin, webdavSettings());
});
