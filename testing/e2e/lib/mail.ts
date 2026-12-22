// The test mail server (testing/stack/mail-sink) and the admin panel's mail
// settings for the mail alerts (FSD §8c).
import { expect, type Page } from '@playwright/test';
import { adminSet } from './booth';
import { boothPrint } from './booth-print';

export const MAIL_URL = process.env.MAIL_URL ?? 'http://mail-sink:8025';
/** The booth's own address: sender and recipient of every alert (FR-8c.8). Test data only. */
export const MAIL_FROM = 'booth@mail-sink.test';
/** A recipient other than the sender (FR-8c.35). Test data only. */
export const MAIL_STAFF = 'staff@mail-sink.test';
/** The admin mail account's sender address and login (FR-8c.28). Test data only. */
export const MAIL_ADMIN_FROM = 'admin@mail-sink.test';
export const MAIL_ADMIN_LOGIN = 'admin-test';
/** Admin mail account switched on and complete, on the same test mail server (FR-8c.28, FR-8c.29). */
export const MAIL_ADMIN_SETTINGS = {
    'mail[admin_account]': true,
    'mail[admin_host]': 'mail-sink',
    'mail[admin_port]': 587,
    'mail[admin_secure]': 'tls',
    'mail[admin_username]': MAIL_ADMIN_LOGIN,
    'mail[admin_password]': 'test-only-admin-mail',
    'mail[admin_fromAddress]': MAIL_ADMIN_FROM,
};
/** Back to no admin account and no recipient (the defaults). */
export const MAIL_ADMIN_OFF = {
    'mail[admin_account]': false,
    'mail[admin_host]': '',
    'mail[admin_port]': 587,
    'mail[admin_secure]': 'tls',
    'mail[admin_username]': '',
    'mail[admin_password]': '',
    'mail[admin_fromAddress]': '',
    'mail[admin_to]': '',
};
/** The guest backup account's sender address and login (FR-8e.10). Test data only. */
export const MAIL_BACKUP_FROM = 'backup@mail-sink.test';
export const MAIL_BACKUP_LOGIN = 'backup-test';
/** Guest backup account switched on and complete, on the same test mail server. */
export const MAIL_BACKUP_SETTINGS = {
    'mail[backup_account]': true,
    'mail[backup_host]': 'mail-sink',
    'mail[backup_port]': 587,
    'mail[backup_secure]': 'tls',
    'mail[backup_username]': MAIL_BACKUP_LOGIN,
    'mail[backup_password]': 'test-only-backup-mail',
    'mail[backup_fromAddress]': MAIL_BACKUP_FROM,
};
/** Back to no guest backup account (the defaults). */
export const MAIL_BACKUP_OFF = {
    'mail[backup_account]': false,
    'mail[backup_host]': '',
    'mail[backup_port]': 587,
    'mail[backup_secure]': 'tls',
    'mail[backup_username]': '',
    'mail[backup_password]': '',
    'mail[backup_fromAddress]': '',
};
/** A port of the test mail server that accepts connections and never answers. */
export const MAIL_SILENT_PORT = 2525;
export const MAIL_SETTINGS = {
    'mail[host]': 'mail-sink',
    'mail[port]': 587,
    'mail[secure]': 'tls',
    'mail[username]': 'booth-test',
    'mail[password]': 'test-only-mail',
    'mail[fromAddress]': MAIL_FROM,
    'mail[fromName]': 'Photobooth Test',
};

export type Mail = {
    time: number;
    envelope_from: string;
    envelope_to: string[];
    from: string;
    to: string;
    subject: string;
    body: string;
    login: string | null;
    tls: boolean;
    /** Attachments in mail order (FSD §8d tests). */
    attachments: { filename: string; content_type: string; size: number; sha256: string }[];
};

async function call(method: string, path: string, body?: unknown): Promise<any> {
    const res = await fetch(MAIL_URL + path, {
        method,
        body: body === undefined ? undefined : JSON.stringify(body),
        headers: { 'Content-Type': 'application/json' },
    });
    expect(res.status, `mail-sink ${method} ${path}`).toBe(200);
    return res.json();
}

export const mailSink = {
    reset: () => call('POST', '/reset', {}),
    /** ok | refuse (421 at connect) | hang (never answers) | fail (451 to MAIL FROM) | drop (takes the mail, closes without an answer); unknown (550 user unknown) | limit (450 send limit); the last four with login: only for that login */
    mode: (mode: 'ok' | 'refuse' | 'hang' | 'fail' | 'drop' | 'unknown' | 'limit', login?: string) => call('POST', '/mode', login ? { mode, login } : { mode }),
    messages: async (): Promise<Mail[]> =>
        ((await call('GET', '/messages')).messages as Mail[]).map((m) => ({ ...m, body: m.body.replace(/\r\n/g, '\n') })),
    /** Wait until n mails have arrived; returns them. */
    waitFor: async (n: number, what: string, timeoutMs = 30_000): Promise<Mail[]> => {
        const end = Date.now() + timeoutMs;
        for (;;) {
            const m = await mailSink.messages();
            if (m.length >= n) return m;
            if (Date.now() > end) throw new Error(`timeout waiting for ${n} mail(s): ${what}; got ${JSON.stringify(m.map((x) => x.subject))}`);
            await new Promise((r) => setTimeout(r, 250));
        }
    },
};

/**
 * The admin panel's SMTP settings point at the test mail server (the photo
 * mail's settings, FR-8c.8), set through the panel as staff do; skipped when
 * booth-printd already reports them. Clears the mail server.
 */
export async function mailReady(admin: Page) {
    const s = await boothPrint.state();
    if (!(s.mail?.configured && s.mail.to === MAIL_FROM && s.mail.account === 'guest' && !s.mail.to_set)) {
        await adminSet(admin, { ...MAIL_SETTINGS, ...MAIL_ADMIN_OFF });
        await boothPrint.waitFor(
            (x) => x.mail?.configured === true && x.mail.to === MAIL_FROM && x.mail.account === 'guest' && !x.mail.to_set,
            'mail settings read by booth-printd',
            10_000,
        );
    }
    await mailSink.reset();
}

/** {{T_mail_keep}} for this test (reset by the next test's booth-printd reset). */
export async function mailKeep(seconds: number) {
    const r = await fetch((process.env.BOOTH_URL ?? 'http://host.docker.internal:18080') + '/api/booth/test.php?op=mail-keep&s=' + seconds, { method: 'POST' });
    expect(r.status, 'booth-printd mail keep: ' + (await r.text())).toBe(200);
}

/** {{T_mail_send}} for this test (reset by the next test's booth-printd reset). */
export async function mailSend(seconds: number) {
    const r = await fetch((process.env.BOOTH_URL ?? 'http://host.docker.internal:18080') + '/api/booth/test.php?op=mail-send&s=' + seconds, { method: 'POST' });
    expect(r.status, 'booth-printd mail send limit: ' + (await r.text())).toBe(200);
}

/** Makes the guest account's pause (FR-8e.14) `seconds` older; whether there was one and whether it still holds. */
export async function mailPause(seconds = 0): Promise<{ found: boolean; active: boolean }> {
    const r = await fetch((process.env.BOOTH_URL ?? 'http://host.docker.internal:18080') + '/api/booth/test.php?op=mail-pause&s=' + seconds, { method: 'POST' });
    const body = await r.json();
    expect(r.status, 'guest mail pause: ' + JSON.stringify(body)).toBe(200);
    return body;
}
