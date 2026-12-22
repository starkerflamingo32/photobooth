// The operator panel (FSD §12c) as the tests drive it: test hooks for the laptop's devices and the
// settings, and the panel's own controls.
import { expect, type Page } from '@playwright/test';
import { bp } from './printer-page';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

/** Appendix A. */
export const T_UI = 2_000;
export const T_APPLY = 4_000;
export const T_KIOSK_GONE = 15_000;
export const T_PRESENCE = 10_000;

export type Settings = Record<string, boolean | number | null>;

export async function testOp(op: string, q: Record<string, string> = {}, body?: unknown): Promise<any> {
    const r = await fetch(BASE + '/api/booth/test.php?' + new URLSearchParams({ op, ...q }), {
        method: 'POST',
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    const answer = await r.json();
    expect(answer.ok, op + ': ' + JSON.stringify(answer)).toBe(true);
    return answer;
}

/** The settings in effect on the server (what a page loaded now gets). */
export const serverSettings = async (): Promise<Settings> => (await testOp('panel-config')).settings;

/** The settings a test of this file starts from and leaves behind (Photobooth's defaults for them, short countdown). */
export const START: Settings = {
    'print.from_result': true,
    'print.from_gallery': true,
    'print.max_multi': 1,
    'picture.enabled': true,
    'picture.take_frame': false,
    'picture.cntdwn_time': 5,
    'picture.time_to_live': 90,
    'collage.enabled': true,
    'button.force_buzzer': false,
    'screensaver.enabled': false,
    'qr.enabled': true,
    'mail.enabled': true,
    'mail.attach_original': false,
    'ftp.enabled': true,
    'webdav.enabled': false,
    'synctodrive.enabled': false,
};

/** Printer and camera on the USB bus (null: the bus cannot be read, as in every other test). */
export const usb = (printer: boolean, camera: boolean) => testOp('usb', { printer: printer ? '1' : '0', camera: camera ? '1' : '0' });

export const setting = (page: Page, key: string) => page.locator(`[data-setting="${key}"]`);
export const toggle = (page: Page, key: string) => setting(page, key).locator('[role="switch"]');
export const note = (page: Page, key: string) => setting(page, key).locator('[data-note]');
export const stepValue = (page: Page, key: string) => setting(page, key).locator('[data-value]');

/** Tap + or − until the setting shows `n`. */
export async function step(page: Page, key: string, n: number) {
    const now = parseInt((await stepValue(page, key).textContent()) ?? '', 10);
    const button = setting(page, key).locator(`[data-step="${n > now ? 1 : -1}"]`);
    for (let i = 0; i < Math.abs(n - now); i++) await button.click();
    await expect(stepValue(page, key)).toHaveText(new RegExp(`^${n}( s)?$`));
}

export const HELD = 'Wartet auf nächstes Foto';
export const ACTIVE = /^Aktiv seit \d\d:\d\d$/;

/** The confirmation of the panel: its title, then yes or no. */
export async function answerAsk(page: Page, title: string, yes: boolean) {
    await expect(bp(page, 'ask-title')).toHaveText(title);
    await bp(page, yes ? 'ask-yes' : 'ask-no').click();
    await expect(bp(page, 'ask')).toBeHidden();
}

/** The panel's part of the operator poll, as this page's session gets it. */
export const panelState = (page: Page): Promise<any> =>
    page.evaluate(`fetch(boothPrinterConfig.api + '/state.php', { cache: 'no-store' }).then((r) => r.json()).then((a) => a.operator_panel)`);

/** Counts page loads and capture requests of a booth page from now on. */
export function watch(booth: Page) {
    const seen = { loads: 0, captures: 0, countdownAt: 0 };
    booth.on('load', () => seen.loads++);
    booth.on('request', (r) => {
        if (r.url().includes('/api/capture.php')) seen.captures++;
    });
    return seen;
}

/** First number of the countdown the booth shows. */
export async function firstCountdown(booth: Page, timeout = T_APPLY): Promise<number> {
    const number = booth.locator('.countdown-number');
    await expect(number).toBeVisible({ timeout });
    return parseInt((await number.textContent()) ?? '', 10);
}
