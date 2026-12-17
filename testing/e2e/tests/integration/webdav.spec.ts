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
    WEBDAV_PASSWORD,
    boothFile,
    davGet,
    deletePhoto,
    fresh,
    ftpGet,
    mainLog,
    publicGet,
    restoreUploads,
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

/** Image and thumbnail of photo `name` on the WebDAV server, as SHA-256 (null: missing). */
async function onWebdav(folder: string, name: string) {
    const [image, thumb] = await Promise.all([davGet(`${folder}/images/${name}`), davGet(`${folder}/thumbs/${name}`)]);
    return { image: image.sha256, thumb: thumb.sha256, status: [image.status, thumb.status] };
}

test('T-8f-b WebDAV on, fresh folder · photo and thumbnail on the server, byte-identical, after the photo (FR-8f.2)', async ({ booth, admin }) => {
    const folder = await webdavOn(admin);
    const name = await photo(booth);
    // The upload runs in the background (FR-8g.9); photo() waited for its end.
    const remote = await onWebdav(folder, name);
    expect(remote.status, 'image and thumbnail uploaded').toEqual([200, 200]);
    expect(remote.image).toBe(await boothFile(booth, 'images', name));
    expect(remote.thumb).toBe(await boothFile(booth, 'thumbs', name));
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
    expect((await onWebdav(folder, ftpOnly)).status, 'photo 3 not on WebDAV').toEqual([404, 404]);
});

const failing: [string, Record<string, string>, string][] = [
    ['closed port', { url: `${WEBDAV}:81/dav/` }, `${WEBDAV}:81/dav/`],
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
    await webdavOn(admin, { url: `${WEBDAV}:8099/` }, { 'dev[loglevel]': 0, 'ftp[enabled]': false });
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

test('T-8f-o delete on · photo and thumbnail gone from the server; delete off · both kept (FR-8f.9)', async ({ booth, admin }) => {
    const folder = await webdavOn(admin, { delete: true });
    const gone = await photo(booth);
    expect((await onWebdav(folder, gone)).status).toEqual([200, 200]);
    const answer = await deletePhoto(booth, gone);
    expect(answer.success, JSON.stringify(answer)).toBe(true);
    expect((await onWebdav(folder, gone)).status, 'deleted on the server').toEqual([404, 404]);

    await adminSet(admin, { 'webdav[delete]': false });
    const kept = await photo(booth);
    expect((await deletePhoto(booth, kept)).success).toBe(true);
    expect((await onWebdav(folder, kept)).status, 'kept on the server').toEqual([200, 200]);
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
    expect((await onWebdav(where, first)).status, 'photo 1 uploaded').toEqual([200, 200]);
    expect((await davGet(`${where}/index.php`)).status, 'no index.php while off').toBe(404);
    expect((await davGet(`${where}/config.inc.php`)).status, 'no config.inc.php while off').toBe(404);

    await webdavOn(admin, { folder, create_webpage: true });
    await photo(booth);
    const index = await davGet(`${where}/index.php`);
    const config = await davGet(`${where}/config.inc.php`);
    expect(index.status, 'index.php after switching on').toBe(200);
    expect(config.status, 'config.inc.php after switching on').toBe(200);

    await webdavOn(admin, { folder, create_webpage: false });
    const third = await photo(booth);
    expect((await onWebdav(where, third)).status, 'photo 3 uploaded').toEqual([200, 200]);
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
