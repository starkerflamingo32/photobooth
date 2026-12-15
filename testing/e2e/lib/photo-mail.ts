// The guest's photo mail dialog (FSD §8e, assets/js/booth-mail.js) and the photo view
// after a mail or a print (FR-7.30, FR-7.31, FR-8e.7, FR-8e.8), as a guest uses them.
import { expect, type Page } from '@playwright/test';
import { adminSet, openBooth, resultPhoto, stage, takePhoto } from './booth';

/** A guest address at the test mail server. Test data only. */
export const GUEST = 'guest@mail-sink.test';

/** Appendix B, photo mail dialog (FR-8e.9). */
export const MAIL_TEXT = {
    sending: 'E-Mail wird gesendet …',
    sent: 'E-Mail gesendet',
    saved: 'E-Mail-Adresse gespeichert',
    empty: 'Bitte E-Mail-Adresse eingeben',
    invalid: 'Ungültige E-Mail-Adresse – bitte prüfen',
    rate: 'Zu viele E-Mails – bitte in ein paar Minuten noch einmal versuchen',
    failed: 'E-Mail konnte nicht gesendet werden – bitte später noch einmal versuchen',
};

/** Appendix A. */
export const T_MAIL_DONE = 2_000;
export const T_MAIL_WAIT = 30_000;
export const T_MAIL_SEND = 20_000;

/** The admin defaults of the switches this feature adds, and the settings the tests touch. */
export const VIEW_DEFAULTS = {
    'mail[back_to_photo]': true,
    'mail[hide_print_button]': false,
    'print[back_to_photo]': false,
    'print[hide_button_after]': true,
};

/** Set admin values for one test and put the given ones back afterwards. */
export async function withAdmin<T>(
    admin: Page,
    values: Record<string, string | number | boolean>,
    restore: Record<string, string | number | boolean>,
    fn: () => Promise<T>,
): Promise<T> {
    await adminSet(admin, values);
    try {
        return await fn();
    } finally {
        await adminSet(admin, restore);
    }
}

/**
 * The admin panel shows each switch with its label in the panel's language (`ui.language`; English in the
 * test stack). Checks that the German label (FSD Appendix C) is the German translation of the setting and
 * that the panel shows the label of one of the two languages.
 */
export async function expectAdminLabels(admin: Page, labels: Record<string, string>) {
    const de = await (await admin.request.get('/resources/lang/de.json')).json();
    const en = await (await admin.request.get('/resources/lang/en.json')).json();
    const html = await admin.content();
    for (const [key, german] of Object.entries(labels)) {
        expect(de[key], `German label of ${key}`).toBe(german);
        expect(en[key], `English label of ${key}`).toBeTruthy();
        expect(html.includes(de[key]) || html.includes(en[key]), `label of ${key} shown in the panel`).toBe(true);
    }
}

export const mailDialog = (page: Page) => page.locator('.modal[data-type="mail"]');
export const mailLayer = (page: Page) => page.locator('#booth-mail-layer');
export const mailMessage = (page: Page) => page.locator('#send-mail-message');
export const recipient = (page: Page) => page.locator('#send-mail-recipient');
export const sendButton = (page: Page) => page.locator('#send-mail-submit');
export const resultButton = (page: Page, command: string) => stage(page, 'result').locator(`[data-command="${command}"]`);

/** A new photo on the booth's photo view; returns its file name. */
export async function photoView(booth: Page): Promise<string> {
    await openBooth(booth);
    await takePhoto(booth);
    return resultPhoto(booth);
}

/** Open the mail dialog from the photo view's mail button. */
export async function openMailDialog(booth: Page) {
    await resultButton(booth, 'mailbtn').click();
    await expect(mailDialog(booth)).toBeVisible();
    await expect(recipient(booth)).toBeVisible();
}

/**
 * Record, in the page, when the layer first shows `text` and when the mail dialog is gone
 * (Date.now() values), so the time between them is not blurred by the test's polling.
 */
export async function watchMailDialog(page: Page, text: string) {
    await page.evaluate((text) => {
        const w = window as unknown as { __mailTimes: { shown?: number; closed?: number } };
        w.__mailTimes = {};
        const obs = new MutationObserver(() => {
            const layer = document.getElementById('booth-mail-layer');
            if (!w.__mailTimes.shown && layer && layer.textContent === text) w.__mailTimes.shown = Date.now();
            if (w.__mailTimes.shown && !w.__mailTimes.closed && !document.querySelector('.modal[data-type="mail"]')) {
                w.__mailTimes.closed = Date.now();
                obs.disconnect();
            }
        });
        obs.observe(document.body, { childList: true, subtree: true, characterData: true });
    }, text);
}

/** The times recorded by watchMailDialog. */
export async function mailTimes(page: Page): Promise<{ shown?: number; closed?: number }> {
    return (await page.evaluate('window.__mailTimes')) as { shown?: number; closed?: number };
}

export type HeldRequest = { layerShown: boolean; at: number };

/**
 * Hold the answers of api/sendPic.php: each request waits `ms` before it goes on to the
 * server, or is never answered (`null`). Records whether the layer was already shown when
 * the request left the page (FR-8e.1).
 */
export async function holdSendPic(page: Page, ms: number | null): Promise<HeldRequest[]> {
    const seen: HeldRequest[] = [];
    await page.route('**/api/sendPic.php', async (route) => {
        const layerShown = await page.evaluate(() => {
            const el = document.getElementById('booth-mail-layer');
            return Boolean(el && el.getBoundingClientRect().width > 0);
        });
        seen.push({ layerShown, at: Date.now() });
        if (ms === null) return;
        await new Promise((r) => setTimeout(r, ms));
        await route.continue().catch(() => {});
    });
    return seen;
}

/** Count requests to a URL part from now on. */
export function countRequests(page: Page, part: string): { n: number } {
    const c = { n: 0 };
    page.on('request', (r) => {
        if (r.url().includes(part)) c.n++;
    });
    return c;
}

/** Open the booth page's gallery over the photo view and the viewer on its first photo. */
export async function openGalleryViewer(booth: Page) {
    await resultButton(booth, 'gallerybtn').click();
    await expect(booth.locator('.gallery--open')).toBeVisible();
    await booth.locator('.gallery--open').locator('[data-pswp-width], .gallery__img, .gallery-list a').first().click();
    await expect(booth.locator('.pswp--open')).toBeVisible();
}
