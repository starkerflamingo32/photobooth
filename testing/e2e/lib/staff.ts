// Standalone mode (FSD §12d): the booth screen's number pad and staff view.
import { expect, type Page } from '@playwright/test';
import { adminSet } from './booth';
import { openPrinterPage } from './printer-page';
import { toggle } from './panel';

export const PIN = '482915';
export const T_PIN_LOCK = 300;
export const T_STAFF_IDLE = 60;

export const personal = (booth: Page) => booth.locator('#booth-staff-open');
export const staff = (booth: Page) => booth.locator('#booth-staff');
export const bs = (booth: Page, name: string) => staff(booth).locator(`[data-bs="${name}"]`);

/** Sets the PIN in the admin panel and switches standalone mode on, on the panel. */
export async function standaloneOn(admin: Page, operator: Page) {
    await adminSet(admin, { 'login[staff_pin]': PIN });
    await openPrinterPage(operator, 'uebersicht');
    await toggle(operator, 'booth.standalone').click();
    await expect(toggle(operator, 'booth.standalone')).toHaveAttribute('aria-checked', 'true', { timeout: 2_000 });
}

export async function enterPin(booth: Page, pin: string) {
    for (const d of pin) await bs(booth, 'digit-' + d).click();
}

/** "Personal", the PIN, the staff view. */
export async function openStaff(booth: Page) {
    await personal(booth).click();
    await enterPin(booth, PIN);
    await expect(bs(booth, 'problem')).toBeVisible({ timeout: 5_000 });
}

/** A decision with its confirmation; waits through nothing the page does not ask for. */
export async function decide(booth: Page, decision: 'foto-da' | 'foto-fehlt') {
    await bs(booth, decision).click();
    await expect(bs(booth, 'question')).toBeVisible();
    await bs(booth, 'yes').click();
}
