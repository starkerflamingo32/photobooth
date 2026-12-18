// WebDAV upload (FSD §8f): the test WebDAV server (testing/stack/webdav), the
// booth's photo files and the admin settings the WebDAV tests use.
import { createHash } from 'node:crypto';
import { expect, type Page } from '@playwright/test';
import jsQR from 'jsqr';
import { PNG } from 'pngjs';
import { adminSet } from './booth';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
/** The test WebDAV server as the booth reaches it (settings, QR addresses). */
export const WEBDAV = process.env.WEBDAV_URL ?? 'http://webdav';
/** The same server as this runner reaches it: its published port in a parallel run (playwright.config.ts). */
export const WEBDAV_RUNNER = process.env.WEBDAV_RUNNER_URL ?? WEBDAV;
/** An address on the booth's WebDAV server (e.g. from a QR code), as this runner reaches it. */
/**
 * The Webseite tests give the uploads (FSD FR-8f.16: the panel saves only https://): a name for the test WebDAV
 * server's public site. The QR encodes it as written; runnerUrl() maps it to that site to open it.
 */
export const PUBLIC_SITE = 'https://photos.booth.test';
export const runnerUrl = (url: string) =>
    url.startsWith(PUBLIC_SITE + '/')
        ? WEBDAV_RUNNER + url.slice(PUBLIC_SITE.length)
        : url.startsWith(WEBDAV + '/')
          ? WEBDAV_RUNNER + url.slice(WEBDAV.length)
          : url;
export const WEBDAV_USER = process.env.WEBDAV_USER ?? 'booth';
export const WEBDAV_PASSWORD = process.env.WEBDAV_PASSWORD ?? 'test-only-webdav';
/** The same server over TLS, as the booth must reach it (NFR-15.14): `https://webdav`, certificate from the test CA. */
export const WEBDAV_TLS = process.env.WEBDAV_TLS_URL ?? WEBDAV.replace(/^http:/, 'https:');
/** The WebDAV endpoint the booth uploads to (FR-8f.2; https only, NFR-15.14). */
export const DAV_ENDPOINT = `${WEBDAV_TLS}/dav/`;

/**
 * Request log of one listener of the test WebDAV server: `http` (port 80) or `tls-<port>`; one
 * `{method, path, status, auth}` per request the booth (not the server itself) sent (stack/webdav/tls.conf).
 */
export async function davLog(name: string): Promise<{ method: string; path: string; status: number; auth: boolean }[]> {
    const r = await fetch(`${WEBDAV_RUNNER}/_logs/${name}`);
    expect(r.status, `webdav log ${name}`).toBe(200);
    return (await r.text())
        .split('\n')
        .filter((l) => l.trim() !== '')
        .map((l) => {
            const [method, path, status, auth] = l.split(' ');
            return { method, path, status: Number(status), auth: auth === 'auth=yes' };
        });
}
/** Base folder of every WebDAV test, below the endpoint. */
export const BASE_FOLDER = 'booth-tests';

const auth = (user: string, password: string) => 'Basic ' + Buffer.from(`${user}:${password}`).toString('base64');
export const sha256 = (b: Buffer | Uint8Array) => createHash('sha256').update(b).digest('hex');

export type Got = { status: number; sha256: string | null; text: string; etag: string | null };

async function get(url: string, headers: Record<string, string> = {}): Promise<Got> {
    const r = await fetch(url, { headers });
    const body = Buffer.from(await r.arrayBuffer());
    return {
        status: r.status,
        sha256: r.ok ? sha256(body) : null,
        text: r.ok ? body.toString('utf8') : '',
        // Apache marks an ETag weak (W/) while the file is younger than a second; the value is the same.
        etag: r.headers.get('etag')?.replace(/^W\//, '') ?? null,
    };
}

/** A file as stored on the WebDAV server (through WebDAV, with the login; PHP not run). */
export const davGet = (path: string) => get(`${WEBDAV_RUNNER}/dav/` + encodePath(path), { Authorization: auth(WEBDAV_USER, WEBDAV_PASSWORD) });

/** A URL on the test WebDAV server's public website (no login, PHP runs), as a guest's phone opens it. */
export const publicGet = (url: string) => get(runnerUrl(url));

/** web-ftp's photo website (upstream FTP upload), with its gallery login. */
export const ftpGet = (path: string) =>
    get(`${process.env.GALLERY_URL ?? 'http://web-ftp'}/${path}`, {
        Authorization: auth(process.env.GALLERY_USER ?? 'guest', process.env.GALLERY_PASSWORD ?? 'test-only-gallery'),
    });

const encodePath = (path: string) => path.split('/').map(encodeURIComponent).join('/');

/** A folder name no earlier test used, so every test starts on an empty storage folder. */
export const fresh = (prefix: string) => `${prefix}-${Date.now().toString(36)}${Math.floor(Math.random() * 1e4)}`;

/** Storage folder below the endpoint: base folder / folder / title (upstream's slugs; tests use slug-safe names). */
export const storage = (folder: string, title: string) => `${BASE_FOLDER}/${folder}/${title}`;

/** Admin settings of the WebDAV section, fields not given at their defaults (FR-8f.1). */
export function webdavSettings(values: Record<string, string | boolean> = {}): Record<string, string | boolean> {
    const all: Record<string, string | boolean> = {
        enabled: false,
        url: '',
        username: '',
        password: '',
        baseFolder: '',
        folder: '',
        title: '',
        useForQr: false,
        website: '',
        urlTemplate: '%website%/%folder%/%title%',
        create_webpage: false,
        template_location: 'resources/template/index.php',
        delete: false,
        ...values,
    };
    return Object.fromEntries(Object.entries(all).map(([k, v]) => [`webdav[${k}]`, v]));
}

/** WebDAV on, uploading to the test server into a fresh folder; returns the storage folder. */
export async function webdavOn(admin: Page, values: Record<string, string | boolean> = {}, extra: Record<string, string | number | boolean> = {}) {
    const folder = (values.folder as string) ?? fresh('f');
    const title = (values.title as string) ?? 'event';
    await adminSet(admin, {
        ...webdavSettings({
            enabled: true,
            url: DAV_ENDPOINT,
            username: WEBDAV_USER,
            password: WEBDAV_PASSWORD,
            baseFolder: BASE_FOLDER,
            folder,
            title,
            ...values,
        }),
        ...extra,
    });
    return storage(folder, title);
}

/**
 * Back to the stack's own settings after a WebDAV spec: WebDAV section at its
 * defaults, FTP upload and FTP QR on (photobooth-setup's apply-config), log
 * level at upstream's default.
 */
export async function restoreUploads(admin: Page) {
    await adminSet(admin, { ...webdavSettings(), 'ftp[enabled]': true, 'ftp[useForQr]': true, 'dev[loglevel]': 1 });
}

/** SHA-256 of the booth's photo or thumbnail, as the booth serves it. */
export async function boothFile(page: Page, kind: 'images' | 'thumbs', name: string): Promise<string> {
    const folder = (await page.evaluate(`environment.publicFolders.${kind}`)) as string;
    const r = await get(new URL(`${folder}/${name}`, BASE).toString());
    expect(r.status, `booth ${kind}/${name}`).toBe(200);
    return r.sha256!;
}

/** Last lines of upstream's main log (booth-printd test hook, as in the §8d tests). */
export async function mainLog(n = 300): Promise<string[]> {
    const r = await fetch(`${BASE}/api/booth/test.php?op=main-log&n=${n}`, { method: 'POST' });
    const body = await r.json();
    expect(r.status, 'main log: ' + JSON.stringify(body)).toBe(200);
    return body.lines;
}

/** The text a PNG QR code encodes. */
export function decodeQr(png: Buffer): string {
    const img = PNG.sync.read(png);
    const code = jsQR(new Uint8ClampedArray(img.data.buffer, img.data.byteOffset, img.data.length), img.width, img.height);
    expect(code, 'a readable QR code').not.toBeNull();
    return code!.data;
}

/** The QR code on the result screen, decoded (FR-8f.7); waits for the real QR (after the upload, FR-8g.13). */
export async function resultQr(booth: Page, timeout = 60_000): Promise<string> {
    const img = booth.locator('#resultQR .booth-qr:not(.booth-qr--pending) img.booth-qr__real');
    await expect(img).toBeVisible({ timeout });
    const src = (await img.getAttribute('src'))!;
    const r = await booth.request.get(new URL(src, booth.url()).toString());
    expect(r.status(), 'QR image').toBe(200);
    return decodeQr(Buffer.from(await r.body()));
}

/** Delete a photo the way the booth's delete button does (api/deletePhoto.php, with the page's CSRF token). */
export async function deletePhoto(page: Page, file: string) {
    const r = (await page.evaluate(
        `(async () => {
            const fd = new FormData();
            fd.append('file', ${JSON.stringify(file)});
            if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + '/deletePhoto.php', { method: 'POST', body: fd });
            return { status: res.status, body: await res.text() };
        })()`,
    )) as { status: number; body: string };
    expect(r.status, r.body).toBe(200);
    return JSON.parse(r.body);
}

export type UploadStatus = { qr: 'pending' | 'done' | 'failed' | 'none'; sections: Record<string, 'pending' | 'done' | 'failed'> };

/** How the background uploads of photo `name` stand (FSD §8g.4, api/booth/upload-status.php). */
export async function uploadStatus(name: string): Promise<UploadStatus> {
    const r = await fetch(`${BASE}/api/booth/upload-status.php?photo=${encodeURIComponent(name)}`);
    expect(r.status, 'upload-status.php').toBe(200);
    return (await r.json()) as UploadStatus;
}

/** Waits until no upload of photo `name` is pending (FR-8g.10); returns the states and when they settled. */
export async function uploadsSettled(name: string, timeout = 90_000): Promise<UploadStatus & { at: number }> {
    const end = Date.now() + timeout;
    for (;;) {
        const status = await uploadStatus(name);
        const states = Object.values(status.sections);
        if (states.length > 0 && !states.includes('pending')) return { ...status, at: Date.now() };
        if (Date.now() > end) throw new Error(`uploads of ${name} still pending after ${timeout} ms: ${JSON.stringify(status)}`);
        await new Promise((r) => setTimeout(r, 200));
    }
}
