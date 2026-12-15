// Guest photo mail dialog end to end (FSD §8e): the layer while sending, the lock, the wait
// limit and the German texts. The answer of api/sendPic.php is held by the test where the
// timing matters; the mail itself goes to the test mail server. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { adminSet, stage } from '../../lib/booth';
import { mailReady, mailSink } from '../../lib/mail';
import {
    GUEST, MAIL_TEXT, T_MAIL_DONE, T_MAIL_WAIT, countRequests, holdSendPic, mailDialog, mailLayer, mailMessage,
    openMailDialog, photoView, recipient, sendButton, withAdmin,
} from '../../lib/photo-mail';

test.describe.configure({ mode: 'serial' });

test.beforeEach(async ({ admin }) => {
    await adminSet(admin, { 'mail[enabled]': true });
    await mailReady(admin);
});

test('T-8e-a answer held 3 s · tap "Senden" → layer with the circle and "E-Mail wird gesendet …" over the whole dialog before the request leaves, until the answer (FR-8e.1)', async ({ booth }) => {
    await photoView(booth);
    await openMailDialog(booth);
    await recipient(booth).fill(GUEST);
    const held = await holdSendPic(booth, 3_000);
    const answered = booth.waitForResponse((r) => r.url().includes('/api/sendPic.php'), { timeout: 30_000 });
    await sendButton(booth).click();
    await expect(mailLayer(booth)).toBeVisible();
    await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sending);
    await expect(mailLayer(booth).locator('.bp-spinner')).toBeVisible();
    // Over the whole dialog: the same box, and the dialog's buttons are under it.
    expect(await mailLayer(booth).boundingBox()).toEqual(await mailDialog(booth).boundingBox());
    const covered = await booth.evaluate(() =>
        [...document.querySelectorAll('.modal .modal-buttonbar button, #send-mail-recipient')].every((b) => {
            const r = b.getBoundingClientRect();
            return document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)?.closest('#booth-mail-layer') != null;
        }),
    );
    expect(covered, 'buttons and field under the layer').toBe(true);
    await booth.waitForTimeout(2_000);
    await expect(mailLayer(booth), 'still shown before the answer').toHaveText(MAIL_TEXT.sending);
    await answered;
    expect(held).toHaveLength(1);
    expect(held[0].layerShown, 'layer shown before the request left the page').toBe(true);
    await mailSink.waitFor(1, 'the photo mail');
});

test('T-8e-b on-screen keyboard · type the address on it, Enter on a real keyboard → the layer, one request; its keys add no letter under the layer (FR-8e.1)', async ({ booth, admin }) => {
    await withAdmin(admin, { 'mail[virtualKeyboard]': true }, { 'mail[virtualKeyboard]': false }, async () => {
        await photoView(booth);
        await openMailDialog(booth);
        const key = (ch: string) => booth.locator('#virtual-keyboard .keyboard-button').filter({ hasText: new RegExp(`^${ch.replace(/[.\-]/g, '\\$&')}$`) });
        for (const ch of GUEST) await key(ch).click();
        await expect(recipient(booth)).toHaveValue(GUEST);
        const held = await holdSendPic(booth, 3_000);
        const sent = countRequests(booth, '/api/sendPic.php');
        await recipient(booth).press('Enter');
        await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sending);
        // A tap where the key is lands on the layer; a click sent to the key itself is blocked too.
        await key('x').click({ force: true });
        await key('x').dispatchEvent('click');
        await expect(recipient(booth)).toHaveValue(GUEST);
        await expect(mailLayer(booth)).toBeHidden({ timeout: 30_000 });
        expect(sent.n).toBe(1);
        expect(held[0].layerShown).toBe(true);
    });
});

test('T-8e-c layer shown · "Senden" ×5, Enter, close, a letter, the print key and the photo key → one request, dialog open, nothing started (FR-8e.2)', async ({ booth, admin }) => {
    await withAdmin(admin, { 'print[key]': 80, 'picture[key]': 84 }, { 'print[key]': '', 'picture[key]': '' }, async () => {
        await photoView(booth);
        await openMailDialog(booth);
        await recipient(booth).fill(GUEST);
        await holdSendPic(booth, 4_000);
        const sent = countRequests(booth, '/api/sendPic.php');
        const prints = countRequests(booth, '/api/print.php');
        await sendButton(booth).click();
        await expect(mailLayer(booth)).toBeVisible();
        for (let i = 0; i < 5; i++) await sendButton(booth).click({ force: true });
        await booth.keyboard.press('Enter');
        await booth.locator('.modal .modal-buttonbar button').last().click({ force: true });
        await booth.keyboard.press('x');
        await booth.keyboard.press('p'); // print key (80)
        await booth.keyboard.press('t'); // photo key (84)
        await expect(mailDialog(booth)).toBeVisible();
        await expect(recipient(booth)).toHaveValue(GUEST);
        await expect(stage(booth, 'loader')).not.toHaveClass(/stage--active/);
        await expect(mailLayer(booth)).toBeHidden({ timeout: 30_000 });
        expect(sent.n, 'one send').toBe(1);
        expect(prints.n, 'no print').toBe(0);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
        await expect(stage(booth, 'loader')).not.toHaveClass(/stage--active/);
    });
});

test('T-8e-d picture.time_to_live 5 s, answer held 8 s → no reload under the layer; the photo view stays after it (FR-8e.2)', async ({ booth, admin }) => {
    await withAdmin(admin, { 'picture[time_to_live]': 5 }, { 'picture[time_to_live]': 90 }, async () => {
        await photoView(booth);
        await openMailDialog(booth);
        await recipient(booth).fill(GUEST);
        await holdSendPic(booth, 8_000);
        let navigations = 0;
        const count = (f: { parentFrame(): unknown }) => { if (!f.parentFrame()) navigations++; };
        booth.on('framenavigated', count);
        await sendButton(booth).click();
        await expect(mailLayer(booth)).toBeVisible();
        await expect(mailDialog(booth)).toBeHidden({ timeout: 30_000 });
        booth.off('framenavigated', count);
        expect(navigations, 'no page load while the layer was shown').toBe(0);
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
        expect(await booth.evaluate('boothMail.busy')).toBe(false);
    });
});

test('T-8e-f mail.send_all_later on · add an address → "E-Mail-Adresse gespeichert" with the check mark, then the dialog closes (FR-8e.3)', async ({ booth, admin }) => {
    await withAdmin(admin, { 'mail[send_all_later]': true }, { 'mail[send_all_later]': false }, async () => {
        await photoView(booth);
        await openMailDialog(booth);
        await recipient(booth).fill(GUEST);
        await sendButton(booth).click();
        await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.saved);
        await expect(mailLayer(booth).locator('.bp-check')).toBeVisible();
        await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 2_000 });
        expect(await mailSink.messages(), 'stored, not sent').toEqual([]);
    });
});

test('T-8e-i answer held for good · send → the layer closes T_mail_wait later with the not-sent text; a second send possible (FR-8e.5)', async ({ booth }) => {
    test.setTimeout(120_000);
    await photoView(booth);
    await openMailDialog(booth);
    await recipient(booth).fill(GUEST);
    await holdSendPic(booth, null);
    await sendButton(booth).click();
    const sentAt = Date.now();
    await expect(mailLayer(booth)).toBeVisible();
    await expect(mailLayer(booth)).toBeHidden({ timeout: T_MAIL_WAIT + 5_000 });
    const after = Date.now() - sentAt;
    expect(after).toBeGreaterThanOrEqual(T_MAIL_WAIT - 2_000);
    expect(after).toBeLessThanOrEqual(T_MAIL_WAIT + 2_000);
    await expect(mailMessage(booth)).toHaveText(MAIL_TEXT.failed);
    await expect(mailDialog(booth)).toBeVisible();
    await expect(recipient(booth)).toHaveValue(GUEST);
    await expect(recipient(booth)).not.toHaveAttribute('readonly', /.*/);
    await expect(sendButton(booth)).toBeEnabled();
    await booth.unroute('**/api/sendPic.php');
    await sendButton(booth).click();
    await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sent, { timeout: 30_000 });
});

test('T-8e-p every layer and answer text equals Appendix B (FR-8e.9)', async ({ booth, admin }) => {
    // The last answer needs the dialog again after a stored address; FR-8e.8 (on by default) would hide the mail button.
    await withAdmin(admin, { 'mail[hide_mail_button]': false }, { 'mail[hide_mail_button]': true }, () => textWalk(booth));
});

async function textWalk(booth: Page) {
    await photoView(booth);
    await openMailDialog(booth);
    await recipient(booth).fill(GUEST);
    // Each answer the server can give, then no answer at all (an aborted request).
    const answers: (Record<string, unknown> | 'abort' | 'html')[] = [
        { success: false, error: 'E-Mail address is required', code: 'empty' },
        { success: false, error: 'Invalid email addresses: nope', code: 'invalid' },
        { success: false, error: 'Rate limit exceeded. Please wait a few minutes and try again.', code: 'rate' },
        { success: false, error: 'Failed to send email to x. Error: SMTP Error', code: 'send' },
        { success: false, error: 'Image not found in database', code: 'image' },
        'html',
        'abort',
        { success: true, saved: true },
        { success: true },
    ];
    const expected = [
        MAIL_TEXT.empty, MAIL_TEXT.invalid, MAIL_TEXT.rate, MAIL_TEXT.failed, MAIL_TEXT.failed, MAIL_TEXT.failed, MAIL_TEXT.failed,
        MAIL_TEXT.saved, MAIL_TEXT.sent,
    ];
    let next = 0;
    let sendingSeen = '';
    await booth.route('**/api/sendPic.php', async (route) => {
        sendingSeen = (await mailLayer(booth).textContent().catch(() => '')) ?? '';
        await new Promise((r) => setTimeout(r, 500));
        const a = answers[next++];
        if (a === 'abort') return route.abort();
        if (a === 'html') return route.fulfill({ status: 500, contentType: 'text/html', body: '<b>Fatal error</b>' });
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(a) });
    });
    const seen: string[] = [];
    for (let i = 0; i < answers.length; i++) {
        if (i === answers.length - 1) {
            // The stored answer closed the dialog: open it again for the last one.
            await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 2_000 });
            await openMailDialog(booth);
            await recipient(booth).fill(GUEST);
        }
        await sendButton(booth).click();
        await expect(mailLayer(booth)).toBeVisible();
        expect(sendingSeen === '' || sendingSeen === MAIL_TEXT.sending).toBe(true);
        if (typeof answers[i] === 'object' && (answers[i] as { success?: boolean }).success) {
            await expect(mailLayer(booth).locator('[data-bm="text"]')).not.toHaveText(MAIL_TEXT.sending);
            seen.push((await mailLayer(booth).locator('[data-bm="text"]').textContent()) ?? '');
        } else {
            await expect(mailLayer(booth)).toBeHidden();
            seen.push((await mailMessage(booth).textContent()) ?? '');
            const dialogText = (await mailDialog(booth).innerText()).toLowerCase();
            for (const english of ['invalid', 'rate limit', 'failed', 'required', 'image', 'error']) {
                expect(dialogText, `no English server text: ${english}`).not.toContain(english);
            }
        }
    }
    expect(sendingSeen).toBe(MAIL_TEXT.sending);
    expect(seen).toEqual(expected);
}
