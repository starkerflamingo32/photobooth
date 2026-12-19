// QR code (FSD §8g): login settings, the background upload and what must not
// wait for it. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, printFromResult, resultPhoto, stage, takePhoto } from '../../lib/booth';
import { mailReady, mailSink } from '../../lib/mail';
import { sim } from '../../lib/sim';
import { PUBLIC_SITE, davGet, decodeQr, ftpGet, mainLog, restoreUploads, uploadStatus, uploadsSettled, webdavOn } from '../../lib/webdav';
import { QR_DEFAULTS, slowDav, slowLog, ftpPassword } from '../../lib/qr';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

test.describe.configure({ mode: 'serial' });

test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, QR_DEFAULTS);
    await restoreUploads(page);
    await page.close();
});

/** Takes a photo; returns its name and when the photo view showed (ms after the press). */
async function timedPhoto(booth: Page): Promise<{ name: string; ms: number; shown: number }> {
    await openBooth(booth);
    const t0 = Date.now();
    await takePhoto(booth);
    const shown = Date.now();
    return { name: await resultPhoto(booth), ms: shown - t0, shown };
}

test('T-8g-e admin QR section · login fields with their defaults; entered values saved unchanged, password as plain text (FR-8g.2)', async ({ admin }) => {
    await adminSet(admin, QR_DEFAULTS);
    await admin.goto('/admin/');
    const field = (k: string) => admin.locator(`input[name="qr[${k}]"]`);
    await expect(field('login_user_label')).toHaveValue('Benutzer');
    await expect(field('login_user')).toHaveValue('');
    await expect(field('login_password_label')).toHaveValue('Passwort');
    await expect(field('login_password')).toHaveValue('');

    const values = { login_user: 'max', login_password: 'p@ss w<rd>"&', login_user_label: 'Name', login_password_label: 'Kennwort' };
    await adminSet(admin, Object.fromEntries(Object.entries(values).map(([k, v]) => [`qr[${k}]`, v])));
    await admin.goto('/admin/');
    for (const [k, v] of Object.entries(values)) await expect(field(k), k).toHaveValue(v);
    // Shown as text: not a password field.
    expect(await field('login_password').evaluate((el: HTMLInputElement) => el.type)).toBe('text');
});

test('T-8g-k login fields filled · upload, gallery, photo page, photo mail and print work; the values in no request but the guest page config (FR-8g.7)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    const user = 'qrlogin-user-7f3a';
    const password = 'qrlogin-pass-9c1e';
    await adminSet(admin, { ...QR_DEFAULTS, 'qr[show_login]': true, 'qr[login_user]': user, 'qr[login_password]': password, 'mail[enabled]': true });
    await mailReady(admin);
    await restoreUploads(admin);

    const sent: string[] = [];
    booth.on('request', (r) => {
        if (!r.url().includes('/api/settings.php')) sent.push(`${r.method()} ${r.url()} ${r.postData() ?? ''}`);
    });

    const { name } = await timedPhoto(booth);
    const settled = await uploadsSettled(name);
    expect(settled.sections.ftp, 'FTP upload').toBe('done');
    const onFtp = await ftpGet(`booth/event/images/${name}`);
    expect(onFtp.status, 'photo on web-ftp').toBe(200);
    const page = await ftpGet('booth/event/config.inc.php');
    for (const v of [user, password]) expect(page.text, 'gallery webpage config').not.toContain(v);

    // The photo page the QR leads to (FTP webpage) opens as for a phone.
    const qrUrl = decodeQr(Buffer.from(await (await booth.request.get(`${BASE}/api/qrcode.php?filename=${name}`)).body()));
    expect(qrUrl).toContain(`/images/${name}`);

    // Gallery.
    await stage(booth, 'result').locator('[data-command="gallerybtn"]').click();
    await expect(booth.locator('.gallery--open')).toBeVisible();

    // Photo mail through upstream's api/sendPic.php, from the booth page.
    const mail = (await booth.evaluate(`(async () => {
        const fd = new FormData();
        fd.append('image', ${JSON.stringify(name)});
        fd.append('recipient', 'guest@mail-sink.test');
        fd.append(csrf.key, csrf.token);
        const res = await fetch(environment.publicFolders.api + '/sendPic.php', { method: 'POST', body: fd });
        return await res.text();
    })()`)) as string;
    expect(JSON.parse(mail).success, mail).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    expect(JSON.stringify(m), 'mail').not.toContain(user);
    expect(JSON.stringify(m)).not.toContain(password);

    // Print.
    await openBooth(booth);
    await takePhoto(booth);
    const print = await printFromResult(booth);
    expect(print.status, JSON.stringify(print.body)).toBe(200);
    await sim.waitFor((s) => s.outputs.length >= 1, 'print out');

    for (const v of [user, password]) {
        expect(sent.filter((r) => r.includes(v)), `requests carrying ${v}`).toEqual([]);
    }
});

test('T-8g-m slow WebDAV (QR source) and FTP · photo view at most 1 s later than without uploads; photo on both servers after (FR-8g.9)', async ({ booth, admin }) => {
    test.setTimeout(240_000);
    await adminSet(admin, { ...QR_DEFAULTS, 'ftp[enabled]': false, 'webdav[enabled]': false });
    // Two photos without uploads, the slower one counts (the camera varies).
    const base = Math.max((await timedPhoto(booth)).ms, (await timedPhoto(booth)).ms);

    const folder = await webdavOn(admin, { url: slowDav(10_000), useForQr: true }, { 'ftp[enabled]': true, 'ftp[useForQr]': false });
    const p = await timedPhoto(booth);
    console.log(`photo view ${base} ms without uploads, ${p.ms} ms with a 20 s WebDAV upload`);
    expect(p.ms - base, 'photo view not held by the upload').toBeLessThanOrEqual(1000);
    expect((await uploadStatus(p.name)).qr, 'upload still running when the photo shows').toBe('pending');

    const settled = await uploadsSettled(p.name, 120_000);
    expect(settled.sections).toEqual({ webdav: 'done', ftp: 'done' });
    expect(settled.at - p.shown, 'the slow upload took its time').toBeGreaterThanOrEqual(15_000);
    expect((await davGet(`${folder}/${p.name}`)).status, 'on WebDAV (straight in, FR-8f.2)').toBe(200);
    expect((await ftpGet(`booth/event/images/${p.name}`)).status, 'on web-ftp').toBe(200);
});

test('T-8g-n slow WebDAV · photo 2 right after photo 1, gallery opened; both uploaded, photo 1 first, none cancelled (FR-8g.10)', async ({ booth, admin }) => {
    test.setTimeout(240_000);
    const folder = await webdavOn(admin, { url: slowDav(5_000), useForQr: true }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
    const logBefore = (await slowLog()).length;
    const first = await timedPhoto(booth);
    // At once the next photo (the guest leaves the photo view), then the gallery.
    const second = await timedPhoto(booth);
    expect((await uploadStatus(first.name)).qr, 'photo 1 still uploading when photo 2 is taken').toBe('pending');
    await stage(booth, 'result').locator('[data-command="gallerybtn"]').click();
    await expect(booth.locator('.gallery--open')).toBeVisible();

    const s2 = await uploadsSettled(second.name, 120_000);
    const s1 = await uploadsSettled(first.name, 10_000);
    expect(s1.sections.webdav).toBe('done');
    expect(s2.sections.webdav).toBe('done');
    for (const n of [first.name, second.name]) expect((await davGet(`${folder}/${n}`)).status, `${n} on WebDAV`).toBe(200);

    // Photos only (no thumbnails without the gallery page, FR-8f.2); each PUT is first answered 401 (auth challenge).
    const puts = (await slowLog()).slice(logBefore).filter((l) => l.status === 201 && /\.jpg$/.test(l.path));
    const order = puts.map((l) => l.path.split('/').pop());
    expect(order, 'image uploads in photo order').toEqual([first.name, second.name]);
});

test('T-8g-t FTP wrong password, loglevel 0 · photo view; ERROR naming photo and FTP server, no password (FR-8g.16)', async ({ booth, admin }) => {
    test.setTimeout(120_000);
    const good = await ftpPassword(admin);
    await adminSet(admin, { ...QR_DEFAULTS, 'webdav[enabled]': false, 'ftp[enabled]': true, 'ftp[useForQr]': true, 'ftp[password]': 'wrong-ftp-password', 'dev[loglevel]': 0 });
    try {
        const before = await mainLog();
        const p = await timedPhoto(booth);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
        await expect(booth.locator('.stage-message--error')).toBeHidden();
        const settled = await uploadsSettled(p.name, 120_000);
        expect(settled.sections.ftp).toBe('failed');
        const added = (await mainLog()).filter((l) => !before.includes(l));
        const error = added.find((l) => l.includes('[ERROR]') && l.includes('FTP upload failed') && l.includes(p.name));
        expect(error, added.join('\n')).toBeTruthy();
        expect(error, 'the FTP server in the log line').toContain('web-ftp');
        for (const secret of [good, 'wrong-ftp-password']) expect(added.join('\n'), 'password not logged').not.toContain(secret);
        await expect(stage(booth, 'result'), 'photo view kept').toHaveClass(/stage--active/);
    } finally {
        await adminSet(admin, { 'ftp[password]': good, 'dev[loglevel]': 1 });
    }
});

test('T-8g-u slow WebDAV QR source, print.qrcode on · print and photo mail at once; print QR = photo view QR (FR-8g.17)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await adminSet(admin, { ...QR_DEFAULTS, 'print[qrcode]': true, 'mail[enabled]': true });
    await mailReady(admin);
    const folder = await webdavOn(admin, { url: slowDav(10_000), useForQr: true, website: `${PUBLIC_SITE}/` }, { 'ftp[enabled]': false, 'ftp[useForQr]': false });
    try {
        const p = await timedPhoto(booth);
        const t0 = Date.now();
        const print = await printFromResult(booth);
        expect(print.status, JSON.stringify(print.body)).toBe(200);
        expect(Date.now() - t0, 'print accepted without waiting for the upload').toBeLessThan(5_000);
        expect((await uploadStatus(p.name)).qr, 'upload still running').toBe('pending');

        const t1 = Date.now();
        const mail = (await booth.evaluate(`(async () => {
            const fd = new FormData();
            fd.append('image', ${JSON.stringify(p.name)});
            fd.append('recipient', 'guest@mail-sink.test');
            fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + '/sendPic.php', { method: 'POST', body: fd });
            return await res.text();
        })()`)) as string;
        expect(JSON.parse(mail).success, mail).toBe(true);
        await mailSink.waitFor(1, 'photo mail');
        expect(Date.now() - t1, 'mail sent without waiting for the upload').toBeLessThan(10_000);
        expect((await uploadStatus(p.name)).qr, 'upload still running after the mail').toBe('pending');

        const r = await fetch(`${BASE}/api/booth/test.php?op=print-file&name=${p.name}`, { method: 'POST' });
        const body = await r.json();
        expect(body.ok, JSON.stringify({ ...body, png: undefined })).toBe(true);
        const printed = decodeQr(Buffer.from(body.png, 'base64'));
        const viewQr = decodeQr(Buffer.from(await (await booth.request.get(`${BASE}/api/qrcode.php?filename=${p.name}`)).body()));
        expect(printed, 'print QR = photo view QR').toBe(viewQr);
        expect(printed, 'Webseite + folder + file name (FR-8f.7)').toBe(`${PUBLIC_SITE}/${folder}/${p.name}`);
        await uploadsSettled(p.name, 120_000);
    } finally {
        await adminSet(admin, { 'print[qrcode]': false });
    }
});
