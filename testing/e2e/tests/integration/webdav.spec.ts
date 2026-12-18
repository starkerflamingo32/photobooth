// WebDAV photo upload (FSD §8f) against the test WebDAV server
// (testing/stack/webdav). Test IDs are the test plan's.
import { readFileSync } from 'node:fs';
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, resultPhoto, stage, takePhoto } from '../../lib/booth';
import {
    BASE_FOLDER,
    DAV_ENDPOINT,
    WEBDAV,
    WEBDAV_TLS,
    WEBDAV_PASSWORD,
    boothFile,
    davGet,
    deletePhoto,
    fresh,
    ftpGet,
    mainLog,
    publicGet,
    restoreUploads,
    decodeQr,
    sha256,
    uploadsSettled,
    webdavOn,
    webdavSettings,
} from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

test.describe.configure({ mode: 'serial' });

// Every spec leaves the stack as it found it: WebDAV off, FTP upload and FTP QR on.
test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await restoreUploads(page);
    await page.close();
});

/** Takes a photo and waits for its background uploads (FSD §8g.4) to end. */
async function photo(booth: Page): Promise<string> {
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    await uploadsSettled(name);
    return name;
}

/**
 * Photo `name` on the WebDAV server, in the layout without the gallery page (FR-8f.2, v0.84: straight into the
 * storage folder) and in the gallery page's images/ + thumbs/: SHA-256 of the straight-in file and the three
 * statuses [straight in, images/, thumbs/].
 */
async function onWebdav(folder: string, name: string) {
    const [flat, image, thumb] = await Promise.all([davGet(`${folder}/${name}`), davGet(`${folder}/images/${name}`), davGet(`${folder}/thumbs/${name}`)]);
    return { image: flat.sha256, status: [flat.status, image.status, thumb.status] };
}
const STRAIGHT_IN = [200, 404, 404];
const NOWHERE = [404, 404, 404];

test('T-8f-b WebDAV on, fresh folder, gallery page off · photo straight into the folder, byte-identical; no thumbnail or subfolder (FR-8f.2)', async ({ booth, admin }) => {
    const folder = await webdavOn(admin);
    const name = await photo(booth);
    // The upload runs in the background (FR-8g.9); photo() waited for its end.
    const remote = await onWebdav(folder, name);
    expect(remote.status, 'photo straight in; no images/ or thumbs/').toEqual(STRAIGHT_IN);
    expect(remote.image).toBe(await boothFile(booth, 'images', name));
    const listing = await davGet(`${folder}/`);
    expect(listing.text, 'no subfolder in the storage folder').not.toMatch(/\/(images|thumbs)\//);
});

test('T-8f-d FTP and WebDAV on · both; FTP off · WebDAV only; WebDAV off · FTP only (FR-8f.3)', async ({ booth, admin }) => {
    const folder = await webdavOn(admin, {}, { 'ftp[enabled]': true });
    const both = await photo(booth);
    const image = await boothFile(booth, 'images', both);
    expect((await onWebdav(folder, both)).image, 'photo 1 on WebDAV').toBe(image);
    expect((await ftpGet(`booth/event/images/${both}`)).sha256, 'photo 1 on web-ftp').toBe(image);

    await adminSet(admin, { 'ftp[enabled]': false });
    const webdavOnly = await photo(booth);
    expect((await onWebdav(folder, webdavOnly)).image, 'photo 2 on WebDAV').toBe(await boothFile(booth, 'images', webdavOnly));
    expect((await ftpGet(`booth/event/images/${webdavOnly}`)).status, 'photo 2 not on web-ftp').toBe(404);

    await adminSet(admin, { 'ftp[enabled]': true, 'webdav[enabled]': false });
    const ftpOnly = await photo(booth);
    expect((await ftpGet(`booth/event/images/${ftpOnly}`)).sha256, 'photo 3 on web-ftp').toBe(await boothFile(booth, 'images', ftpOnly));
    expect((await onWebdav(folder, ftpOnly)).status, 'photo 3 not on WebDAV').toEqual(NOWHERE);
});

const failing: [string, Record<string, string>, string][] = [
    ['closed port', { url: `${WEBDAV_TLS}:81/dav/` }, `${WEBDAV_TLS}:81/dav/`],
    ['wrong password', { password: 'wrong-password' }, DAV_ENDPOINT],
];
for (const [label, values, url] of failing) {
    test(`T-8f-e WebDAV failing (${label}), loglevel 0 · result screen, ERROR naming photo and URL, no password (FR-8f.4)`, async ({ booth, admin }) => {
        await webdavOn(admin, values, { 'dev[loglevel]': 0 });
        const before = await mainLog();
        const name = await photo(booth);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
        expect(await boothFile(booth, 'images', name), 'photo kept on the booth').toMatch(/^[0-9a-f]{64}$/);
        const added = (await mainLog()).filter((l) => !before.includes(l));
        const error = added.find((l) => l.includes('[ERROR]') && l.includes('WebDAV upload failed') && l.includes(name));
        expect(error, added.join('\n')).toBeTruthy();
        expect(error, 'the WebDAV URL in the log line').toContain(url);
        for (const secret of [WEBDAV_PASSWORD, 'wrong-password']) {
            expect(added.join('\n'), 'password not logged').not.toContain(secret);
        }
    });
}

test('T-8f-f WebDAV server that never answers · upload ends at most 5 + 15 + 10 s after the photo, ERROR logged (FR-8f.5)', async ({ booth, admin }) => {
    test.setTimeout(240_000);
    // The silent server must not hold an FTP upload in the same queue: WebDAV only.
    await webdavOn(admin, { url: `${WEBDAV_TLS}:8099/` }, { 'dev[loglevel]': 0, 'ftp[enabled]': false });
    try {
        const before = await mainLog();
        await openBooth(booth);
        await takePhoto(booth);
        const name = await resultPhoto(booth);
        const shown = Date.now();
        const settled = await uploadsSettled(name, 120_000);
        console.log(`upload ended ${settled.at - shown} ms after the photo view`);
        expect(settled.sections.webdav, 'the upload failed').toBe('failed');
        expect(settled.at - shown).toBeLessThanOrEqual((5 + 15 + 10) * 1000);
        const added = (await mainLog()).filter((l) => !before.includes(l));
        expect(added.some((l) => l.includes('[ERROR]') && l.includes('WebDAV upload failed') && l.includes(name)), added.join('\n')).toBe(true);
    } finally {
        await adminSet(admin, { 'ftp[enabled]': true });
    }
});

test('T-8f-i no CSRF token · api/testWebdavConnection.php answers 403, no connection result (FR-8f.6)', async () => {
    const body = new URLSearchParams({ 'webdav[url]': DAV_ENDPOINT, 'webdav[username]': 'booth', 'webdav[password]': WEBDAV_PASSWORD });
    const r = await fetch(`${BASE}/api/testWebdavConnection.php`, { method: 'POST', body });
    const text = await r.text();
    expect(r.status, text).toBe(403);
    expect(text).not.toContain('webdav:');
});

test('T-8f-o delete on · the photo\'s files gone in both layouts; delete off · kept (FR-8f.9)', async ({ booth, admin }) => {
    const folder = fresh('del');
    const where = await webdavOn(admin, { folder, delete: true });
    const gone = await photo(booth);
    expect((await onWebdav(where, gone)).status).toEqual(STRAIGHT_IN);
    const answer = await deletePhoto(booth, gone);
    expect(answer.success, JSON.stringify(answer)).toBe(true);
    expect((await onWebdav(where, gone)).status, 'deleted on the server').toEqual(NOWHERE);

    // Uploaded with the gallery page on (images/ + thumbs/), deleted after switching it off.
    await webdavOn(admin, { folder, delete: true, create_webpage: true });
    const older = await photo(booth);
    expect((await onWebdav(where, older)).status, 'gallery layout').toEqual([404, 200, 200]);
    await webdavOn(admin, { folder, delete: true, create_webpage: false });
    expect((await deletePhoto(booth, older)).success).toBe(true);
    expect((await onWebdav(where, older)).status, 'deleted in the gallery layout').toEqual(NOWHERE);

    await adminSet(admin, { 'webdav[delete]': false });
    const kept = await photo(booth);
    expect((await deletePhoto(booth, kept)).success).toBe(true);
    expect((await onWebdav(where, kept)).status, 'kept on the server').toEqual(STRAIGHT_IN);
});

test('T-8f-p create_webpage on · index.php = template and config.inc.php written once; page lists both photos (FR-8f.10)', async ({ booth, admin }) => {
    const folder = fresh('web');
    const title = 'Gallery Test';
    await webdavOn(admin, { folder, title, create_webpage: true });
    // Upstream's slug rule (SlugUtility): the title's storage folder.
    const slugFolder = `${BASE_FOLDER}/${folder}/gallery-test`;
    const first = await photo(booth);
    const index1 = await davGet(`${slugFolder}/index.php`);
    const config1 = await davGet(`${slugFolder}/config.inc.php`);
    expect(index1.status, 'index.php uploaded').toBe(200);
    expect(index1.sha256, 'index.php is the template').toBe(sha256(readFileSync('/work/template-index.php')));
    expect(config1.status, 'config.inc.php uploaded').toBe(200);
    expect(config1.text).toContain("'title' => 'Gallery Test'");

    const second = await photo(booth);
    const index2 = await davGet(`${slugFolder}/index.php`);
    const config2 = await davGet(`${slugFolder}/config.inc.php`);
    expect(index2.etag, 'index.php not written again').toBe(index1.etag);
    expect(config2.etag, 'config.inc.php not written again').toBe(config1.etag);

    const page = await publicGet(`${WEBDAV}/${slugFolder}/`);
    expect(page.status, 'gallery page runs on the server').toBe(200);
    expect(page.text).toContain('Gallery Test');
    for (const name of [first, second]) expect(page.text, `page lists ${name}`).toContain(name);
});

test('T-8f-r create_webpage switch · labelled, off by default; off: no page written; on: page; off again: photo uploaded, page unchanged (FR-8f.12)', async ({ booth, admin }) => {
    // The switch in the admin panel: its label in the booth's UI language, off by default.
    // The WebDAV section is an "advanced" section, as upstream's FTP section (as in the e2e test).
    await adminSet(admin, { ...webdavSettings(), 'adminpanel[view]': 'advanced' });
    try {
        await admin.goto('/admin/');
        await admin.locator('#nav-webdav').click();
        const lang = (await admin.evaluate('config.ui.language')) as string;
        const label = { de: 'Eine Webseite im WebDAV-Ordner erstellen', en: 'Create webpage on WebDAV folder' }[lang];
        expect(label, `label for UI language ${lang}`).toBeTruthy();
        const card = admin.locator('[id="webdav:create_webpage"]');
        await expect(card).toBeVisible();
        await expect(card).toContainText(label!);
        await expect(admin.locator('input[type="checkbox"][name="webdav[create_webpage]"]')).not.toBeChecked();
    } finally {
        await adminSet(admin, { 'adminpanel[view]': 'basic' });
    }

    const folder = fresh('nopage');
    const where = await webdavOn(admin, { folder });
    const first = await photo(booth);
    expect((await onWebdav(where, first)).status, 'photo 1 straight in, no subfolder or thumbnail').toEqual(STRAIGHT_IN);
    expect((await davGet(`${where}/index.php`)).status, 'no index.php while off').toBe(404);
    expect((await davGet(`${where}/config.inc.php`)).status, 'no config.inc.php while off').toBe(404);

    await webdavOn(admin, { folder, create_webpage: true });
    const second = await photo(booth);
    expect((await onWebdav(where, second)).status, 'photo 2 in the gallery layout').toEqual([404, 200, 200]);
    const index = await davGet(`${where}/index.php`);
    const config = await davGet(`${where}/config.inc.php`);
    expect(index.status, 'index.php after switching on').toBe(200);
    expect(config.status, 'config.inc.php after switching on').toBe(200);

    await webdavOn(admin, { folder, create_webpage: false });
    const third = await photo(booth);
    expect((await onWebdav(where, third)).status, 'photo 3 straight in').toEqual(STRAIGHT_IN);
    expect((await davGet(`${where}/index.php`)).etag, 'page left as it was').toBe(index.etag);
    expect((await davGet(`${where}/config.inc.php`)).etag).toBe(config.etag);
});

test('T-8f-q WebDAV login set · api/settings.php carries "secret" for username and password (NFR-8f.11)', async ({ admin }) => {
    await webdavOn(admin);
    const r = await fetch(`${BASE}/api/settings.php`);
    const js = await r.text();
    const config = JSON.parse(js.match(/const config = (\{.*?\});const environment/s)![1]);
    expect(config.webdav.username).toBe('secret');
    expect(config.webdav.password).toBe('secret');
    expect(js).not.toContain(WEBDAV_PASSWORD);
});

/** The stack's FTP upload (photobooth-setup apply-config): folder booth, title event, gallery page on. */
const FTP_STACK = { 'ftp[enabled]': true, 'ftp[useForQr]': true, 'ftp[folder]': 'booth', 'ftp[title]': 'event', 'ftp[create_webpage]': true, 'ftp[delete]': false };

test('T-8f-y FTP, gallery page off · photo straight into <folder>/<title>, no thumbnail; QR = Webseite + name; delete removes it (FR-8f.13)', async ({ booth, admin }) => {
    await adminSet(admin, { ...webdavSettings(), ...FTP_STACK, 'ftp[create_webpage]': false, 'ftp[delete]': true });
    try {
        const name = await photo(booth);
        expect((await ftpGet(`booth/event/${name}`)).sha256, 'photo straight in').toBe(await boothFile(booth, 'images', name));
        expect((await ftpGet(`booth/event/images/${name}`)).status, 'no images/').toBe(404);
        expect((await ftpGet(`booth/event/thumbs/${name}`)).status, 'no thumbnail').toBe(404);
        // The stack's Webseite stays as photobooth-setup wrote it (FR-8f.16); the QR adds only the name.
        await admin.goto('/admin/');
        const website = (await admin.locator('input[name="ftp[website]"]').inputValue()).trim();
        expect(website, 'stack Webseite set').not.toBe('');
        const qr = await (await booth.request.get(`${BASE}/api/qrcode.php?filename=${name}`)).body();
        expect(decodeQr(Buffer.from(qr)), 'QR = Webseite + name').toBe(website + name);
        expect((await deletePhoto(booth, name)).success).toBe(true);
        expect((await ftpGet(`booth/event/${name}`)).status, 'deleted on web-ftp').toBe(404);
    } finally {
        await adminSet(admin, FTP_STACK);
    }
});

test('T-8f-z base folder, folder and title empty · photo at /<f> on the WebDAV server and the FTP root; no n-a (FR-8f.14)', async ({ booth, admin }) => {
    await webdavOn(admin, { baseFolder: '', folder: '', title: '' }, { ...FTP_STACK, 'ftp[folder]': '', 'ftp[title]': '', 'ftp[create_webpage]': false });
    try {
        const name = await photo(booth);
        const image = await boothFile(booth, 'images', name);
        expect((await davGet(name)).sha256, 'at the WebDAV root').toBe(image);
        expect((await ftpGet(name)).sha256, 'at the FTP root').toBe(image);
        for (const where of ['n-a/', 'n-a/n-a/', 'n-a/n-a/images/']) {
            expect((await davGet(`${where}${name}`)).status, `WebDAV ${where}`).toBe(404);
            expect((await ftpGet(`${where}${name}`)).status, `FTP ${where}`).toBe(404);
        }
    } finally {
        await adminSet(admin, { ...webdavSettings(), ...FTP_STACK });
    }
});
