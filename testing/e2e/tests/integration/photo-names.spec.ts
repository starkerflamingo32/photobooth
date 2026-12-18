// Photo file names from the secure random source (FSD §8h). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, printFromResult, resultPhoto, stage, takePhoto } from '../../lib/booth';
import { boothFile, deletePhoto, ftpGet, mainLog, resultQr, uploadsSettled } from '../../lib/webdav';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const RANDOM = /^[0-9a-f]{32}\.jpg$/;

test.describe.configure({ mode: 'serial' });

async function hook(op: string, query = ''): Promise<Record<string, any>> {
    const r = await fetch(`${BASE}/api/booth/test.php?op=${op}${query}`, { method: 'POST' });
    const body = await r.json();
    expect(body.ok, `${op}: ${JSON.stringify(body)}`).toBe(true);
    return body;
}

type Listing = { images: string[]; thumbs: string[]; tmp: string[]; print: string[] };
const listing = async (): Promise<Listing> => (await hook('photo-list')) as unknown as Listing;
const added = (before: string[], after: string[]) => after.filter((f) => !before.includes(f));

/** POST form fields to a booth API with the page's CSRF token, as the booth's own scripts do. */
async function post(page: Page, path: string, fields: Record<string, string>): Promise<Record<string, any>> {
    const r = (await page.evaluate(
        `(async () => {
            const fd = new FormData();
            for (const [k, v] of Object.entries(${JSON.stringify(fields)})) fd.append(k, v);
            if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + ${JSON.stringify(path)}, { method: 'POST', body: fd });
            return { status: res.status, body: await res.text() };
        })()`,
    )) as { status: number; body: string };
    expect(r.status, r.body).toBe(200);
    return JSON.parse(r.body);
}

test.afterAll(async ({ browser }) => {
    await hook('random-fail', '&on=0');
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, { 'picture[naming]': 'random', 'database[file]': 'db' });
    await page.close();
});

test('T-8h-c random, upload on · name 32 hex; thumbnail, gallery, QR link, print and delete work (FR-8h.2)', async ({ booth, admin }) => {
    await adminSet(admin, { 'picture[naming]': 'random', 'ftp[enabled]': true, 'ftp[useForQr]': true });
    await openBooth(booth);
    await takePhoto(booth);
    const name = await resultPhoto(booth);
    expect(name).toMatch(RANDOM);
    await uploadsSettled(name);

    await boothFile(booth, 'thumbs', name);
    const link = await resultQr(booth);
    expect(link, 'QR link names the photo').toContain(name);
    // The FTP upload's website (web-ftp) with its gallery login, as a guest opens it (§8g web login).
    const opened = await ftpGet(decodeURIComponent(new URL(link).pathname.slice(1)) + new URL(link).search);
    expect(opened.status, 'QR link opens the photo').toBe(200);

    const print = await printFromResult(booth);
    expect(print.status, JSON.stringify(print.body)).toBe(200);
    expect(print.body.error ?? null, JSON.stringify(print.body)).toBeNull();

    // The booth's gallery (start screen button) lists the photo.
    await openBooth(booth);
    await stage(booth, 'start').locator('[data-command="gallery-button"]').click();
    await expect(booth.locator('.gallery--open')).toBeVisible();
    await expect(booth.locator(`.gallery--open [href*="${name}"], .gallery--open [src*="${name}"]`).first(), 'photo in the gallery').toBeAttached();

    await openBooth(booth);
    await deletePhoto(booth, name);
    expect((await listing()).images, 'deleted').not.toContain(name);
});

test('T-8h-d database.file event1 · name event1_ + 32 hex (FR-8h.2)', async ({ booth, admin }) => {
    await adminSet(admin, { 'database[file]': 'event1' });
    try {
        await openBooth(booth);
        await takePhoto(booth);
        expect(await resultPhoto(booth)).toMatch(/^event1_[0-9a-f]{32}\.jpg$/);
    } finally {
        await adminSet(admin, { 'database[file]': 'db' });
    }
});

test('T-8h-f random source failing · capture error, no new file in images, thumbs, tmp, ERROR in the log (FR-8h.4)', async ({ booth, admin }) => {
    await adminSet(admin, { 'dev[loglevel]': 0 });
    await openBooth(booth);
    const before = await listing();
    await hook('random-fail', '&on=1');
    try {
        const answer = booth.waitForResponse((r) => r.url().includes('/api/capture.php'), { timeout: 60_000 });
        await booth.locator('[data-command="takePic"]').first().click();
        const body = await (await answer).json();
        expect(body.error, 'capture error to the guest').toContain('random');
        // Upstream shows its capture error; no result screen comes.
        await expect(stage(booth, 'result')).not.toHaveClass(/stage--active/, { timeout: 5_000 });
        const after = await listing();
        expect(added(before.images, after.images), 'data/images').toEqual([]);
        expect(added(before.thumbs, after.thumbs), 'data/thumbs').toEqual([]);
        expect(added(before.tmp, after.tmp), 'data/tmp').toEqual([]);
        expect((await mainLog(50)).some((l) => /ERROR/.test(l) && /random source failed/i.test(l)), 'ERROR in the log').toBe(true);
    } finally {
        await hook('random-fail', '&on=0');
        await adminSet(admin, { 'dev[loglevel]': 1 });
    }
});

test('T-8h-h random · collage, selfie and print file all 32 hex; two quick collages unrelated (FR-8h.6)', async ({ booth, admin }) => {
    await adminSet(admin, {
        'picture[naming]': 'random',
        'collage[enabled]': true,
        'collage[continuous]': true,
    });

    // Two collages, one after the other.
    const collages: string[] = [];
    for (let i = 0; i < 2; i++) {
        await openBooth(booth);
        await booth.locator('.takeCollage').first().click();
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: 180_000 });
        collages.push(await resultPhoto(booth));
    }
    collages.forEach((c) => expect(c).toMatch(RANDOM));
    expect(collages[0].slice(0, 8), 'collage names unrelated').not.toBe(collages[1].slice(0, 8));

    const before = await listing();

    // Selfie upload.
    const jpeg = Buffer.from(await (await fetch(`${BASE}/resources/img/bg_clouds.jpg`)).arrayBuffer());
    const fd = new FormData();
    fd.append('images[]', new Blob([jpeg], { type: 'image/jpeg' }), 'selfie.jpg');
    const selfie = await (await fetch(`${BASE}/api/selfie.php`, { method: 'POST', body: fd })).json();
    expect(selfie.success, JSON.stringify(selfie)).toBe(true);
    const newImages = added(before.images, (await listing()).images);
    expect(newImages.length, 'selfie saved').toBeGreaterThanOrEqual(1);
    newImages.forEach((f) => expect(f).toMatch(RANDOM));

    // Print file of a photo: <photo>-<32 hex>.jpg.
    await openBooth(booth);
    await takePhoto(booth);
    const photo = await resultPhoto(booth);
    const printed = await printFromResult(booth);
    expect(printed.status).toBe(200);
    const file = await hook('print-file', `&name=${photo}`);
    expect(file.file).toMatch(new RegExp(`^${photo.slice(0, -4)}-[0-9a-f]{32}\\.jpg$`));
});
