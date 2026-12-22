// Alarm sound and push messages, once per problem (FSD §12c, FR-12c.26, FR-12c.27). Test IDs are the test plan's.
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint } from '../../lib/booth-print';
import { openBooth, printFromResult, resultPhoto, takePhoto } from '../../lib/booth';
import { bp, openPrinterPage, openTab, setAutoResume, setSupplies } from '../../lib/printer-page';
import { T_KIOSK_GONE, T_UI, testOp, toggle, usb } from '../../lib/panel';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
/** What booth-alarm on the laptop reads: the number of alarms so far, or "off". */
const sound = async () => (await fetch(BASE + '/api/booth/alarm.php')).text();
const messages = async () => (await testOp('push')).messages as { title: string; body: string }[];
const bodies = async () => (await messages()).map((m) => m.body);

test.beforeEach(async () => {
    await testOp('push', { on: '1' });
});
test.afterEach(async () => {
    await testOp('push', { on: '0' });
    await testOp('mode', { m: 'none' });
    await testOp('power', { clear: '1' });
});

test('T-12c-z each problem caused and left longer than T_alarm_forget · error, low paper, power cut, camera, kiosk → one message and one sound per problem, none repeated; switches off → none (FR-12c.26)', async ({ booth, operator }) => {
    test.setTimeout(240_000);
    await usb(true, true);
    await testOp('power', { mains: '1', charge: '90' });
    await testOp('mode', { m: 'event' });
    await setSupplies(operator, 12, 31);
    await openTab(operator, 'system');
    await expect(bp(operator, 'push-note')).toBeHidden({ timeout: 10_000 });
    await openBooth(booth);
    await sleep(4_000);
    expect(await bodies(), 'nothing wrong yet').toEqual([]);
    const start = Number(await sound());
    const expected: string[] = [];
    const cause = async (text: string | RegExp, how: () => Promise<unknown>, timeout = 20_000) => {
        await how();
        await expect.poll(async () => (await bodies()).length, { message: String(text), timeout }).toBe(expected.length + 1);
        const last = (await bodies()).at(-1)!;
        expect(last).toMatch(text);
        expected.push(last);
        expect(Number(await sound()), 'one sound each').toBe(start + expected.length);
    };
    await cause(/^Papier fast leer – noch 2 Blatt$/, () => operator.evaluate(`boothPrinter.post('supplies.php', { kind: 'paper', value: 2 })`));
    await cause(/^Kamera nicht verbunden$/, () => usb(true, false));
    await cause(/^Stromausfall$/, () => testOp('power', { mains: '0', charge: '80' }));
    await cause(/^Booth-Bildschirm antwortet nicht$/, () => booth.goto('about:blank'), T_KIOSK_GONE + 10_000);
    // Left as they are: nothing is told twice, longer than a problem is remembered (30 s).
    await sleep(40_000);
    expect(await bodies()).toEqual(expected);
    expect((await messages()).every((m) => m.title === 'Fotobox')).toBe(true);
    expect(Number(await sound())).toBe(start + expected.length);

    for (const key of ['booth.push', 'booth.alarm_sound']) {
        await toggle(operator, key).click();
        await expect(toggle(operator, key)).toHaveAttribute('aria-checked', 'false', { timeout: T_UI });
    }
    expect(await sound()).toBe('off');
    await operator.evaluate(`boothPrinter.post('supplies.php', { kind: 'prints', value: 1 })`);
    await expect(bp(operator, 'log')).toContainText('Alarm: Farbkassette fast leer – noch 1 Druck', { timeout: 10_000 });
    await sleep(2_000);
    expect(await bodies(), 'no message while off').toEqual(expected);
});

test('T-12c-aa push on · printer error during a guest\'s print → the message names the problem only, no photo or other guest data (FR-12c.27)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await setSupplies(operator, 12, 31);
    await setAutoResume(operator, false);
    await sim.scenario('empty-tray');
    await openBooth(booth);
    await takePhoto(booth);
    const photo = (await resultPhoto(booth)).replace(/\.\w+$/, '');
    await printFromResult(booth);
    await boothPrint.waitFor((s) => s.request?.copies.at(-1)?.stage === 'ERROR', 'ERROR');
    await expect.poll(async () => (await bodies()).length, { timeout: 10_000 }).toBe(1);
    expect(await messages()).toEqual([{ title: 'Fotobox', body: 'Papiereinzug gestört' }]);
    expect(JSON.stringify(await messages())).not.toContain(photo);
    await sleep(5_000);
    expect(await bodies(), 'once').toHaveLength(1);
    await openPrinterPage(operator, 'system');
    await expect(bp(operator, 'log')).toContainText('Alarm: Papiereinzug gestört (Push gesendet)');
});
