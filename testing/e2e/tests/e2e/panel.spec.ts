// Quick Settings, the operator panel, on the phone (FSD §12c): tabs, status header, decision card. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect, snap } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint } from '../../lib/booth-print';
import { openBooth, printFromResult, takePhoto } from '../../lib/booth';
import { bp, choice, enterSupply, openPrinterPage, openSettings, openTab, setAutoResume, setSupplies, type Tab } from '../../lib/printer-page';
import { T_PRESENCE, T_UI, setting, testOp, usb } from '../../lib/panel';

const TABS: Tab[] = ['uebersicht', 'drucker', 'aufnahme', 'teilen', 'system'];
const HEADER = ['overall-text', 'kiosk', 'tile-printer', 'tile-supplies', 'tile-power', 'tile-internet', 'uptime'];

/** Page width, and every button, link and switch under 48×48. */
const layout = (page: Page) =>
    page.evaluate(`(() => {
        const small = [];
        for (const el of document.querySelectorAll('button, a, input')) {
            const r = el.getBoundingClientRect();
            if (r.width && (r.width < 48 || r.height < 48)) small.push((el.textContent || el.ariaLabel || '').trim() + ' ' + Math.round(r.width) + 'x' + Math.round(r.height));
        }
        return { width: document.documentElement.scrollWidth, small };
    })()`) as Promise<{ width: number; small: string[] }>;

test('T-12c-a 360×800 · open each tab → five tabs, every setting and function on the tab the table names and only there, nothing wider than the phone (FR-12c.1, FR-12c.2)', async ({ operator }) => {
    const on: Record<Tab, { settings: string[]; items: string[] }> = {
        uebersicht: { settings: [], items: ['pause', 'today-photos', 'today-prints', 'today-last', 'check', 'log-short'] },
        drucker: {
            settings: ['print.allowed', 'print.from_result', 'print.from_gallery', 'print.max_multi'],
            items: ['stage', 'paper', 'prints', 'auto-resume', 'history', 'threshold'],
        },
        aufnahme: {
            settings: ['picture.enabled', 'collage.enabled', 'picture.take_frame', 'picture.cntdwn_time', 'button.force_buzzer', 'screensaver.enabled', 'picture.time_to_live'],
            items: [],
        },
        teilen: {
            settings: ['qr.enabled', 'mail.enabled', 'mail.attach_original', 'ftp.enabled', 'webdav.enabled', 'synctodrive.enabled'],
            items: ['waiting-uploads', 'waiting-mails'],
        },
        system: { settings: ['booth.alarm_sound', 'booth.push'], items: ['sys-power', 'sys-internet', 'sys-disk', 'sys-camera', 'mail-alerts', 'restore', 'log'] },
    };
    await openPrinterPage(operator, 'uebersicht');
    await expect(operator.locator('[data-tab-link]')).toHaveText(['Übersicht', 'Drucker', 'Aufnahme', 'Teilen', 'System']);
    for (const tab of TABS) {
        await openTab(operator, tab);
        await snap(operator, `tab-${tab}.png`);
        for (const other of TABS) {
            for (const key of on[other].settings) await expect(setting(operator, key), `${key} on ${tab}`).toBeVisible({ visible: other === tab });
            for (const name of on[other].items) await expect(bp(operator, name), `${name} on ${tab}`).toBeVisible({ visible: other === tab });
        }
        await expect(operator.locator('[data-action]').first()).toBeVisible({ visible: tab === 'system' });
        const l = await layout(operator);
        expect(l.width, tab + ': page width').toBeLessThanOrEqual(360);
        expect(l.small, tab + ': targets under 48×48').toEqual([]);
    }
});

test('T-12c-ac phone: menu → "Drucker" opens the printer page without tabs; menu → "Quick Settings" opens its own page with five tabs (FR-12c.29)', async ({ operator }) => {
    await operator.goto('/login/');
    await snap(operator, 'menu.png');
    await operator.locator('a', { hasText: 'Drucker' }).click();
    await expect(operator).toHaveURL(/\/printer\/?$/);
    await expect(operator.locator('h1')).toHaveText('Drucker');
    await expect(bp(operator, 'stage')).toHaveText('Kein Druckauftrag');
    await expect(operator.locator('[data-tab-link], [data-setting]')).toHaveCount(0);
    await snap(operator, 'printer.png');
    await bp(operator, 'menu').click();
    await operator.locator('a', { hasText: 'Quick Settings' }).click();
    await expect(operator).toHaveURL(/\/quick-settings\/?$/);
    await expect(operator.locator('h1')).toHaveText('Quick Settings');
    await expect(operator.locator('[data-tab-link]')).toHaveCount(5);
    await expect(bp(operator, 'overall-text')).not.toHaveText('…');
});

test('T-12c-ad printer page and Quick Settings open, ERROR · count changed on one, switch on the other, decided on the printer page → each on both within T_ui, one decision (FR-12c.30)', async ({ booth, operator, operator2 }) => {
    await setSupplies(operator, 12, 31);
    await setAutoResume(operator, false);
    await openPrinterPage(operator2, 'drucker');
    await expect(bp(operator2, 'paper')).toHaveText('Papier: 12 Blatt');
    await sim.scenario('empty-tray');
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => s.request?.copies.at(-1)?.stage === 'ERROR', 'ERROR');
    for (const page of [operator, operator2]) await expect(choice(page, 'foto-da')).toBeVisible({ timeout: T_UI });

    await enterSupply(operator, 'paper', 9);
    await expect(bp(operator2, 'paper')).toHaveText('Papier: 9 Blatt', { timeout: T_UI });
    await openTab(operator2, 'system');
    await bp(operator2, 'mail-low').click();
    await openSettings(operator);
    await expect(bp(operator, 'mail-low')).toHaveText('E-Mail bei fast leer: aus', { timeout: T_UI });

    await sim.action('refill_paper');
    await expect.poll(async () => (await sim.state()).outputs.length, { timeout: 60_000 }).toBe(1);
    await choice(operator, 'foto-da').click();
    await bp(operator, 'confirm-yes').click();
    for (const page of [operator, operator2]) await expect(choice(page, 'foto-da')).toBeHidden({ timeout: T_UI });
    await boothPrint.waitFor((s) => s.request === null || s.request.phase === 'finished', 'over', 60_000);
    expect((await sim.state()).outputs).toHaveLength(1);
    const listed = (await boothPrint.state()).history.at(-1) as { decisions: unknown[] };
    expect(listed.decisions).toHaveLength(1);
});

test('T-12c-b, T-12c-e on every tab, scrolled to its end: header with all values, red with the error text and the decision card on top during ERROR, green afterwards (FR-12c.3, FR-12c.6)', async ({ booth, operator }) => {
    test.setTimeout(180_000);
    await usb(true, true);
    await testOp('power', { mains: '1', charge: '100' });
    await setSupplies(operator, 12, 31);
    await openPrinterPage(operator);
    await setAutoResume(operator, false);
    await sim.scenario('empty-tray');
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => s.request?.copies.at(-1)?.stage === 'ERROR', 'ERROR');
    await expect(choice(operator, 'foto-da')).toBeVisible();
    const header = async (tab: Tab, what: string) => {
        await openTab(operator, tab);
        await operator.evaluate('window.scrollTo(0, document.body.scrollHeight)');
        for (const name of HEADER) {
            await expect(bp(operator, name), `${name} on ${tab}, ${what}`).toBeInViewport();
            await expect(bp(operator, name)).not.toHaveText(/^(…|)$/);
        }
    };
    for (const tab of TABS) {
        await header(tab, 'ERROR');
        await expect(bp(operator, 'overall')).toHaveAttribute('data-level', 'error');
        await expect(bp(operator, 'overall-text')).toHaveText(/Papier/);
        await operator.evaluate('window.scrollTo(0, 0)');
        await expect(choice(operator, 'foto-da'), 'decision card on ' + tab).toBeInViewport();
        await snap(operator, `error-${tab}.png`);
        const above = await operator.evaluate(`(() => {
            const card = document.querySelector('[data-bp="decide"]').getBoundingClientRect().top;
            return [...document.querySelectorAll('main section[data-tab]')].filter((s) => s.dataset.bp !== 'current' && s.getBoundingClientRect().height && s.getBoundingClientRect().top < card).length;
        })()`);
        expect(above, 'nothing of the tab above the card').toBe(0);
    }
    await sim.action('refill_paper');
    await expect.poll(async () => (await sim.state()).outputs.length, { timeout: 60_000 }).toBe(1);
    await choice(operator, 'foto-da').click();
    await bp(operator, 'confirm-yes').click();
    await boothPrint.waitFor((s) => s.request === null || s.request.phase === 'finished', 'over', 60_000);
    // Less than 10 GB free on the test host is a rightful warning; anything red is not.
    await expect(bp(operator, 'overall')).not.toHaveAttribute('data-level', 'error', { timeout: T_PRESENCE + T_UI });
    for (const tab of TABS) await header(tab, 'fine');
    await testOp('power', { clear: '1' });
});
