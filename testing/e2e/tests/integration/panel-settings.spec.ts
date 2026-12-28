// Settings of the operator panel and the safe moment (FSD §12c, FR-12c.8–12c.15). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { adminSet, openBooth, printFromResult, resultPhoto, stage, takePhoto } from '../../lib/booth';
import { bp, openPrinterPage, openTab } from '../../lib/printer-page';
import { mailReady, mailSink } from '../../lib/mail';
import { ACTIVE, HELD, START, T_KIOSK_GONE, T_UI, answerAsk, firstCountdown, note, serverSettings, setting, step, stepValue, testOp, toggle, watch } from '../../lib/panel';

/** The buzzer's key in these tests: T. */
const KEY = 84;
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const kiosk = (page: Page) => bp(page, 'kiosk');
const newPhoto = (booth: Page) => stage(booth, 'result').locator('[data-command="picturebtn"], .newpic').first();
/** Opens the gallery from the start screen. */
async function openGallery(booth: Page) {
    await stage(booth, 'start').locator('.gallery-button').first().click();
    await expect(booth.locator('.gallery--open')).toBeVisible();
}
const POLL = 1_000; // one poll of the booth and one of the panel on top of T_ui

let before: Record<string, unknown>;
test.beforeEach(async () => {
    before = await serverSettings();
    await testOp('panel-config', {}, START);
});
test.afterEach(async () => {
    // The booth's own switches are not in the configuration.
    await testOp('panel-config', {}, Object.fromEntries(Object.entries(before).filter(([key, value]) => key !== 'print.allowed' && !key.startsWith('booth.') && value !== null)));
});

test('T-12c-g start screen idle · every setting changed → stored, in effect on the kiosk, shown on a second panel (FR-12c.8)', async ({ booth, operator, operator2 }) => {
    test.setTimeout(180_000);
    await openPrinterPage(operator, 'aufnahme');
    await openPrinterPage(operator2, 'aufnahme');
    await openBooth(booth);
    const tabs = { drucker: 'print', aufnahme: 'picture', teilen: 'qr' } as const;
    for (const tab of Object.keys(tabs) as (keyof typeof tabs)[]) {
        await openTab(operator, tab);
        const keys = await operator.locator(`section[data-tab="${tab}"] [data-setting]`).evaluateAll((rows) => rows.map((r) => (r as HTMLElement).dataset.setting!));
        expect(keys.length, tab).toBeGreaterThan(2);
        for (const key of keys) {
            if (key === 'print.allowed') continue; // at once, T-12c-l
            const old = START[key];
            const want = typeof old === 'number' ? (key === 'picture.time_to_live' ? old - 2 : old + 2) : !old;
            if (typeof want === 'number') await step(operator, key, want);
            else {
                await toggle(operator, key).click();
                if (key === 'button.force_buzzer') await answerAsk(operator, 'Auslöse-Taste(n) verstecken: an?', true);
            }
            const [section, name] = key.split('.');
            await expect.poll(() => booth.evaluate(`typeof config === 'undefined' ? null : config[${JSON.stringify(section)}][${JSON.stringify(name)}]`).catch(() => null), {
                message: key + ' on the kiosk', timeout: 15_000,
            }).toBe(want);
            expect((await serverSettings())[key], key + ' stored').toBe(want);
            await expect(note(operator, key)).toHaveText(ACTIVE, { timeout: T_UI + POLL });
            if (typeof want === 'number') await expect(stepValue(operator2, key)).toHaveText(new RegExp('^' + want), { timeout: T_UI });
            else await expect(toggle(operator2, key)).toHaveAttribute('aria-checked', String(want), { timeout: T_UI });
            // Photo and collage are never off together here (that asks first, T-12c-n).
            if (key === 'picture.enabled') await toggle(operator, key).click();
        }
    }
});

for (const how of ['screen', 'key'] as const) {
    test(`${how === 'screen' ? 'T-12c-h, T-12c-k' : 'T-12c-h'} result screen left open · countdown 5 → 8, "new photo" once by ${how} → one press: countdown from 8 within T_apply, one photo; "Wartet", then "Aktiv seit" (FR-12c.9, 12c.10, 12c.12)`, async ({ booth, operator, admin }) => {
        test.setTimeout(120_000);
        if (how === 'key') await adminSet(admin, { 'picture[key]': KEY });
        await openPrinterPage(operator, 'aufnahme');
        await openBooth(booth);
        await takePhoto(booth);
        await step(operator, 'picture.cntdwn_time', 8);
        await expect(note(operator, 'picture.cntdwn_time')).toHaveText(HELD, { timeout: T_UI });
        await sleep(3_000);
        await expect(note(operator, 'picture.cntdwn_time'), 'not active before it is').toHaveText(HELD);
        expect((await serverSettings())['picture.cntdwn_time'], 'server keeps the old value').toBe(5);
        expect(await booth.evaluate('config.picture.cntdwn_time'), 'kiosk keeps the old value').toBe(5);
        const seen = watch(booth);
        if (how === 'screen') await newPhoto(booth).click();
        else await booth.keyboard.press('t');
        expect(await firstCountdown(booth)).toBe(8);
        await expect(note(operator, 'picture.cntdwn_time')).toHaveText(ACTIVE, { timeout: T_UI + POLL });
        await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: 60_000 });
        await sleep(1_000);
        expect(seen, 'one page load, one photo').toMatchObject({ loads: 1, captures: 1 });
        if (how === 'key') await adminSet(admin, { 'picture[key]': '' });
    });
}

test('T-12c-i the same with "new collage" → the collage starts by itself with the new values (FR-12c.10)', async ({ booth, operator }) => {
    await openPrinterPage(operator, 'aufnahme');
    await openBooth(booth);
    await takePhoto(booth);
    await toggle(operator, 'picture.take_frame').click();
    await expect(note(operator, 'picture.take_frame')).toHaveText(HELD, { timeout: T_UI });
    // A press before the kiosk's next poll (500 ms) starts with the old values; the change then waits on.
    await expect.poll(() => booth.evaluate('boothKiosk.held'), { timeout: T_UI }).toBe(true);
    await stage(booth, 'result').locator('.newcollage').first().click();
    const layout = booth.locator('.collageSelector__option').first();
    if (await layout.isVisible()) await layout.click();
    await firstCountdown(booth);
    expect(await booth.evaluate('photoBooth.photoStyle')).toBe('collage');
    expect(await booth.evaluate('config.picture.take_frame')).toBe(true);
});

test('T-12c-j a change during countdown, processing, a collage after shot 1, mail dialog with typed text, QR window, gallery and print screen → nothing reloads, old value on both sides; applied at the next safe moment (FR-12c.11)', async ({ booth, operator, admin }) => {
    test.setTimeout(240_000);
    await adminSet(admin, { 'qr[show_button]': true });
    await sim.scenario('normal');
    await openPrinterPage(operator, 'aufnahme');
    await openBooth(booth);
    const seen = watch(booth);
    let value = 5;
    const held = async (what: string, wait = 1_500) => {
        const next = value === 5 ? 6 : 5;
        const load = seen.loads;
        await step(operator, 'picture.cntdwn_time', next);
        await expect(note(operator, 'picture.cntdwn_time'), what).toHaveText(HELD, { timeout: T_UI });
        await sleep(wait);
        expect(seen.loads, what + ': no page load').toBe(load);
        expect((await serverSettings())['picture.cntdwn_time'], what + ': server').toBe(value);
        expect(await booth.evaluate('config.picture.cntdwn_time'), what + ': kiosk').toBe(value);
        // Taken back, so the next part starts with nothing held.
        await step(operator, 'picture.cntdwn_time', value);
        await expect(note(operator, 'picture.cntdwn_time')).toBeHidden({ timeout: T_UI });
    };
    await booth.locator('[data-command="takePic"]').first().click();
    await firstCountdown(booth);
    await held('countdown');
    // Processing takes long enough to change a setting in it.
    await booth.route('**/api/applyEffects.php*', async (route) => {
        await sleep(6_000);
        await route.continue();
    });
    await expect(kiosk(operator)).toHaveText('Booth zeigt: Foto wird verarbeitet', { timeout: 30_000 });
    await held('processing');
    await expect(stage(booth, 'loader'), 'still processing').toHaveClass(/stage--active/);
    await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: 60_000 });
    await booth.unroute('**/api/applyEffects.php*');
    await held('result');
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await held('QR window');
    await booth.evaluate('photoboothTools.modal.close()');
    await stage(booth, 'result').locator('[data-command="mailbtn"]').click();
    await booth.locator('#send-mail-recipient').fill('halb@getippt');
    await held('mail dialog');
    await expect(booth.locator('#send-mail-recipient')).toHaveValue('halb@getippt');
    await booth.evaluate('photoboothTools.modal.close()');
    await sim.scenarioText('id: slow\nprinter: {tray: ok, ink: ok}\nclock: {scale: 0.4}\n');
    await boothPrint.timeScale(0.4);
    await printFromResult(booth);
    await held('print screen');
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 90_000 });
    await openGallery(booth);
    await held('gallery');
    await booth.evaluate('photoBooth.closeGallery()');
    // Collage: after shot 1 the booth waits for the next press.
    await booth.locator('[data-command="takeCollage"], .takeCollage').first().click();
    const layout = booth.locator('.collageSelector__option').first();
    if (await layout.isVisible()) await layout.click();
    const next = booth.locator('#btnCollageNext');
    await expect(next.or(booth.locator('.stage[data-stage="loader"] .stage-message p')).first()).toBeVisible({ timeout: 40_000 });
    if (await next.isVisible()) {
        await held('collage after shot 1');
        await step(operator, 'picture.cntdwn_time', 7);
        await expect(note(operator, 'picture.cntdwn_time')).toHaveText(HELD, { timeout: T_UI });
        const load = seen.loads;
        await next.click();
        await firstCountdown(booth);
        expect(seen.loads, 'the next shot is no safe moment').toBe(load);
        expect(await booth.evaluate('photoBooth.nextCollageNumber')).toBe(1);
    } else {
        await step(operator, 'picture.cntdwn_time', 7);
        await expect(note(operator, 'picture.cntdwn_time')).toHaveText(HELD, { timeout: T_UI });
    }
    await booth.goto('/');
    await expect(note(operator, 'picture.cntdwn_time')).toHaveText(ACTIVE, { timeout: 10_000 });
    expect((await serverSettings())['picture.cntdwn_time']).toBe(7);
});

test('T-12c-l a print running, then the result open · "Drucken erlauben" off, "E-Mail aktivieren" off → the running print finishes, buttons gone within T_ui, requests of an old page refused (FR-12c.13)', async ({ booth, operator, stale, admin }) => {
    test.setTimeout(180_000);
    await mailReady(admin);
    await sim.scenario('normal');
    await openPrinterPage(operator, 'drucker');
    await openBooth(booth);
    await takePhoto(booth);
    await printFromResult(booth);
    await boothPrint.waitFor((s) => /^(SENT|FEEDING|LAYER)/.test(copyOf(s)?.stage ?? ''), 'printing');
    await toggle(operator, 'print.allowed').click();
    await expect(toggle(operator, 'print.allowed')).toHaveAttribute('aria-checked', 'false', { timeout: T_UI });
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'the running print finishes');
    await boothPrint.screenClosed();
    expect((await sim.state()).outputs).toHaveLength(1);

    await openBooth(stale);
    await takePhoto(stale);
    const photo = await resultPhoto(stale);
    const button = (name: string) => stage(stale, 'result').locator(`[data-command="${name}"]`);
    await expect(button('printbtn')).toBeHidden();
    await toggle(operator, 'print.allowed').click();
    await expect(button('printbtn')).toBeVisible({ timeout: T_UI + POLL });
    await toggle(operator, 'print.allowed').click();
    await expect(button('printbtn')).toBeHidden({ timeout: T_UI });
    const refused = (await stale.evaluate(
        `fetch('/api/print.php?' + new URLSearchParams({ filename: ${JSON.stringify(photo)}, copies: '1', [csrf.key]: csrf.token })).then((r) => r.json())`,
    )) as { status: string; error: string };
    expect(refused).toMatchObject({ status: 'error', error: 'Drucken ist gerade nicht möglich' });
    await sleep(1_000);
    expect((await sim.state()).outputs, 'no new print').toHaveLength(1);
    expect((await boothPrint.state()).busy).toBe(false);
    await toggle(operator, 'print.allowed').click();
    await expect(button('printbtn')).toBeVisible({ timeout: T_UI + POLL });

    await openTab(operator, 'teilen');
    await stage(stale, 'result').locator('[data-command="mailbtn"]').click();
    await stale.locator('#send-mail-recipient').fill('guest@mail-sink.test');
    await toggle(operator, 'mail.enabled').click();
    await expect(toggle(operator, 'mail.enabled')).toHaveAttribute('aria-checked', 'false', { timeout: T_UI });
    await expect(note(operator, 'mail.enabled')).toHaveText(ACTIVE);
    await stale.locator('#send-mail-submit').click();
    await expect(stale.locator('#send-mail-message')).toHaveText('E-Mail ist gerade nicht möglich', { timeout: 5_000 });
    await stale.evaluate('photoboothTools.modal.close()');
    await expect(stage(stale, 'result').locator('[data-command="mailbtn"]')).toBeHidden({ timeout: T_UI });
    expect(await mailSink.messages()).toEqual([]);
});

test('T-12c-m kiosk closed, a change held · "Trotzdem anwenden" cancelled, then confirmed → nothing on cancel, in effect after confirming (FR-12c.14)', async ({ booth, operator }) => {
    test.setTimeout(90_000);
    await openPrinterPage(operator, 'aufnahme');
    await openBooth(booth);
    await takePhoto(booth);
    await step(operator, 'picture.cntdwn_time', 3);
    await expect(note(operator, 'picture.cntdwn_time')).toHaveText(HELD, { timeout: T_UI });
    await expect(bp(operator, 'apply')).toBeHidden();
    await booth.goto('about:blank');
    await expect(bp(operator, 'apply')).toBeVisible({ timeout: T_KIOSK_GONE + T_UI });
    await bp(operator, 'apply').click();
    await answerAsk(operator, 'Änderungen trotzdem anwenden?', false);
    await sleep(1_000);
    expect((await serverSettings())['picture.cntdwn_time']).toBe(5);
    await bp(operator, 'apply').click();
    await answerAsk(operator, 'Änderungen trotzdem anwenden?', true);
    await expect(note(operator, 'picture.cntdwn_time')).toHaveText(ACTIVE, { timeout: T_UI });
    expect((await serverSettings())['picture.cntdwn_time']).toBe(3);
    await expect(bp(operator, 'apply')).toBeHidden();
});

test('T-12c-n collage off · photo off, cancelled; trigger buttons hidden, confirmed → the question names the effect; unchanged after cancel (FR-12c.15)', async ({ booth, operator }) => {
    await openPrinterPage(operator, 'aufnahme');
    await openBooth(booth);
    await toggle(operator, 'collage.enabled').click();
    await expect(note(operator, 'collage.enabled')).toHaveText(ACTIVE, { timeout: 10_000 });
    await toggle(operator, 'picture.enabled').click();
    await expect(bp(operator, 'ask-text')).toHaveText('Gäste können dann kein Foto und keine Collage mehr starten.');
    await answerAsk(operator, 'Fotoaufnahme erlauben: aus?', false);
    await sleep(1_500);
    await expect(toggle(operator, 'picture.enabled')).toHaveAttribute('aria-checked', 'true');
    expect((await serverSettings())['picture.enabled']).toBe(true);
    await toggle(operator, 'button.force_buzzer').click();
    await expect(bp(operator, 'ask-text')).toHaveText(/^Gäste sehen dann keine Auslöse-Taste mehr\./);
    expect((await serverSettings())['button.force_buzzer'], 'not on the tap').toBe(false);
    await answerAsk(operator, 'Auslöse-Taste(n) verstecken: an?', true);
    await expect.poll(async () => (await serverSettings())['button.force_buzzer'], { timeout: 10_000 }).toBe(true);
});
