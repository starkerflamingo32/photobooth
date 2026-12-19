// QR code on the guest screens (FSD §8g): the QR button switch, the login
// lines, and the blurred placeholder while the photo uploads. Test IDs are the
// test plan's.
import type { Locator, Page } from '@playwright/test';
import { test, expect, snap } from '../../lib/fixtures';
import { adminSet, openBooth, resultPhoto, stage, takePhoto } from '../../lib/booth';
import { PUBLIC_SITE, WEBDAV, WEBDAV_TLS, restoreUploads, resultQr, uploadStatus, uploadsSettled, webdavOn } from '../../lib/webdav';
import { QR_DEFAULTS, slowDav, slowLog, tryDecode } from '../../lib/qr';
import { expectAdminLabels } from '../../lib/photo-mail';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const T_UI = 2_000;
const T_QR_FADE = 500;
const T_QR_FAIL_CLOSE = 5_000;

test.describe.configure({ mode: 'serial' });

test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, QR_DEFAULTS);
    await restoreUploads(page);
    await page.close();
});

/** QR settings on top of the defaults; no upload feeds the QR (real QR at once) unless `uploads` is set. */
async function qrSet(admin: Page, values: Record<string, string | boolean> = {}, uploads = false) {
    await adminSet(admin, { ...QR_DEFAULTS, ...(uploads ? {} : { 'ftp[useForQr]': false, 'webdav[enabled]': false }), ...values });
}

async function photo(booth: Page): Promise<string> {
    await openBooth(booth);
    await takePhoto(booth);
    return resultPhoto(booth);
}

const qrButton = (page: Page) => page.locator('[data-command="qrbtn"]');
const box = (page: Page) => page.locator('#resultQR');
const modal = (page: Page) => page.locator('.modal[data-type="default"]');
const loginLines = (scope: Locator) => scope.locator('.booth-qr-login');

/** Open the booth page's gallery and its viewer on the newest photo. */
async function openGallery(booth: Page) {
    if ((await booth.locator('#galimages').count()) === 0) {
        // Upstream: a gallery empty at page load has no list that new photos are added to; reload to list them.
        await booth.reload();
        await stage(booth, 'start').locator('[data-command="gallery-button"]').click();
    } else {
        await stage(booth, 'result').locator('[data-command="gallerybtn"]').click();
    }
    await expect(booth.locator('.gallery--open')).toBeVisible();
    await booth.locator('.gallery--open').locator('[data-pswp-width], .gallery__img, .gallery-list a').first().click();
    await expect(booth.locator('.pswp--open')).toBeVisible();
}

/** The chroma page's server-rendered result buttons. */
async function chromaButtons(page: Page): Promise<number> {
    await page.goto('/chroma/index.php');
    return page.locator('.stage--result [data-command="qrbtn"]').count();
}

test('T-8g-a fresh config · no QR button on photo view or chroma page; small result QR and gallery QR button stay (FR-8g.1)', async ({ booth, stale }) => {
    await qrSet(stale);
    await photo(booth);
    await expect(box(booth).locator('img.booth-qr__real')).toBeVisible();
    await expect(qrButton(booth)).toHaveCount(0);
    expect(await chromaButtons(stale), 'chroma page').toBe(0);
    await openGallery(booth);
    await expect(booth.locator('.pswp__button--qrcode')).toBeVisible();
});

test('T-8g-b show_button on · QR button on photo view and chroma page; tap opens the window with that photo\'s QR (FR-8g.1)', async ({ booth, stale }) => {
    await qrSet(stale, { 'qr[show_button]': true });
    const name = await photo(booth);
    await expect(stage(booth, 'result').locator('[data-command="qrbtn"]')).toBeVisible();
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    const img = modal(booth).locator('img.booth-qr__real');
    await expect(img).toBeVisible();
    expect(await img.getAttribute('src')).toContain(`qrcode.php?filename=${name}`);
    expect(await chromaButtons(stale), 'chroma page').toBe(1);
});

test('T-8g-c show_button off · upstream QR handler click and keys open no window (FR-8g.1)', async ({ booth, stale }) => {
    await qrSet(stale);
    await photo(booth);
    // The handler bound by renderPic, on a QR button put back by hand.
    await booth.evaluate(`(() => {
        const b = document.createElement('button');
        b.dataset.command = 'qrbtn';
        document.querySelector('.stage[data-stage="result"] .buttonbar').appendChild(b);
        photoBooth.renderPic(photoBooth.filename, []);
        b.click();
    })()`);
    // Upstream has no keyboard shortcut for the QR window; the usual keys change nothing.
    for (const key of ['q', 'Q', 'Enter']) await booth.keyboard.press(key);
    await booth.waitForTimeout(1_000);
    await expect(modal(booth)).toHaveCount(0);
});

test('T-8g-d qr.enabled off, show_button on · no QR button and no QR (FR-8g.1)', async ({ booth, stale }) => {
    await qrSet(stale, { 'qr[enabled]': false, 'qr[show_button]': true });
    await photo(booth);
    await booth.waitForTimeout(1_000);
    await expect(qrButton(booth)).toHaveCount(0);
    await expect(box(booth)).toHaveCount(0);
    await expect(booth.locator('.booth-qr')).toHaveCount(0);
});

test('T-8g-f fields filled, show_login off · no login line in box or window; box as before (FR-8g.3)', async ({ booth, stale }) => {
    await qrSet(stale, { 'qr[show_button]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim' });
    await photo(booth);
    await expect(box(booth).locator('img.booth-qr__real')).toBeVisible();
    await expect(loginLines(box(booth))).toHaveCount(0);
    await expect(box(booth)).not.toContainText('max');
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await expect(modal(booth).locator('img.booth-qr__real')).toBeVisible();
    await expect(loginLines(modal(booth))).toHaveCount(0);
    await expect(modal(booth)).not.toContainText('geheim');
});

test('T-8g-g show_login on · lines per filled field, user first, text as typed, long value wrapped inside the box (FR-8g.4)', async ({ booth, stale }) => {
    test.setTimeout(240_000);
    const long = 'u'.repeat(60);
    const cases: [string, string, string, string[]][] = [
        ['both', 'max', 'geheim', ['Benutzer: max', 'Passwort: geheim']],
        ['user only', 'max', '', ['Benutzer: max']],
        ['password only', '', 'geheim', ['Passwort: geheim']],
        ['both empty', '', '', []],
        ['markup', 'max', '<b>x</b> & "y"', ['Benutzer: max', 'Passwort: <b>x</b> & "y"']],
        ['long', long, '', [`Benutzer: ${long}`]],
    ];
    for (const [label, user, password, lines] of cases) {
        await test.step(label, async () => {
            await qrSet(stale, { 'qr[show_login]': true, 'qr[login_user]': user, 'qr[login_password]': password });
            await photo(booth);
            await expect(box(booth).locator('img.booth-qr__real')).toBeVisible();
            await expect(loginLines(box(booth))).toHaveText(lines);
            await expect(box(booth).locator('b')).toHaveCount(0);
            if (label === 'long') {
                const fits = await box(booth).evaluate((el) => {
                    const b = el.getBoundingClientRect();
                    const line = el.querySelector('.booth-qr-login') as HTMLElement;
                    const l = line.getBoundingClientRect();
                    return { inside: l.left >= b.left && l.right <= b.right && l.bottom <= b.bottom, wrapped: l.height > 2 * parseFloat(getComputedStyle(line).lineHeight), scroll: line.scrollWidth <= line.clientWidth };
                });
                expect(fits).toEqual({ inside: true, wrapped: true, scroll: true });
            }
        });
    }
});

const POSITIONS = ['left', 'left left--top', 'left left--center', 'left left--bottom', 'right', 'right right--top', 'right right--center', 'right right--bottom'];

test('T-8g-h login lines in the box at every position, 1280×800 and 1920×1080 · QR, caption, user, password; QR size kept; box on screen (FR-8g.5)', async ({ booth, stale }) => {
    test.setTimeout(400_000);
    await booth.setViewportSize({ width: 1280, height: 800 });
    await qrSet(stale, { 'qr[short_text]': 'Scannen' });
    await photo(booth);
    const baseWidth = await box(booth).locator('img.booth-qr__real').evaluate((el) => el.getBoundingClientRect().width);

    for (const position of POSITIONS) {
        await test.step(position, async () => {
            await qrSet(stale, { 'qr[short_text]': 'Scannen', 'qr[result]': position, 'qr[show_login]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim' });
            await booth.setViewportSize({ width: 1280, height: 800 });
            await photo(booth);
            await expect(box(booth).locator('img.booth-qr__real')).toBeVisible();
            for (const size of [{ width: 1280, height: 800 }, { width: 1920, height: 1080 }]) {
                await booth.setViewportSize(size);
                const r = await box(booth).evaluate((el) => {
                    const rect = (s: string) => el.querySelector(s)!.getBoundingClientRect();
                    const b = el.getBoundingClientRect();
                    const lines = [...el.querySelectorAll('.booth-qr-login')].map((l) => l.getBoundingClientRect());
                    return {
                        box: { left: b.left, top: b.top, right: b.right, bottom: b.bottom },
                        tops: [rect('.booth-qr').top, rect('.stage-code__caption').top, lines[0].top, lines[1].top],
                        inside: [rect('.booth-qr'), rect('.stage-code__caption'), ...lines].every((x) => x.left >= b.left && x.right <= b.right && x.top >= b.top && x.bottom <= b.bottom),
                        qr: rect('img.booth-qr__real').width,
                        vw: window.innerWidth,
                        vh: window.innerHeight,
                    };
                });
                const where = `${position} at ${size.width}×${size.height}: ${JSON.stringify(r)}`;
                expect([...r.tops].sort((a, b) => a - b), `top to bottom: QR, caption, user, password — ${where}`).toEqual(r.tops);
                expect(new Set(r.tops).size, where).toBe(4);
                expect(r.inside, `all inside the box — ${where}`).toBe(true);
                if (size.width === 1280) expect(Math.abs(r.qr - baseWidth), `QR size as without login — ${where}`).toBeLessThanOrEqual(1);
                expect(r.box.left >= 0 && r.box.top >= 0 && r.box.right <= r.vw && r.box.bottom <= r.vh, `box on screen — ${where}`).toBe(true);
            }
            await snap(booth, `T-8g-h ${position}`);
        });
    }
    await booth.setViewportSize({ width: 1280, height: 800 });
});

test('T-8g-i short_text empty · login lines directly below the QR (FR-8g.5)', async ({ booth, stale }) => {
    await qrSet(stale, { 'qr[show_login]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim' });
    await photo(booth);
    await expect(box(booth).locator('img.booth-qr__real')).toBeVisible();
    await expect(box(booth).locator('.stage-code__caption')).toHaveCount(0);
    const order = await box(booth).evaluate((el) => [...el.children].map((c) => c.className));
    expect(order).toEqual(['booth-qr', 'booth-qr-login stage-code__login', 'booth-qr-login stage-code__login']);
    const gap = await box(booth).evaluate((el) => el.querySelector('.booth-qr-login')!.getBoundingClientRect().top - el.querySelector('.booth-qr')!.getBoundingClientRect().bottom);
    expect(gap, 'no empty caption gap').toBeLessThanOrEqual(8);
});

test('T-8g-j window from photo view, chroma page and gallery · QR, login lines, help text in that order (FR-8g.6)', async ({ booth, stale }) => {
    await qrSet(stale, { 'qr[show_button]': true, 'qr[show_login]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim' });
    const name = await photo(booth);
    const checkWindow = async (where: string) => {
        const body = modal(booth).locator('.modal-body');
        await expect(body.locator('img.booth-qr__real'), where).toBeVisible();
        const order = await body.evaluate((el) => [...el.children].map((c) => (c.classList.contains('booth-qr') ? 'qr' : c.classList.contains('booth-qr-login') ? c.textContent : 'help')));
        expect(order, where).toEqual(['qr', 'Benutzer: max', 'Passwort: geheim', 'help']);
        await modal(booth).locator('.modal-button').click();
        await expect(modal(booth)).toHaveCount(0);
    };
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await checkWindow('photo view');

    // Chroma page: its QR button calls the same window for its photo (chromakeying.js).
    await booth.goto('/chroma/index.php');
    // tools.js loads the translations after the page (fetch); the window's button
    // label needs them (T-8g-j hit that race in a full run, 2026-12-17).
    await booth.waitForFunction('photoboothTools.translations !== null');
    await booth.evaluate(`photoBooth.showQrCode(${JSON.stringify(name)})`);
    await checkWindow('chroma page');

    await photo(booth);
    await openGallery(booth);
    await booth.locator('.pswp__button--qrcode').click();
    await checkWindow('gallery');
});

test('T-8g-l admin QR section and guest lines with default labels · texts as Appendix C (FR-8g.8)', async ({ booth, admin, stale }) => {
    await qrSet(stale, { 'qr[show_login]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim' });
    await admin.goto('/admin/');
    await admin.locator('#nav-qr').click();
    await expectAdminLabels(admin, {
        'qr:qr_show_button': 'QR-Knopf anzeigen',
        'qr:qr_show_login': 'Web-Login anzeigen',
        'qr:qr_login_user_label': 'Bezeichnung Benutzername',
        'qr:qr_login_user': 'Benutzername',
        'qr:qr_login_password_label': 'Bezeichnung Passwort',
        'qr:qr_login_password': 'Passwort',
    });
    await expect(admin.locator('input[name="qr[login_user_label]"]')).toHaveValue('Benutzer');
    await expect(admin.locator('input[name="qr[login_password_label]"]')).toHaveValue('Passwort');
    await photo(booth);
    await expect(loginLines(box(booth))).toHaveText(['Benutzer: max', 'Passwort: geheim']);
});

/** Starts recording, in the page, each frame's opacity of every real QR image, and of the dummies. */
async function recordFade(page: Page) {
    await page.evaluate(() => {
        const w = window as unknown as { __fade: [number, number[], number][] };
        w.__fade = [];
        const loop = () => {
            const reals = [...document.querySelectorAll('.booth-qr__real')].map((i) => Number(getComputedStyle(i).opacity));
            w.__fade.push([Date.now(), reals, document.querySelectorAll('.booth-qr__dummy, .booth-qr__spinner').length]);
            if (w.__fade.length < 20_000) requestAnimationFrame(loop);
        };
        loop();
    });
}

test('T-8g-o slow upload · blurred dummy and loading circle in box, window and gallery window; text sharp; qr.url: real QR at once (FR-8g.11)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await qrSet(admin, { 'qr[show_button]': true, 'qr[show_login]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim', 'qr[short_text]': 'Scannen' }, true);
    await webdavOn(admin, { url: slowDav(10_000), useForQr: true }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
    const name = await photo(booth);
    expect((await uploadStatus(name)).qr).toBe('pending');

    const checkPending = async (scope: Locator, where: string) => {
        await expect(scope.locator('.booth-qr--pending img.booth-qr__dummy'), where).toBeVisible();
        await expect(scope.locator('.booth-qr__spinner'), where).toBeVisible();
        // The print screen's circle (FR-8g.11, v0.84), not upstream's spinner icon (a gear).
        await expect(scope.locator('.booth-qr__spinner svg circle'), `${where}: loading circle`).toHaveCount(1);
        await expect(scope.locator('.booth-qr__spinner.fa, .booth-qr__spinner .fa, [class*="fa-cog"]'), `${where}: no gear`).toHaveCount(0);
        await expect(scope.locator('img.booth-qr__real'), `${where}: no real QR yet`).toHaveCount(0);
        expect(await scope.locator('img.booth-qr__dummy').evaluate((el) => getComputedStyle(el).filter), where).toMatch(/blur\(/);
        for (const text of await scope.locator('.booth-qr-login, .stage-code__caption, .modal-body > p').all()) {
            expect(await text.evaluate((el) => getComputedStyle(el).filter), `${where}: text sharp`).toBe('none');
        }
    };
    await checkPending(box(booth), 'box');
    const pendingBox = await box(booth).boundingBox();
    await snap(booth, 'T-8g-o box pending');
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await checkPending(modal(booth), 'window');
    await snap(booth, 'T-8g-o window pending');
    await modal(booth).locator('.modal-button').click();
    await openGallery(booth);
    await booth.locator('.pswp__button--qrcode').click();
    await checkPending(modal(booth), 'gallery window');
    expect((await uploadStatus(name)).qr, 'checked while the upload ran').toBe('pending');

    // The box keeps its size and position once the real QR is in.
    await uploadsSettled(name, 120_000);
    await expect(box(booth).locator('.booth-qr:not(.booth-qr--pending) img.booth-qr__real')).toBeAttached({ timeout: T_UI + T_QR_FADE + 1_000 });
    const doneBox = await box(booth).boundingBox();
    for (const k of ['x', 'y', 'width', 'height'] as const) expect(Math.abs(doneBox![k] - pendingBox![k]), `box ${k}`).toBeLessThanOrEqual(1);

    // No upload feeds the QR (qr.url): the real QR at once.
    await qrSet(admin, { 'qr[show_login]': true, 'qr[login_user]': 'max' });
    await photo(booth);
    await expect(box(booth).locator('img.booth-qr__real')).toBeVisible();
    await expect(booth.locator('.booth-qr--pending, .booth-qr__dummy')).toHaveCount(0);
});

test('T-8g-p blurred dummy at 1280×800 and 1920×1080 · no QR code decoded from box or window (FR-8g.12)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await qrSet(admin, { 'qr[show_button]': true }, true);
    await webdavOn(admin, { url: slowDav(10_000), useForQr: true }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
    await booth.setViewportSize({ width: 1280, height: 800 });
    const name = await photo(booth);
    await expect(box(booth).locator('.booth-qr--pending img.booth-qr__dummy')).toBeVisible();
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await expect(modal(booth).locator('.booth-qr--pending img.booth-qr__dummy')).toBeVisible();
    for (const size of [{ width: 1280, height: 800 }, { width: 1920, height: 1080 }]) {
        await booth.setViewportSize(size);
        // The window covers the box: read the box with the window hidden for a moment.
        await modal(booth).evaluate((el) => ((el as HTMLElement).style.visibility = 'hidden'));
        const boxShot = await box(booth).screenshot();
        await modal(booth).evaluate((el) => ((el as HTMLElement).style.visibility = ''));
        const windowShot = await modal(booth).locator('.booth-qr').screenshot();
        const page = await booth.screenshot();
        for (const [what, shot] of [['box', boxShot], ['window', windowShot], ['screen', page]] as const) {
            await test.info().attach(`T-8g-p ${what} ${size.width}x${size.height}.png`, { body: shot, contentType: 'image/png' });
            expect(tryDecode(shot), `${what} at ${size.width}×${size.height}`).toBeNull();
        }
    }
    expect((await uploadStatus(name)).qr, 'all read while blurred').toBe('pending');
    await booth.setViewportSize({ width: 1280, height: 800 });
});

test('T-8g-q upload ends with the window open · box and window fade to the sharp real QR within T_ui, over T_qr_fade (FR-8g.13)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await qrSet(admin, { 'qr[show_button]': true }, true);
    const folder = await webdavOn(admin, { url: slowDav(6_000), useForQr: true, website: `${PUBLIC_SITE}/` }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
    const name = await photo(booth);
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await expect(modal(booth).locator('.booth-qr--pending')).toBeVisible();
    expect((await uploadStatus(name)).qr).toBe('pending');
    await recordFade(booth);

    await uploadsSettled(name, 120_000);
    const puts = (await slowLog()).filter((l) => l.path.includes(name));
    const uploadEnd = Math.max(...puts.map((l) => l.t));
    await expect(booth.locator('.booth-qr__dummy, .booth-qr__spinner')).toHaveCount(0, { timeout: T_UI + T_QR_FADE + 1_000 });
    await booth.waitForTimeout(200);
    const frames = (await booth.evaluate('window.__fade')) as [number, number[], number][];
    for (const i of [0, 1]) {
        const what = i === 0 ? 'box' : 'window';
        const first = frames.find((f) => (f[1][i] ?? 0) > 0.02);
        const full = frames.find((f) => (f[1][i] ?? 0) >= 0.98);
        expect(first && full, `${what}: fade recorded`).toBeTruthy();
        // The fade is linear (CSS): its length from the two sampled points, so a slow runner's
        // dropped frames (first sample at 20 % instead of 2 %) don't shorten it (CI 2026-12-18: 395 ms).
        const fade = Math.round((full![0] - first![0]) / ((full![1][i] ?? 1) - (first![1][i] ?? 0)));
        console.log(`${what}: fade started ${first![0] - uploadEnd} ms after the upload's end, took ${fade} ms`);
        expect(full![0] - uploadEnd, `${what}: real QR within T_ui of the upload's end`).toBeLessThanOrEqual(T_UI);
        expect(fade, `${what}: fade over T_qr_fade`).toBeGreaterThanOrEqual(400);
        expect(fade, `${what}: fade over T_qr_fade`).toBeLessThanOrEqual(600);
    }
    await expect(booth.locator('.booth-qr--pending')).toHaveCount(0);
    expect(await booth.locator('img.booth-qr__real').first().evaluate((el) => getComputedStyle(el).filter)).toBe('none');
    expect(await resultQr(booth), 'QR decodes to the photo address (Webseite + folder + name, FR-8f.7)').toBe(`${PUBLIC_SITE}/${folder}/${name}`);
});

test('T-8g-r QR upload fails (WebDAV closed port; FTP wrong password) · box fades out within T_ui and stays away; photo view stays (FR-8g.14)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    const ftpGood = await admin.goto('/admin/').then(() => admin.locator('input[name="ftp[password]"]').inputValue());
    try {
        for (const label of ['WebDAV closed port', 'FTP wrong password']) {
            await test.step(label, async () => {
                if (label.startsWith('WebDAV')) {
                    await qrSet(admin, {}, true);
                    await webdavOn(admin, { url: `${WEBDAV_TLS}:81/dav/`, useForQr: true }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
                } else {
                    await qrSet(admin, { 'webdav[enabled]': false, 'ftp[enabled]': true, 'ftp[useForQr]': true, 'ftp[password]': 'wrong-ftp-password' }, true);
                }
                const name = await photo(booth);
                const settled = await uploadsSettled(name, 120_000);
                expect(settled.qr).toBe('failed');
                await expect(box(booth)).toHaveCSS('opacity', '0', { timeout: T_UI + T_QR_FADE });
                const hidden = Date.now();
                expect(hidden - settled.at, 'faded out within T_ui').toBeLessThanOrEqual(T_UI + T_QR_FADE);
                await booth.waitForTimeout(3_000);
                await expect(box(booth)).toHaveCSS('visibility', 'hidden');
                await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
                await expect(booth.locator('.stage-message--error')).toBeHidden();
            });
        }
    } finally {
        await adminSet(admin, { 'ftp[password]': ftpGood });
    }
});

/** Records in the page when "QR-Code nicht verfügbar" appears and when the window is gone. */
async function watchUnavailable(page: Page) {
    await page.evaluate(() => {
        const w = window as unknown as { __qrFail: { shown?: number; closed?: number } };
        w.__qrFail = {};
        const check = () => {
            if (!w.__qrFail.shown && document.querySelector('.modal .booth-qr-unavailable')) w.__qrFail.shown = Date.now();
            if (w.__qrFail.shown && !w.__qrFail.closed && !document.querySelector('.modal')) w.__qrFail.closed = Date.now();
        };
        check();
        new MutationObserver(check).observe(document.body, { childList: true, subtree: true });
    });
}

test('T-8g-s QR upload fails · window open at the failure and opened after it: "QR-Code nicht verfügbar", login and help kept, closes after T_qr_fail_close (FR-8g.15)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await qrSet(admin, { 'qr[show_button]': true, 'qr[show_login]': true, 'qr[login_user]': 'max', 'qr[login_password]': 'geheim' }, true);
    // A server that never answers: the upload fails after the stall limit (FR-8f.5), with the window open.
    await webdavOn(admin, { url: `${WEBDAV_TLS}:8099/`, useForQr: true }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
    const name = await photo(booth);
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await expect(modal(booth).locator('.booth-qr--pending')).toBeVisible();
    await watchUnavailable(booth);

    const check = async (where: string) => {
        await expect(modal(booth).locator('.booth-qr-unavailable'), where).toHaveText('QR-Code nicht verfügbar', { timeout: 60_000 });
        await expect(modal(booth).locator('.booth-qr, img'), `${where}: no QR`).toHaveCount(0);
        await expect(loginLines(modal(booth)), where).toHaveText(['Benutzer: max', 'Passwort: geheim']);
        await expect(modal(booth).locator('.modal-body > p').last(), `${where}: help text`).toBeVisible();
        await expect(modal(booth)).toHaveCount(0, { timeout: T_QR_FAIL_CLOSE + 2_000 });
        const t = (await booth.evaluate('window.__qrFail')) as { shown: number; closed: number };
        console.log(`${where}: window closed ${t.closed - t.shown} ms after the text`);
        expect(Math.abs(t.closed - t.shown - T_QR_FAIL_CLOSE), `${where}: closes after T_qr_fail_close`).toBeLessThanOrEqual(500);
    };
    await check('open at the failure');
    expect((await uploadStatus(name)).qr).toBe('failed');

    await watchUnavailable(booth);
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await check('opened after the failure');
});
