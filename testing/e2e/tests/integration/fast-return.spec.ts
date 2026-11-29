// The FAST_RETURN startup check (NFR-13.4, FR-12b.19) against booth-printd and
// the deployed CUPS configuration (cups-files.conf, read from the cups
// service's copy on the shared volume). Test IDs are the test plan's.
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint } from '../../lib/booth-print';
import { bp, openPrinterPage } from '../../lib/printer-page';

const T_UI = 2_000;
const WARNING = 'Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt';
const checks = async () => (await boothPrint.log()).filter((e) => e.event === 'fast-return-check');

test('T-13-d, T-12b-ap `SetEnv FAST_RETURN 0` removed · restart booth-printd → warning logged and shown on the printer status page; restored, restart → no warning (NFR-13.4, FR-12b.19)', async ({ operator }) => {
    test.setTimeout(120_000);
    // The deployed configuration sets it (NFR-13.2): no warning.
    expect((await boothPrint.state()).service.fast_return).toBe('ok');
    await openPrinterPage(operator);
    await expect(bp(operator, 'fast-return')).toBeHidden();

    expect((await sim.setFastReturn(null)).ok).toBe(true);
    const s = await boothPrint.restart();
    expect(s.service.fast_return).toBe('missing');
    const missing = (await checks()).at(-1);
    expect(missing, 'checked at the start').toMatchObject({ result: 'missing', level: 'warning', value: null });
    await expect(bp(operator, 'fast-return')).toHaveText(WARNING, { timeout: T_UI + 1_000 });

    expect((await sim.setFastReturn(0)).ok).toBe(true);
    const r = await boothPrint.restart();
    expect(r.service.fast_return).toBe('ok');
    const ok = (await checks()).at(-1);
    expect(ok).toMatchObject({ result: 'ok', value: '0' });
    expect(ok!.level, 'no warning').toBeUndefined();
    await expect(bp(operator, 'fast-return')).toBeHidden({ timeout: T_UI + 1_000 });
});
