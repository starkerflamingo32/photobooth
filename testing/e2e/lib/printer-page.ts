// The printer status page (FSD §12b, printer/index.php) as an operator uses it.
import { expect, type Page } from '@playwright/test';

export const bp = (page: Page, name: string) => page.locator(`[data-bp="${name}"]`);
export const choice = (page: Page, decision: 'foto-da' | 'foto-fehlt' | 'behoben') => page.locator(`[data-choice="${decision}"]`);

/** Open the printer status page directly (login is off in the test stack unless a test turns it on). */
export async function openPrinterPage(page: Page) {
    await page.goto('/printer/');
    await expect(bp(page, 'stage')).not.toHaveText('…');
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

/** POST a decision the way the page does, without the confirmation UI. */
export async function postDecision(page: Page, body: Record<string, unknown>, withCsrf = true) {
    return (await page.evaluate(`(async () => {
        const body = ${JSON.stringify(body)};
        ${withCsrf ? "body.csrf = (typeof boothPrinterConfig !== 'undefined' ? boothPrinterConfig.csrf : csrf.token);" : ''}
        const r = await fetch('/api/booth/decide.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return { status: r.status, body: await r.json() };
    })()`)) as { status: number; body: Record<string, unknown> };
}
