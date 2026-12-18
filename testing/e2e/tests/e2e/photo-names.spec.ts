// Photo file names (FSD §8h) in the admin panel the way staff see it: the naming setting's help text and the
// warning while an upload is on with date names. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect, snap } from '../../lib/fixtures';
import { adminSet } from '../../lib/booth';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

// FSD Appendix C (German UI); English: the booth's own translation in resources/lang/en.json.
const HELP = {
    de: 'Datumsnamen sind erratbar: Fotos mit Online-Link (QR-Code) können damit von Fremden gefunden werden. Bei Upload „Zufällig“ wählen.',
    en: 'Date names can be guessed: strangers can find photos with an online link (QR code) by them. With an upload, choose "Random" („Zufällig“).',
};
const WARNING = 'Achtung: Hochgeladene Fotos haben erratbare Namen und können von Fremden gefunden werden. Dateibenennung auf „Zufällig“ stellen.';

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ browser }) => {
    // Naming, FTP and WebDAV are "advanced" settings.
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, { 'adminpanel[view]': 'advanced' });
    await page.close();
});

test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ baseURL: BASE });
    await adminSet(page, { 'picture[naming]': 'random', 'ftp[enabled]': true, 'webdav[enabled]': false, 'adminpanel[view]': 'basic' });
    await page.close();
});

const card = (page: Page, id: string) => page.locator(`[id="${id}"]`);
const warning = (page: Page, id: string) => card(page, id).locator('.booth-naming-warning');

/** Choose a value or switch the way staff do: through the visible control. */
async function choose(page: Page, naming: 'dateformatted' | 'random') {
    await card(page, 'pictures:picture_naming').locator('select').selectOption(naming);
}
async function toggle(page: Page, id: string, on: boolean) {
    const box = card(page, id).locator('input[type="checkbox"]');
    if ((await box.isChecked()) !== on) await card(page, id).locator('label.adminCheckbox').click();
    await expect(box).toBeChecked({ checked: on });
}

test('T-8h-i admin panel · the naming setting\'s help text warns about date names (FR-8h.7)', async ({ admin }) => {
    await admin.goto('/admin/');
    const lang = (await admin.evaluate('config.ui.language')) as string;
    expect(Object.keys(HELP), `help text for UI language ${lang}`).toContain(lang);
    const naming = card(admin, 'pictures:picture_naming');
    await naming.scrollIntoViewIfNeeded();
    await naming.locator('.adminSettingCard-header label').hover();
    await expect(naming.locator('.adminSettingCard-header .tooltip, .adminSettingCard-header span').filter({ hasText: HELP[lang as keyof typeof HELP] }).first()).toBeVisible();
    await expect(naming.locator('select option[value="random"]')).toHaveText('Zufällig');
    await snap(admin, 'T-8h-i-help');
});

test('T-8h-k upload on · date names warn at once next to naming and upload switch, also after saving; gone with random or upload off (FR-8h.9)', async ({ admin }) => {
    await adminSet(admin, { 'picture[naming]': 'random', 'ftp[enabled]': true, 'webdav[enabled]': false });
    await admin.goto('/admin/');
    await expect(warning(admin, 'pictures:picture_naming')).toBeHidden();

    // Not saved yet: the warning shows at once, next to both settings; the off WebDAV switch has none.
    await choose(admin, 'dateformatted');
    await expect(warning(admin, 'pictures:picture_naming')).toHaveText(WARNING);
    await expect(warning(admin, 'pictures:picture_naming')).toBeVisible();
    await expect(warning(admin, 'ftp:enabled')).toBeVisible();
    await expect(warning(admin, 'webdav:enabled')).toBeHidden();
    await snap(admin, 'T-8h-k-before-save');

    // Saving stays possible; after the panel's reload the warning is still there.
    const saved = admin.waitForResponse((r) => r.url().includes('/api/admin.php') && r.request().method() === 'POST');
    const reloaded = admin.waitForEvent('framenavigated', { predicate: (f) => f === admin.mainFrame(), timeout: 15_000 });
    await admin.locator('#save-admin-btn').click();
    // The panel's own reload can drop the answer's body; adminSet reads it the same way.
    expect((await (await saved).json().catch(() => ({}))).status ?? 'success').toBe('success');
    await reloaded;
    await admin.waitForLoadState('load');
    await expect(card(admin, 'pictures:picture_naming').locator('select')).toHaveValue('dateformatted');
    await expect(warning(admin, 'pictures:picture_naming')).toBeVisible();
    await expect(warning(admin, 'ftp:enabled')).toBeVisible();

    // WebDAV switched on as well: a warning next to it too.
    await toggle(admin, 'webdav:enabled', true);
    await expect(warning(admin, 'webdav:enabled')).toBeVisible();
    await toggle(admin, 'webdav:enabled', false);
    await expect(warning(admin, 'webdav:enabled')).toBeHidden();

    // Random: gone.
    await choose(admin, 'random');
    for (const id of ['pictures:picture_naming', 'ftp:enabled']) await expect(warning(admin, id)).toBeHidden();

    // Date names again, but with the upload off: no warning.
    await choose(admin, 'dateformatted');
    await expect(warning(admin, 'pictures:picture_naming')).toBeVisible();
    await toggle(admin, 'ftp:enabled', false);
    for (const id of ['pictures:picture_naming', 'ftp:enabled']) await expect(warning(admin, id)).toBeHidden();
});
