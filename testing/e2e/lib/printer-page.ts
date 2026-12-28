// The printer status page (FSD §12b, printer/index.php) as an operator uses it.
import { adminSet } from './booth';
import { expect, type Page } from '@playwright/test';

export const bp = (page: Page, name: string) => page.locator(`[data-bp="${name}"]`);
export const choice = (page: Page, decision: 'foto-da' | 'foto-fehlt' | 'behoben') => page.locator(`[data-choice="${decision}"]`);

export type Tab = 'uebersicht' | 'drucker' | 'aufnahme' | 'teilen' | 'system';

/** Tap a tab of Quick Settings (FR-12c.2); opens the page first when another one is shown. */
export async function openTab(page: Page, tab: Tab) {
    if (!/\/quick-settings\//.test(page.url())) {
        await page.goto('/quick-settings/');
        await expect(bp(page, 'stage')).not.toHaveText('…');
    }
    await page.locator(`[data-tab-link="${tab}"]`).click();
    await expect(page.locator(`[data-tab-link="${tab}"]`)).toHaveAttribute('aria-current', 'page');
}

/**
 * Open the printer status page (§12b), or Quick Settings (§12c) when a tab is given
 * (login is off in the test stack unless a test turns it on). Always a fresh page load.
 */
export async function openPrinterPage(page: Page, tab?: Tab) {
    await page.goto(tab ? '/quick-settings/' : '/printer/');
    await expect(bp(page, 'stage')).not.toHaveText('…');
    if (tab) await openTab(page, tab);
}

/** Open the printer page's section "Einstellungen" (FR-12b.44). */
export async function openSettings(page: Page) {
    await bp(page, 'settings-toggle').click();
    await expect(bp(page, 'settings')).toBeVisible();
}

/**
 * Set the auto-resume switch through the page's own endpoint (as the switch
 * does), so a test can make the operator decide. Needs the page open.
 */
export async function setAutoResume(page: Page, on: boolean) {
    const r = (await page.evaluate(`(async () => {
        const r = await fetch(boothPrinterConfig.api + '/auto-resume.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ on: ${on}, csrf: boothPrinterConfig.csrf, browser: 'test-setup' }),
        });
        return r.json();
    })()`)) as { ok: boolean; auto_resume: boolean };
    expect(r.ok, 'auto-resume switch set').toBe(true);
    await expect(bp(page, 'auto-resume')).toHaveText('Automatisch fortsetzen: ' + (on ? 'an' : 'aus'));
}

/** POST a queue release the way the page does, without the confirmation UI (FR-6.18). Needs the page open. */
export async function postRelease(page: Page) {
    return (await page.evaluate(`(async () => {
        const r = await fetch(boothPrinterConfig.api + '/release-queue.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ csrf: boothPrinterConfig.csrf, browser: 'test' }),
        });
        return { status: r.status, body: await r.json() };
    })()`)) as { status: number; body: { ok: boolean; cancelled?: number[]; error?: string } };
}

/** POST a decision the way the page does, without the confirmation UI. */
export async function postDecision(page: Page, body: Record<string, unknown>, withCsrf = true) {
    return (await page.evaluate(`(async () => {
        const body = ${JSON.stringify(body)};
        ${withCsrf ? "body.csrf = (typeof boothPrinterConfig !== 'undefined' ? boothPrinterConfig.csrf : csrf.token);" : ''}
        const r = await fetch('/api/booth/decide.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return { status: r.status, body: await r.json() };
    })()`)) as { status: number; body: Record<string, unknown> };
}

/** Set a supply count through the page's own endpoint (FR-8.3, FR-8.11). Needs the page open. */
export async function postSupply(page: Page, kind: 'paper' | 'prints', value: number) {
    const r = (await page.evaluate(`(async () => {
        const r = await fetch(boothPrinterConfig.api + '/supplies.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ kind: ${JSON.stringify(kind)}, value: ${value}, csrf: boothPrinterConfig.csrf, browser: 'test-setup' }),
        });
        return r.json();
    })()`)) as { ok: boolean };
    expect(r.ok, `supply ${kind} set to ${value}`).toBe(true);
}

/** Set both counts before a test (FR-8.3, FR-8.11), through the page. */
export async function setSupplies(page: Page, paper: number, prints: number) {
    await openPrinterPage(page);
    await postSupply(page, 'paper', paper);
    await postSupply(page, 'prints', prints);
    await expect(bp(page, 'paper')).toHaveText(`Papier: ${paper} Blatt`);
}

/** Enter a count the way the operator does: the button, then the default or a typed number, then "Speichern". */
export async function enterSupply(page: Page, kind: 'paper' | 'prints', value?: number) {
    await page.locator(`[data-supply="${kind}"]`).click();
    if (value !== undefined) await bp(page, 'entry-value').fill(String(value));
    await bp(page, 'entry-save').click();
    await expect(bp(page, 'entry')).toBeHidden();
}

/** Set the "E-Mail bei Druckerproblemen" switch through the page's own endpoint (FR-8c.16). Needs the page open. */
export async function setMailAlerts(page: Page, on: boolean) {
    const r = (await page.evaluate(`(async () => {
        const r = await fetch(boothPrinterConfig.api + '/mail-alerts.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ on: ${on}, csrf: boothPrinterConfig.csrf, browser: 'test-setup' }),
        });
        return r.json();
    })()`)) as { ok: boolean; mail_alerts: boolean };
    expect(r.ok, 'mail switch set').toBe(true);
    await expect(bp(page, 'mail-alerts')).toHaveText('E-Mail bei Druckerproblemen: ' + (on ? 'an' : 'aus'));
}

/** Set the recipient of admin mails in the admin panel (FR-8c.35); '' = the sender address. */
export async function setMailTo(admin: Page, to: string) {
    await adminSet(admin, { 'mail[admin_to]': to });
}
