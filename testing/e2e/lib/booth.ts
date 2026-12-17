// Upstream Photobooth's guest and admin pages as a person uses them.
import { expect, type Page } from '@playwright/test';

export const stage = (page: Page, name: 'start' | 'loader' | 'result') =>
    page.locator(`.stage[data-stage="${name}"]`);

/**
 * Wait until no guest print screen is open (booth-printd's state.php sends no
 * `screen`). The open screen returns to the start screen by reloading the page
 * when its countdown ends; a page opened or a photo started before that is cut
 * off (seen as the result screen never coming, or "No resource with given
 * identifier"). Without booth-printd (upstream characterisation) it returns at once.
 */
export async function printScreenClosed(timeoutMs = 30_000) {
    const url = (process.env.BOOTH_URL ?? 'http://host.docker.internal:18080') + '/api/booth/state.php';
    const end = Date.now() + timeoutMs;
    for (;;) {
        const body = await fetch(url).then((r) => (r.ok ? r.json() : null)).catch(() => null);
        if (!body?.ok || !body.screen) return;
        if (Date.now() > end) throw new Error('the guest print screen did not close: ' + JSON.stringify(body.screen));
        await new Promise((r) => setTimeout(r, 250));
    }
}

export async function openBooth(page: Page, path = '/') {
    await gotoAfterPrint(page, path);
    await expect(stage(page, 'start')).toHaveClass(/stage--active/);
}

/**
 * Go to `path` on a page that may just have shown the guest print screen.
 */
export async function gotoAfterPrint(page: Page, path: string) {
    await printScreenClosed();
    // The page itself may still be closing its print screen: booth-print.js then
    // goes to `?refresh=1` (FR-7.15) and interrupts this navigation (T-5-r,
    // 2026-11-29); Chromium may report that as net::ERR_ABORTED instead (T-8c-k,
    // 2026-12-15). Both end on a loaded page, so try once more.
    for (let attempt = 0; ; attempt++) {
        try {
            await page.goto(path);
            break;
        } catch (e) {
            if (attempt >= 2 || !/interrupted by another navigation|net::ERR_ABORTED/i.test(String(e))) throw e;
            await page.waitForLoadState();
        }
    }
}

/** Start a photo from the start screen and wait for the result screen. */
export async function takePhoto(page: Page) {
    await page.locator('[data-command="takePic"]').first().click();
    // Countdown (picture.cntdwn_time, default 5 s), capture via the fake DSLR,
    // processing, FTP upload to web-ftp.
    await expect(stage(page, 'result')).toHaveClass(/stage--active/, { timeout: 60_000 });
}

/** Press the print button on the result screen. Returns the print API answer. */
export async function printFromResult(page: Page) {
    const answer = page.waitForResponse((r) => r.url().includes('/api/print.php'), { timeout: 30_000 });
    await stage(page, 'result').locator('[data-command="printbtn"]').click();
    const res = await answer;
    return { status: res.status(), body: await res.json().catch(async () => ({ raw: await res.text() })) };
}

/** File name of the photo on the result screen (what its print button sends). */
export async function resultPhoto(page: Page): Promise<string> {
    // core.js keeps it in a top-level const, which is not a window property.
    const name = (await page.evaluate('photoBooth.filename')) as string;
    expect(name, 'a photo on the result screen').toMatch(/^[A-Za-z0-9._-]+\.jpg$/);
    return name;
}

/**
 * Change admin panel settings the way staff do: open /admin/, set the fields,
 * press save. Fields are set through the form element (some live in collapsed
 * sections or other view modes); the save goes through the panel's own button.
 */
export async function adminSet(page: Page, values: Record<string, string | number | boolean>) {
    await page.goto('/admin/');
    await expect(page.locator('#save-admin-btn')).toBeAttached();
    const missing = await page.evaluate((values) => {
        const form = document.querySelector('form') as HTMLFormElement;
        const missing: string[] = [];
        for (const [name, value] of Object.entries(values)) {
            const els = form.querySelectorAll<HTMLInputElement>(`[name="${name}"]`);
            if (!els.length) {
                missing.push(name);
                continue;
            }
            els.forEach((el) => {
                if (el.type === 'checkbox') {
                    el.checked = Boolean(value);
                } else if (el.type === 'hidden' && els.length > 1) {
                    // toggle: hidden "false" + checkbox; leave the hidden one
                } else {
                    el.value = String(value);
                }
                el.dispatchEvent(new Event('change', { bubbles: true }));
            });
        }
        return missing;
    }, values);
    expect(missing, 'admin fields exist').toEqual([]);
    const saved = page.waitForResponse((r) => r.url().includes('/api/admin.php') && r.request().method() === 'POST');
    // The panel reloads itself after the save (admin/buttons.js); wait for it, so a following
    // goto is not interrupted by that reload (T-8d-a, 2026-12-14).
    const reloaded = page.waitForEvent('framenavigated', { predicate: (f) => f === page.mainFrame(), timeout: 15_000 });
    await page.locator('#save-admin-btn').click();
    const res = await saved;
    const body = await res.json().catch(() => ({}));
    expect(body.status ?? 'success', JSON.stringify(body)).toBe('success');
    await reloaded;
    await page.waitForLoadState('load');
}

/** The admin panel's reset button with the given checkboxes (others off). */
export async function adminReset(page: Page, opts: { remove_print_db: boolean }) {
    await page.goto('/admin/');
    await expect(page.locator('#reset-btn')).toBeAttached();
    await page.evaluate((opts) => {
        for (const name of ['remove_media', 'remove_mail_db', 'remove_print_db', 'remove_config']) {
            const box = document.querySelector<HTMLInputElement>(`input[type="checkbox"][name="reset[${name}]"]`);
            if (box) box.checked = name === 'remove_print_db' ? opts.remove_print_db : false;
        }
    }, opts);
    page.once('dialog', (d) => d.accept());
    const done = page.waitForResponse((r) => r.url().includes('/api/admin.php') && r.request().method() === 'POST');
    await page.locator('#reset-btn').click();
    const res = await done;
    expect(res.ok()).toBe(true);
    await page.waitForLoadState();
}

/** The booth print screen (FSD §7, assets/js/booth-print.js). */
export const printScreen = (page: Page) => page.locator('#booth-print-screen');

export type ScreenEntry = { t: number; text: string; url: string };

const OBSERVER = `(() => {
    if (window.__bpObserving) return;
    window.__bpObserving = true;
    const start = () => {
        let last = null;
        const snap = () => {
            const el = document.getElementById('booth-print-screen');
            const t = el && !el.hidden ? el.querySelector('[data-bp="text"]').textContent : '';
            if (t !== last) { last = t; window.__bpRecord(Date.now(), t, location.href); }
        };
        new MutationObserver(snap).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true });
        snap();
    };
    if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
})()`;

/**
 * Record every text the print screen shows ('' = closed), with the browser
 * time it appeared (ms epoch; the stack's containers share the host clock with
 * booth-printd). The log lives in the test, so it survives page loads.
 */
export async function recordPrintScreen(page: Page): Promise<ScreenEntry[]> {
    const log: ScreenEntry[] = [];
    await page.exposeFunction('__bpRecord', (t: number, text: string, url: string) => {
        log.push({ t, text, url });
    });
    await page.addInitScript(OBSERVER);
    await page.evaluate(OBSERVER);
    return log;
}

export const LOGIN = { username: 'operator', password: 'test-only-password' };

/** Upstream's login form (username/password). */
export async function login(page: Page) {
    await page.goto('/login/');
    await page.locator('input[name="username"]').fill(LOGIN.username);
    await page.locator('input[name="password"]').fill(LOGIN.password);
    await page.locator('[type="submit"], button[name="submit"]').first().click();
    await page.waitForLoadState('load');
}

/** Upstream's admin login on for one test, and off again afterwards (the test stack runs without it). */
export async function withLogin<T>(admin: Page, fn: () => Promise<T>): Promise<T> {
    await adminSet(admin, { 'login[enabled]': true, 'login[username]': LOGIN.username, 'login[password]': LOGIN.password });
    try {
        return await fn();
    } finally {
        // The admin page needs the login now, unless its session is still valid.
        await admin.goto('/login/');
        if (await admin.locator('input[name="username"]').count()) {
            await login(admin);
        }
        await adminSet(admin, { 'login[enabled]': false });
    }
}

/** Set print.max_multi for one test, and back to 1 afterwards (other tests expect no copies dialog). */
export async function withMaxMulti<T>(admin: Page, n: number, fn: () => Promise<T>): Promise<T> {
    await adminSet(admin, { 'print[max_multi]': n });
    try {
        return await fn();
    } finally {
        await adminSet(admin, { 'print[max_multi]': 1 });
    }
}
