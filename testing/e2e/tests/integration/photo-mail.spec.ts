// Photo mail attachments (FSD §8d): upstream's api/sendPic.php against the
// test mail server (testing/stack/mail-sink). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, openBooth, resultPhoto, takePhoto } from '../../lib/booth';
import { mailReady, mailSink, type Mail } from '../../lib/mail';
import { openMailDialog, recipient as recipientField } from '../../lib/photo-mail';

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
type Copy = { name: string; size: number; sha256: string; age: number; width?: number; height?: number; quality?: number };
/** The mail copies on the booth (FR-8d.5), by attachment name. */
const mailCopies = async (): Promise<Record<string, Copy>> =>
    Object.fromEntries(((await testOp('mail-copies')).copies as Copy[]).map((c) => [c.name, c]));
/** Replace a stored photo file with a test picture of w × h (w 0: not a picture). */
const fixture = async (dir: 'images' | 'tmp', name: string, w: number, h: number) => testOp('photo-fixture', { dir, name, w: String(w), h: String(h) });
/** What each attachment must be: its mail copy (FR-8d.5). */
async function expected(names: string[]): Promise<string[][]> {
    const copies = await mailCopies();
    return names.map((n) => {
        expect(copies[n], `mail copy of ${n}`).toBeDefined();
        return [n, copies[n].sha256];
    });
}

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
    // No mail copies left from earlier tests (FR-8d.7).
    await testOp('mail-copy-age', { s: '86400' });
});

async function photo(booth: Page): Promise<string> {
    await openBooth(booth);
    await takePhoto(booth);
    return resultPhoto(booth);
}

test('T-8d-a one guest address · mail with the framed photo <f>, then the original <name>-original.jpg, each as its mail copy (FR-8d.1)', async ({ booth }) => {
    const name = await photo(booth);
    const framed = await sha('images', name);
    const original = await sha('tmp', name);
    expect(framed, 'framed and original differ in the test stack').not.toBe(original);
    const answer = await sendPic(booth, name, GUEST);
    expect(answer.success, JSON.stringify(answer)).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    expect(m.envelope_to).toEqual([GUEST]);
    expect(files(m)).toEqual(await expected([name, originalName(name)]));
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
    expect(framed).toBeTruthy();
    expect(files(m)).toEqual(await expected([name]));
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
    expect(framed && original).toBeTruthy();
    expect(files(off)).toEqual(await expected([name]));
    const added = (await mainLog()).filter((l) => !before.includes(l));
    expect(added.filter((l) => l.includes('[WARNING]')), 'no warning while off').toEqual([]);

    await adminSet(admin, { 'mail[attach_original]': true });
    await mailSink.reset();
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    const [on] = await mailSink.waitFor(1, 'mail with the switch on again');
    expect(files(on)).toEqual(await expected([name, originalName(name)]));
});

test('T-8d-e two addresses in one entry · two mails, each with both attachments in order (FR-8d.4)', async ({ booth }) => {
    const name = await photo(booth);
    expect((await sendPic(booth, name, `${GUEST}, ${GUEST2}`)).success).toBe(true);
    const mails = await mailSink.waitFor(2, 'two photo mails');
    const want = await expected([name, originalName(name)]);
    expect(mails).toHaveLength(2);
    expect(mails.map((m) => m.envelope_to.join()).sort()).toEqual([GUEST, GUEST2].sort());
    for (const m of mails) expect(files(m)).toEqual(want);
});

test('T-8d-f framed 4650×3149, original 2976×1984 at quality 95 · framed copy 3000 px, original its own size, both quality 85 and smaller; stored files unchanged (FR-8d.5)', async ({ booth }) => {
    const name = await photo(booth);
    await fixture('images', name, 4650, 3149);
    await fixture('tmp', name, 2976, 1984);
    const stored = { framed: await testOp('photo-file', { dir: 'images', name }), original: await testOp('photo-file', { dir: 'tmp', name }) };
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    const copies = await mailCopies();
    const framed = copies[name];
    const original = copies[originalName(name)];
    expect(files(m)).toEqual([[name, framed.sha256], [originalName(name), original.sha256]]);
    expect([framed.width, framed.height]).toEqual([3000, 2032]);
    expect(Math.abs(framed.width! / framed.height! - 4650 / 3149)).toBeLessThan(1 / 2032);
    expect([original.width, original.height]).toEqual([2976, 1984]);
    for (const c of [framed, original]) expect(Math.abs(c.quality! - 85), `${c.name} quality ${c.quality}`).toBeLessThanOrEqual(2);
    expect(framed.size).toBeLessThan(stored.framed.size);
    expect(original.size).toBeLessThan(stored.original.size);
    expect(await sha('images', name)).toBe(stored.framed.sha256);
    expect(await sha('tmp', name)).toBe(stored.original.sha256);
});

test('T-8d-h original not a picture, loglevel 1 · success, the stored file attached, WARNING naming the photo (FR-8d.6)', async ({ booth }) => {
    const name = await photo(booth);
    const bad = await fixture('tmp', name, 0, 1);
    const before = await mainLog();
    const answer = await sendPic(booth, name, GUEST);
    expect(answer.success, JSON.stringify(answer)).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    expect(m.attachments).toHaveLength(2);
    expect(files(m)[1]).toEqual([originalName(name), bad.sha256]);
    const added = (await mainLog()).filter((l) => !before.includes(l));
    expect(added.some((l) => l.includes('[WARNING]') && l.includes(name)), added.join('\n')).toBe(true);
});

test('T-8d-i mail dialog opened · copies ready before the send, one run, reused, gone after MAIL_COPY_KEEP and with the photo, not served (FR-8d.7)', async ({ booth }) => {
    const name = await photo(booth);
    await fixture('images', name, 4650, 3149);
    await openMailDialog(booth);
    // Made in the background from the dialog's opening, before any send.
    await expect.poll(async () => Object.keys(await mailCopies()).sort(), { timeout: 15_000 }).toEqual([name, originalName(name)].sort());
    const ready = await mailCopies();
    await recipientField(booth).fill(GUEST);
    const t0 = Date.now();
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    const sendMs = Date.now() - t0;
    const [m] = await mailSink.waitFor(1, 'photo mail');
    expect(files(m)).toEqual([[name, ready[name].sha256], [originalName(name), ready[originalName(name)].sha256]]);
    const after = await mailCopies();
    expect(after[name].sha256, 'the send made no second copy').toBe(ready[name].sha256);
    expect(after[name].age, 'the copy is the one made at the dialog opening').toBeGreaterThanOrEqual(ready[name].age);
    expect(sendMs, 'send with ready copies').toBeLessThan(5_000);
    // Not reachable over HTTP.
    const base = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
    for (const path of [`data/booth-print/mail-copy/${name}`, 'data/booth-print/mail-copy/']) {
        expect([403, 404], path).toContain((await fetch(`${base}/${path}`)).status);
    }
    // Deleted MAIL_COPY_KEEP (15 min) after they were made.
    await testOp('mail-copy-age', { s: '840' });
    expect(Object.keys(await mailCopies()).sort(), 'still there after 14 min').toEqual([name, originalName(name)].sort());
    await testOp('mail-copy-age', { s: '60' });
    expect(Object.keys(await mailCopies()), 'gone after 15 min').toEqual([]);
});

test('T-8d-i send right after the dialog opens · one run only, mail with the copies (FR-8d.7)', async ({ booth }) => {
    const name = await photo(booth);
    await fixture('images', name, 6000, 4000);
    await openMailDialog(booth);
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    const [m] = await mailSink.waitFor(1, 'photo mail');
    const copies = await mailCopies();
    expect(files(m)).toEqual([[name, copies[name].sha256], [originalName(name), copies[originalName(name)].sha256]]);
    expect(Object.keys(copies).filter((n) => n.endsWith('.part')), 'no half-made copy').toEqual([]);
});

test('T-8d-i photo deleted · its mail copies go with it (FR-8d.7)', async ({ booth }) => {
    const name = await photo(booth);
    expect((await sendPic(booth, name, GUEST)).success).toBe(true);
    await mailSink.waitFor(1, 'photo mail');
    expect(Object.keys(await mailCopies())).toContain(name);
    const r = (await booth.evaluate(
        `(async () => {
            const fd = new FormData();
            fd.append('file', ${JSON.stringify(name)});
            if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
            const res = await fetch(environment.publicFolders.api + '/deletePhoto.php', { method: 'POST', body: fd });
            return res.status;
        })()`,
    )) as number;
    expect(r).toBe(200);
    const left = Object.keys(await mailCopies()).filter((n) => n.startsWith(name.replace(/\.jpg$/, '')));
    expect(left).toEqual([]);
});

test('T-8d-j copy of a 6000×4000 picture · lowest priority, one process; state poll and typing within T_ui meanwhile (FR-8d.8)', async ({ booth }) => {
    const T_UI = 2_000;
    const name = await photo(booth);
    await fixture('images', name, 6000, 4000);
    await fixture('tmp', name, 6000, 4000);
    await openMailDialog(booth);
    const seen: { nice: number; io: string }[] = [];
    const polls: number[] = [];
    const end = Date.now() + 15_000;
    let typed = '';
    while (Date.now() < end) {
        const procs = (await testOp('mail-copy-procs')).procs as { nice: number; io: string; cmd: string }[];
        expect(procs.filter((p) => p.cmd.includes('bin/booth-mail-copy ')).length, JSON.stringify(procs)).toBeLessThanOrEqual(1);
        seen.push(...procs);
        const t = Date.now();
        const ok = await booth.evaluate(`fetch(environment.publicFolders.api + '/booth/state.php').then((r) => r.ok)`);
        polls.push(Date.now() - t);
        expect(ok).toBe(true);
        if (typed.length < 12) {
            typed += 'a';
            const k = Date.now();
            await recipientField(booth).pressSequentially('a');
            await expect(recipientField(booth)).toHaveValue(typed, { timeout: T_UI });
            polls.push(Date.now() - k);
        }
        if (Object.keys(await mailCopies()).length === 2) {
            if (seen.length > 0) break;
            // Done between two looks: make them again, as the dialog does.
            await testOp('mail-copy-age', { s: '86400' });
            await booth.evaluate(`(() => {
                const fd = new FormData();
                fd.append('image', ${JSON.stringify(name)});
                if (typeof csrf !== 'undefined') fd.append(csrf.key, csrf.token);
                return fetch(environment.publicFolders.api + '/booth/mail-copy.php', { method: 'POST', body: fd }).then((r) => r.status);
            })()`);
        }
    }
    expect(seen.length, 'a copy process was seen').toBeGreaterThan(0);
    for (const p of seen) {
        expect(p.nice, JSON.stringify(p)).toBe(19);
        expect(p.io, JSON.stringify(p)).toMatch(/^idle/);
    }
    expect(Math.max(...polls), `poll/typing times ${polls.join(',')}`).toBeLessThan(T_UI);
});
