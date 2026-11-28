// Print image preparation (FSD §8b) against booth-printd, real CUPS filters
// with the deployed selphy PPD and the simulated SELPHY. Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState, type LogEntry } from '../../lib/booth-print';
import { openBooth, printFromResult, takePhoto } from '../../lib/booth';

const PAGE = [1248, 1871];
const T_PREPARE = 10_000;
const UPSTREAM = ['-o', 'landscape', '-o', 'fit-to-page'];
const PREPARED = ['-o', 'ppi=300'];
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
/** lp's ['-o', 'a', '-o', 'b'] → cupsfilter's option values ['a', 'b']. */
const optionValues = (lp: string[]) => lp.filter((_, i) => i % 2 === 1);
const warnings = (log: LogEntry[]) => log.filter((e) => e.level === 'warning');

async function printAndWaitDone(booth: Page): Promise<BoothState> {
    await openBooth(booth);
    await takePhoto(booth);
    const answer = await printFromResult(booth);
    expect(answer.body.status).toBe('ok');
    return boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'copy DONE', 90_000);
}

test('T-8b-a 4509 × 3052 booth JPEG · prepare, then cupsfilter with the selphy PPD and the booth\'s lp options → raster 1248 × 1871, max difference 0 (FR-8b.1)', async () => {
    const jpeg = await sim.photo(4509, 3052);
    const prepared = await boothPrint.prepare(jpeg);
    expect(prepared.options, 'the booth\'s job options for a prepared image').toEqual(PREPARED);
    expect(prepared.report.out).toEqual(PAGE);
    const r = await sim.cupsfilter(prepared.png, optionValues(prepared.options));
    expect(r.exit, r.stderr).toBe(0);
    expect(r.pages).toBe(1);
    expect(r.image).toEqual(PAGE);
    expect([r.raster?.width, r.raster?.height], 'raster size').toEqual(PAGE);
    expect(r.raster?.dpi).toEqual([300, 300]);
    expect(r.max_diff, 'raster pixels equal the prepared image (color space ' + r.raster?.color_space + ')').toBe(0);
});

test('T-8b-a a booth print · the copy is sent as the prepared image; its raster equals it, printed once (FR-8b.1)', async ({ booth }) => {
    await sim.scenario('normal');
    await printAndWaitDone(booth);
    const log = await boothPrint.log();
    const sent = log.filter((e) => e.event === 'print-image');
    expect(sent, 'one prepared copy').toHaveLength(1);
    expect(sent[0].options).toEqual(PREPARED);
    expect(warnings(log)).toEqual([]);
    const png = await boothPrint.printImage();
    const r = await sim.cupsfilter(png, optionValues(PREPARED));
    expect(r.exit, r.stderr).toBe(0);
    expect([r.raster?.width, r.raster?.height]).toEqual(PAGE);
    expect(r.max_diff).toBe(0);
    const s = await sim.state();
    expect(s.received, 'sent once').toHaveLength(1);
    expect(s.outputs, 'printed once').toHaveLength(1);
});

test('T-8b-c, T-8b-d unreadable print image · print → sent once by the upstream path, printed; one warning "unreadable" (FR-8b.4, FR-8b.5)', async ({ booth }) => {
    await sim.scenario('normal');
    await boothPrint.imageUnreadable();
    await printAndWaitDone(booth);
    const log = await boothPrint.log();
    const w = warnings(log);
    expect(w, 'one warning').toHaveLength(1);
    expect(w[0]).toMatchObject({ event: 'print-image-fallback', cause: 'unreadable', copy: 1, options: UPSTREAM });
    expect(String(w[0].detail)).not.toBe('');
    expect(log.filter((e) => e.event === 'print-image'), 'not also sent prepared').toHaveLength(0);
    const s = await sim.state();
    expect(s.received, 'sent once').toHaveLength(1);
    expect(s.outputs, 'printed once').toHaveLength(1);
});

test('T-8b-c, T-8b-d preparation stopped after T_prepare · print → sent once by the upstream path, printed; one warning "timeout" (FR-8b.4, FR-8b.5)', async ({ booth }) => {
    test.setTimeout(150_000);
    await sim.scenario('normal');
    await boothPrint.imageDelay(T_PREPARE / 1000 + 5);
    await printAndWaitDone(booth);
    const log = await boothPrint.log();
    const start = log.find((e) => e.event === 'print-image-start');
    const w = warnings(log);
    expect(w, 'one warning').toHaveLength(1);
    expect(w[0]).toMatchObject({ event: 'print-image-fallback', cause: 'timeout', copy: 1, options: UPSTREAM });
    const waited = (w[0].t - (start?.t ?? 0)) * 1000;
    expect(waited, 'stopped T_prepare after it started').toBeGreaterThanOrEqual(T_PREPARE);
    expect(waited).toBeLessThan(T_PREPARE + 1_500);
    const s = await sim.state();
    expect(s.received, 'sent once').toHaveLength(1);
    expect(s.outputs, 'printed once').toHaveLength(1);
});
