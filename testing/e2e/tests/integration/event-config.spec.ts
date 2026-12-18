// The Photobooth settings an event needs, as photobooth-setup's install check reports them through the fork's
// bin/booth-config-check (FSD FR-8h.10, FR-8h.11, NFR-15.13). Test IDs are the test plan's.
import { test, expect } from '../../lib/fixtures';
import { adminSet } from '../../lib/booth';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

test.describe.configure({ mode: 'serial' });

type Check = { exit: number; lines: string[] };
async function check(): Promise<Check> {
    const r = await fetch(`${BASE}/api/booth/test.php?op=config-check`, { method: 'POST' });
    const body = await r.json();
    expect(body.ok, JSON.stringify(body)).toBe(true);
    return body as Check;
}
const missing = (c: Check) => c.lines.filter((l) => l.startsWith('MISSING '));

// The test stack's own settings: upload to web-ftp over plain FTP, upstream's filters on.
const STACK = { 'picture[naming]': 'random', 'keying[enabled]': false, 'video[enabled]': false, 'filters[enabled]': true, 'ftp[enabled]': true, 'ftp[type]': 'ftp' };
const EVENT = { ...STACK, 'filters[enabled]': false, 'ftp[type]': 'sftp' };

test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, STACK);
    await page.close();
});

test('T-8h-l booth configured for an event · photo names random (FR-8h.10)', async ({ admin }) => {
    await adminSet(admin, EVENT);
    const c = await check();
    expect(c.lines).toContain('ok photo names random');
    expect(missing(c), 'event config complete').toEqual([]);
    expect(c.exit).toBe(0);

    await adminSet(admin, { 'picture[naming]': 'dateformatted' });
    const dated = await check();
    expect(missing(dated)).toEqual([expect.stringMatching(/^MISSING photo names: /)]);
    expect(dated.exit).toBe(2);
});

test('T-8h-o chroma keying, video, filters off at an event; each one on is reported (FR-8h.11)', async ({ admin }) => {
    await adminSet(admin, EVENT);
    const c = await check();
    for (const what of ['chroma keying', 'video', 'filters']) expect(c.lines).toContain(`ok ${what} off`);
    for (const [field, what] of [
        ['keying[enabled]', 'chroma keying'],
        ['video[enabled]', 'video'],
        ['filters[enabled]', 'filters'],
    ]) {
        await adminSet(admin, { ...EVENT, [field]: true });
        const on = await check();
        expect(missing(on), `${what} on`).toEqual([expect.stringMatching(new RegExp(`^MISSING ${what}: `))]);
        expect(on.exit).toBe(2);
    }
});

test('T-15-n booth configured for an event · FTP upload over SFTP; plain FTP reported (NFR-15.13)', async ({ admin }) => {
    await adminSet(admin, EVENT);
    expect((await check()).lines).toContain('ok FTP upload over SFTP');
    await adminSet(admin, { 'ftp[type]': 'ftp' });
    expect(missing(await check())).toEqual([expect.stringMatching(/^MISSING FTP upload: /)]);
});
