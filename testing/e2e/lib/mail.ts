// The test mail server (testing/stack/mail-sink) and the admin panel's mail
// settings for the mail alerts (FSD §8c).
import { expect, type Page } from '@playwright/test';
import { adminSet } from './booth';
import { boothPrint } from './booth-print';

export const MAIL_URL = process.env.MAIL_URL ?? 'http://mail-sink:8025';
/** The booth's own address: sender and recipient of every alert (FR-8c.8). Test data only. */
export const MAIL_FROM = 'booth@mail-sink.test';
/** A recipient other than the sender (FR-8c.22). Test data only. */
export const MAIL_STAFF = 'staff@mail-sink.test';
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
    /** ok | refuse (421 at connect) | hang (never answers) | fail (451 to MAIL FROM) */
    mode: (mode: 'ok' | 'refuse' | 'hang' | 'fail') => call('POST', '/mode', { mode }),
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
    if (!(s.mail?.configured && s.mail.to === MAIL_FROM)) {
        await adminSet(admin, MAIL_SETTINGS);
        await boothPrint.waitFor((x) => x.mail?.configured === true && x.mail.to === MAIL_FROM, 'mail settings read by booth-printd', 10_000);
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
