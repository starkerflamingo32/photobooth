// Guest photo mail dialog against upstream's api/sendPic.php and the test mail server
// (FSD §8e): sent, refused, too many, a silent mail server, and the view after the mail
// (FR-8e.7, FR-8e.8). Test IDs are the test plan's.
import { test, expect } from '../../lib/fixtures';
import { adminSet, stage } from '../../lib/booth';
import { mailReady, mailSink } from '../../lib/mail';
import {
    GUEST, MAIL_TEXT, T_MAIL_DONE, T_MAIL_SEND, expectAdminLabels, T_MAIL_WAIT, VIEW_DEFAULTS, holdSendPic, mailDialog,
    mailLayer, mailMessage, mailTimes, openGalleryViewer, openMailDialog, photoView, recipient, resultButton, sendButton,
    watchMailDialog, withAdmin,
} from '../../lib/photo-mail';

const T_UI = 2_000;
const SLACK = 500;

test.describe.configure({ mode: 'serial' });

test.beforeEach(async ({ admin }) => {
    await adminSet(admin, { 'mail[enabled]': true });
    await mailReady(admin);
    await mailSink.mode('ok');
});

test.afterEach(async () => {
    await mailSink.mode('ok');
});

/** Send the address in the open dialog; resolves with the answer of api/sendPic.php. */
async function send(booth: import('@playwright/test').Page, address: string): Promise<any> {
    await recipient(booth).fill(address);
    const answer = booth.waitForResponse((r) => r.url().includes('/api/sendPic.php'), { timeout: 60_000 });
    await sendButton(booth).click();
    return (await answer).json();
}

test('T-8e-e send from the photo view → check mark and "E-Mail gesendet"; the dialog closes T_mail_done later; one mail (FR-8e.3)', async ({ booth }) => {
    await photoView(booth);
    await openMailDialog(booth);
    await watchMailDialog(booth, MAIL_TEXT.sent);
    expect((await send(booth, GUEST)).success).toBe(true);
    await expect(mailLayer(booth).locator('.bp-check')).toBeVisible();
    await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sent);
    await expect(mailLayer(booth).locator('.bp-check.bp-go'), 'the check mark is drawn').toBeAttached();
    await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 2_000 });
    // Measured in the page: the test's own polling would add up to a second.
    const times = await mailTimes(booth);
    expect(times.shown && times.closed, JSON.stringify(times)).toBeTruthy();
    const closedAfter = times.closed! - times.shown!;
    expect(closedAfter).toBeGreaterThanOrEqual(T_MAIL_DONE - 500);
    expect(closedAfter).toBeLessThanOrEqual(T_MAIL_DONE + 500);
    const [m] = await mailSink.waitFor(1, 'the photo mail');
    expect(m.envelope_to).toEqual([GUEST]);
    await booth.waitForTimeout(2_000);
    expect(await mailSink.messages(), 'one mail').toHaveLength(1);
});

test('T-8e-g empty, "nope", mail server failing → the German cause under the field; the address kept; the dialog usable (FR-8e.4)', async ({ booth }) => {
    await photoView(booth);
    await openMailDialog(booth);
    expect((await send(booth, '')).code).toBe('empty');
    await expect(mailMessage(booth)).toHaveText(MAIL_TEXT.empty);
    expect((await send(booth, 'nope')).code).toBe('invalid');
    await expect(mailMessage(booth)).toHaveText(MAIL_TEXT.invalid);
    await expect(recipient(booth)).toHaveValue('nope');
    await mailSink.mode('fail');
    expect((await send(booth, GUEST)).code).toBe('send');
    await expect(mailMessage(booth)).toHaveText(MAIL_TEXT.failed);
    await expect(recipient(booth)).toHaveValue(GUEST);
    // Under the field, and the dialog still open and usable.
    expect(await booth.evaluate(() => document.querySelector('#send-mail-recipient')?.nextElementSibling?.id)).toBe('send-mail-message');
    await expect(mailDialog(booth)).toBeVisible();
    await expect(mailLayer(booth)).toBeHidden();
    await expect(sendButton(booth)).toBeEnabled();
    const text = await mailDialog(booth).innerText();
    for (const english of ['Invalid email', 'Failed to send', 'required', 'Rate limit']) expect(text).not.toContain(english);
});

test('T-8e-h mail server failing · 11 sends within a minute → 1–10 not sent, 11 "Zu viele E-Mails …" (FR-8e.4, FR-8e.6)', async ({ booth }) => {
    test.setTimeout(120_000);
    await photoView(booth);
    await openMailDialog(booth);
    await mailSink.mode('fail');
    const codes: string[] = [];
    for (let i = 1; i <= 11; i++) {
        codes.push((await send(booth, GUEST)).code);
        await expect(mailLayer(booth)).toBeHidden();
        await expect(mailMessage(booth)).toHaveText(i <= 10 ? MAIL_TEXT.failed : MAIL_TEXT.rate);
    }
    expect(codes).toEqual([...Array(10).fill('send'), 'rate']);
    await expect(mailDialog(booth)).not.toContainText('Rate limit');
});

test('T-8e-j mail server silent · while the photo mail waits, the state and a second page of the same browser answer within T_ui; the mail ends "not sent" (FR-8e.6)', async ({ booth }) => {
    test.setTimeout(120_000);
    await photoView(booth);
    await openMailDialog(booth);
    await mailSink.mode('hang');
    await recipient(booth).fill(GUEST);
    const sentAt = Date.now();
    await sendButton(booth).click();
    await expect(mailLayer(booth)).toBeVisible();
    await booth.waitForTimeout(2_000);
    const stateMs = (await booth.evaluate(`(async () => {
        const t = performance.now();
        await (await fetch(environment.publicFolders.api + '/booth/state.php', { cache: 'no-store' })).json();
        return performance.now() - t;
    })()`)) as number;
    expect(stateMs, 'state answered while the mail waits').toBeLessThanOrEqual(T_UI);
    const second = await booth.context().newPage();
    const t = Date.now();
    await second.goto('/', { waitUntil: 'commit' });
    expect(Date.now() - t, 'second page of the same browser answered while the mail waits').toBeLessThanOrEqual(T_UI);
    await expect(stage(second, 'start')).toHaveClass(/stage--active/);
    await second.close();
    await expect(mailLayer(booth)).toBeHidden({ timeout: T_MAIL_SEND + T_UI + 5_000 });
    expect(Date.now() - sentAt, 'ended by the mail server timeout, before T_mail_wait').toBeLessThan(T_MAIL_WAIT);
    await expect(mailMessage(booth)).toHaveText(MAIL_TEXT.failed);
});

test('T-8e-k default · send from the photo view → the photo view stays with its print button, its mail button hidden; the start screen picture.time_to_live after the close (FR-8e.7, FR-8e.8)', async ({ booth, admin }) => {
    test.setTimeout(120_000);
    await withAdmin(admin, { 'picture[time_to_live]': 12 }, { 'picture[time_to_live]': 90 }, async () => {
        const name = await photoView(booth);
        await openMailDialog(booth);
        // Held 5 s: an upstream timer started at the send would end 5 s after the close.
        await holdSendPic(booth, 5_000);
        await recipient(booth).fill(GUEST);
        await sendButton(booth).click();
        await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sent, { timeout: 30_000 });
        await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 1_000 });
        const closedAt = Date.now();
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
        expect(await booth.evaluate('photoBooth.filename')).toBe(name);
        await expect(resultButton(booth, 'mailbtn')).toBeHidden();
        await expect(resultButton(booth, 'printbtn')).toBeVisible();
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 20_000 });
        const after = Date.now() - closedAt;
        expect(after, 'counted from the close').toBeGreaterThanOrEqual(10_000);
        expect(after).toBeLessThanOrEqual(14_000);
    });
});

test('T-8e-l mail.back_to_photo off · send → the start screen within T_ui of the close; back does not show the photo view (FR-8e.7)', async ({ booth, admin }) => {
    await withAdmin(admin, { 'mail[back_to_photo]': false }, VIEW_DEFAULTS, async () => {
        await photoView(booth);
        await openMailDialog(booth);
        expect((await send(booth, GUEST)).success).toBe(true);
        await expect(mailLayer(booth)).toHaveText(MAIL_TEXT.sent);
        await expect(stage(booth, 'result'), 'not before the check mark has shown').toHaveClass(/stage--active/);
        await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 1_000 });
        const closedAt = Date.now();
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: T_UI + SLACK });
        expect(Date.now() - closedAt).toBeLessThanOrEqual(T_UI + SLACK);
        await booth.goBack().catch(() => null);
        await booth.waitForLoadState();
        await booth.waitForTimeout(1_000);
        await expect(booth.locator('.stage--active[data-stage="result"]')).toHaveCount(0);
    });
});

test('T-8e-m either switch value · send from the gallery → the dialog closes, the gallery stays open (FR-8e.7)', async ({ booth, admin }) => {
    test.setTimeout(150_000);
    for (const back of [true, false]) {
        await withAdmin(admin, { 'mail[back_to_photo]': back }, VIEW_DEFAULTS, async () => {
            await mailSink.reset();
            await photoView(booth);
            await openGalleryViewer(booth);
            await booth.locator('.pswp__button--mail').first().click();
            await expect(mailDialog(booth)).toBeVisible();
            expect((await send(booth, GUEST)).success).toBe(true);
            await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 1_000 });
            await booth.waitForTimeout(T_UI + SLACK);
            await expect(booth.locator('.pswp--open'), `viewer open, back_to_photo ${back}`).toBeVisible();
            await expect(stage(booth, 'start')).not.toHaveClass(/stage--active/);
            await mailSink.waitFor(1, 'the gallery mail');
        });
    }
});

test('T-8e-n fresh config · admin mail section: "Nach dem Senden auf der Fotoansicht bleiben" on, "E-Mail-Knopf nach dem Senden ausblenden" on (FR-8e.7, FR-8e.8)', async ({ admin }) => {
    await admin.goto('/admin/');
    const back = admin.locator('input[type="checkbox"][name="mail[back_to_photo]"]');
    const hide = admin.locator('input[type="checkbox"][name="mail[hide_mail_button]"]');
    await expect(back).toBeAttached();
    await expect(hide).toBeAttached();
    expect(await back.isChecked()).toBe(true);
    expect(await hide.isChecked()).toBe(true);
    await expectAdminLabels(admin, {
        'mail:mail_back_to_photo': 'Nach dem Senden auf der Fotoansicht bleiben',
        'mail:mail_hide_mail_button': 'E-Mail-Knopf nach dem Senden ausblenden',
    });
});

test('T-8e-o mail.hide_mail_button on · send; tap the place of the mail button; a new photo → no mail button, no dialog; the new photo has it; off → it stays (FR-8e.8)', async ({ booth, admin }) => {
    test.setTimeout(180_000);
    await photoView(booth);
    await openMailDialog(booth);
    expect((await send(booth, GUEST)).success).toBe(true);
    await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 1_000 });
    await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
    await expect(resultButton(booth, 'mailbtn')).toBeHidden();
    await expect(resultButton(booth, 'printbtn')).toBeVisible();
    // Upstream's button handler called directly: still no dialog from this photo view.
    await booth.evaluate("$('.stage[data-stage=\"result\"] .mailbtn').first().trigger('click')");
    await booth.waitForTimeout(1_000);
    await expect(mailDialog(booth)).toBeHidden();
    await resultButton(booth, 'newpic').click();
    await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: 60_000 });
    await expect(resultButton(booth, 'mailbtn')).toBeVisible({ timeout: 60_000 });
    await withAdmin(admin, { 'mail[hide_mail_button]': false }, { 'mail[hide_mail_button]': true }, async () => {
        await photoView(booth);
        await openMailDialog(booth);
        expect((await send(booth, GUEST)).success).toBe(true);
        await expect(mailDialog(booth)).toBeHidden({ timeout: T_MAIL_DONE + 1_000 });
        await expect(resultButton(booth, 'mailbtn')).toBeVisible();
        await expect(resultButton(booth, 'printbtn')).toBeVisible();
    });
});

test('T-7-af start screen, gallery and the mail dialog open · save a setting → no reload while open; reload after both closed (FR-7.24)', async ({ booth, admin }) => {
    await photoView(booth);
    await booth.goto('/');
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
    await booth.locator('.gallery-button').first().click();
    await expect(booth.locator('.gallery--open')).toBeVisible();
    await booth.locator('.gallery--open').locator('[data-pswp-width], .gallery__img, .gallery-list a').first().click();
    await expect(booth.locator('.pswp--open')).toBeVisible();
    await booth.locator('.pswp__button--mail').first().click();
    await expect(mailDialog(booth)).toBeVisible();
    await booth.evaluate('window.__noReload = true');
    try {
        await adminSet(admin, { 'picture[time_to_live]': 91 });
        await booth.waitForTimeout(5_000);
        expect(await booth.evaluate('window.__noReload === true'), 'no reload under the dialog').toBe(true);
        await booth.locator('.modal .modal-buttonbar button').last().click();
        await expect(mailDialog(booth)).toBeHidden();
        await booth.waitForTimeout(3_000);
        expect(await booth.evaluate('window.__noReload === true'), 'no reload under the gallery').toBe(true);
        await booth.keyboard.press('Escape');
        await booth.locator('[data-command="gallery__close"]').first().click({ timeout: 5_000 }).catch(() => {});
        await expect(booth.locator('.gallery--open')).toHaveCount(0);
        await expect.poll(async () => booth.evaluate('window.__noReload === true').catch(() => false), { timeout: T_UI + 2_000 }).toBe(false);
        await expect(stage(booth, 'start')).toHaveClass(/stage--active/);
    } finally {
        await adminSet(admin, { 'picture[time_to_live]': 90 });
    }
});
