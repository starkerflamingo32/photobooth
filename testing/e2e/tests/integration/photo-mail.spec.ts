// Photo mail attachments (FSD §8d): upstream's api/sendPic.php against the
// test mail server (testing/stack/mail-sink). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, resultPhoto, takePhoto } from '../../lib/booth';
import { mailReady, mailSink, type Mail } from '../../lib/mail';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const GUEST = 'guest@mail-sink.test';
const GUEST2 = 'guest2@mail-sink.test';

/** Test-only helpers of api/booth/test.php. */
async function testOp(op: string, params: Record<string, string> = {}): Promise<any> {
    const q = new URLSearchParams({ op, ...params });
    const r = await fetch(`${BASE}/api/booth/test.php?${q}`, { method: 'POST' });
    const body = await r.json();
    expect(r.status, `test.php ${op}: ${JSON.stringify(body)}`).toBe(200);
    return body;
}
const sha = async (dir: 'images' | 'tmp', name: string): Promise<string> => (await testOp('photo-file', { dir, name })).sha256;
const mainLog = async (): Promise<string[]> => (await testOp('main-log', { n: '200' })).lines;

/**
 * The guest's "send" in upstream's mail dialog: the same POST to api/sendPic.php from the booth
 * page, with its session and CSRF token (assets/js/core.js showMailForm).
 */
async function sendPic(page: Page, image: string, recipient: string): Promise<any> {
    const r = (await page.evaluate(
        `(async () => {
            const fd = new FormData();
            fd.append('image', ${JSON.stringify(image)});
            fd.append('recipient', ${JSON.stringify(recipient)});
            if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + '/sendPic.php', { method: 'POST', body: fd });
            return { status: res.status, body: await res.text() };
        })()`,
    )) as { status: number; body: string };
    expect(r.status, r.body).toBe(200);
    return JSON.parse(r.body);
}

const files = (m: Mail) => m.attachments.map((a) => [a.filename, a.sha256]);
const originalName = (name: string) => name.replace(/\.jpg$/, '-original.jpg');

test.describe.configure({ mode: 'serial' });

test.beforeEach(async ({ admin }) => {
    // Mail on, switch at its default (on), warnings logged; then the test mail server is cleared.
    await adminSet(admin, { 'mail[enabled]': true, 'mail[attach_original]': true, 'dev[loglevel]': 1 });
    await mailReady(admin);
});

async function photo(booth: Page): Promise<string> {
    await openBooth(booth);
    await takePhoto(booth);
    return resultPhoto(booth);
}

test('T-8d-a one guest address · mail with the framed photo <f>, then the original <name>-original.jpg, both byte-identical (FR-8d.1)', async ({ booth }) => {
    const name = await photo(booth);
    const framed = await sha('images', name);
    const original = await sha('tmp', name);
    expect(framed, 'framed and original differ in the test stack').not.toBe(original);
    const answer = await sendPic(booth, name, GUEST);
    expect(answer.success, JSON.stringify(answer)).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    expect(m.envelope_to).toEqual([GUEST]);
    expect(files(m)).toEqual([[name, framed], [originalName(name), original]]);
    expect(m.attachments.every((a) => a.content_type === 'image/jpeg')).toBe(true);
});

test('T-8d-c original removed, loglevel 1 · success, framed photo only, WARNING naming the photo (FR-8d.2)', async ({ booth }) => {
    const name = await photo(booth);
    const framed = await sha('images', name);
    await testOp('photo-original-remove', { name });
    const before = await mainLog();
    const answer = await sendPic(booth, name, GUEST);
    expect(answer.success, JSON.stringify(answer)).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    expect(files(m)).toEqual([[name, framed]]);
    const added = (await mainLog()).filter((l) => !before.includes(l));
    expect(added.some((l) => l.includes('[WARNING]') && l.includes(name)), added.join('\n')).toBe(true);
});

test('T-8d-d admin switch "Original-Foto zusätzlich anhängen" shown and on; off → framed only, no warning; on → both (FR-8d.3)', async ({ booth, admin }) => {
    await admin.goto('/admin/');
    const box = admin.locator('input[type="checkbox"][name="mail[attach_original]"]');
    await expect(box).toBeAttached();
    await expect(box).toBeChecked();
    const name = await photo(booth);
    const framed = await sha('images', name);
    const original = await sha('tmp', name);

    await adminSet(admin, { 'mail[attach_original]': false });
    const before = await mainLog();
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    const [off] = await mailSink.waitFor(1, 'mail with the switch off');
    expect(files(off)).toEqual([[name, framed]]);
    const added = (await mainLog()).filter((l) => !before.includes(l));
    expect(added.filter((l) => l.includes('[WARNING]')), 'no warning while off').toEqual([]);

    await adminSet(admin, { 'mail[attach_original]': true });
    await mailSink.reset();
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    const [on] = await mailSink.waitFor(1, 'mail with the switch on again');
    expect(files(on)).toEqual([[name, framed], [originalName(name), original]]);
});

test('T-8d-e two addresses in one entry · two mails, each with both attachments in order (FR-8d.4)', async ({ booth }) => {
    const name = await photo(booth);
    const want = [[name, await sha('images', name)], [originalName(name), await sha('tmp', name)]];
    expect((await sendPic(booth, name, `${GUEST}, ${GUEST2}`)).success).toBe(true);
    const mails = await mailSink.waitFor(2, 'two photo mails');
    expect(mails).toHaveLength(2);
    expect(mails.map((m) => m.envelope_to.join()).sort()).toEqual([GUEST, GUEST2].sort());
    for (const m of mails) expect(files(m)).toEqual(want);
});
