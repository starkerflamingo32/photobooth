// Standalone mode end to end: no phone, the photo comes out once (FSD §12d). Test IDs are the test plan's.
import { test, expect, snap } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint } from '../../lib/booth-print';
import { openBooth, printFromResult, stage, takePhoto } from '../../lib/booth';
import { openPrinterPage, setAutoResume } from '../../lib/printer-page';
import { bs, decide, enterPin, openStaff, personal, staff, standaloneOn } from '../../lib/staff';

for (const decision of ['foto-da', 'foto-fehlt'] as const) {
    test(`T-12d-d phone off, empty tray · PIN, "Papier nachgefüllt", ${decision} → count set, exactly one photo, guest screens again (FR-12d.5)`, async ({ booth, operator, admin }) => {
        test.setTimeout(180_000);
        await standaloneOn(admin, operator);
        await openPrinterPage(operator);
        await setAutoResume(operator, false);
        await operator.goto('about:blank'); // no phone from here on
        await sim.scenario('empty-tray');
        await openBooth(booth);
        await takePhoto(booth);
        await printFromResult(booth);
        await boothPrint.waitFor((s) => s.request?.copies.at(-1)?.stage === 'ERROR', 'ERROR');
        await expect(personal(booth)).toBeVisible({ timeout: 5_000 });
        await snap(booth, `standalone-${decision}-1-button.png`);
        await personal(booth).click();
        await enterPin(booth, '12');
        await snap(booth, `standalone-${decision}-2-pad.png`);
        await bs(booth, 'cancel').click();
        await openStaff(booth);
        await snap(booth, `standalone-${decision}-3-view.png`);
        await bs(booth, 'paper').click();
        await expect(bs(booth, 'value')).toHaveText('18');
        await bs(booth, 'minus').click();
        await bs(booth, 'save').click();
        await boothPrint.waitFor((s) => s.supplies.paper === 17, 'count set');
        if (decision === 'foto-da') {
            // The printer prints the held photo once paper is in; staff sees it come out.
            await sim.action('refill_paper');
            await expect.poll(async () => (await sim.state()).outputs.length, { timeout: 60_000 }).toBe(1);
        } else {
            // The printer lost it (switched off and on), then paper goes in.
            await sim.action('power_cycle');
            await sim.action('refill_paper');
        }
        await decide(booth, decision);
        await expect(staff(booth)).toBeHidden({ timeout: 5_000 });
        await expect(stage(booth, 'start').or(stage(booth, 'result')).and(booth.locator('.stage--active'))).toBeVisible({ timeout: 90_000 });
        await expect(booth.locator('#booth-print-screen')).toBeHidden({ timeout: 60_000 });
        expect((await sim.state()).outputs, 'exactly one photo').toHaveLength(1);
        expect((await sim.state()).duplicates).toEqual([]);
    });
}
