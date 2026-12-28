// Operator panel: what it shows and what it does (FSD §12c). Test IDs are the test plan's.
import type { Page } from '@playwright/test';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';
import { boothPrint, type BoothState } from '../../lib/booth-print';
import { adminSet, openBooth, printFromResult, stage, takePhoto, withLogin, login } from '../../lib/booth';
import { bp, choice, openPrinterPage, openTab, setAutoResume, setSupplies } from '../../lib/printer-page';
import { mailReady, mailSink } from '../../lib/mail';
import { ACTIVE, HELD, START, T_APPLY, T_KIOSK_GONE, T_PRESENCE, T_UI, answerAsk, note, panelState, serverSettings, setting, step, testOp, toggle, usb, watch } from '../../lib/panel';

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const copyOf = (s: BoothState) => s.request?.copies.at(-1) ?? null;
const kiosk = (page: Page) => bp(page, 'kiosk');
const newPhoto = (booth: Page) => stage(booth, 'result').locator('[data-command="picturebtn"], .newpic').first();
/** Opens the gallery from the start screen. */
async function openGallery(booth: Page) {
    await stage(booth, 'start').locator('.gallery-button').first().click();
    await expect(booth.locator('.gallery--open')).toBeVisible();
}
const pause = (booth: Page) => booth.locator('#booth-pause');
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

test('T-12c-c the panel names what the booth shows: start, countdown, result, QR window, mail dialog, print, start again, gallery (FR-12c.4)', async ({ booth, operator, admin }) => {
    test.setTimeout(150_000);
    await adminSet(admin, { 'qr[show_button]': true });
    await sim.scenario('normal');
    await openPrinterPage(operator, 'uebersicht');
    await openBooth(booth);
    const shows = (text: string | RegExp) => expect(kiosk(operator)).toHaveText(text, { timeout: T_UI + POLL });
    await shows('Booth zeigt: Startseite');
    await booth.locator('[data-command="takePic"]').first().click();
    await shows('Booth zeigt: Countdown läuft');
    await expect(stage(booth, 'result')).toHaveClass(/stage--active/, { timeout: 60_000 });
    await shows('Booth zeigt: Ergebnisseite');
    await stage(booth, 'result').locator('[data-command="qrbtn"]').click();
    await shows('Booth zeigt: QR-Code');
    await booth.evaluate('photoboothTools.modal.close()');
    await stage(booth, 'result').locator('[data-command="mailbtn"]').click();
    await shows('Booth zeigt: E-Mail-Eingabe');
    await booth.evaluate('photoboothTools.modal.close()');
    await shows('Booth zeigt: Ergebnisseite');
    await printFromResult(booth);
    await expect(kiosk(operator)).toHaveText(/^Booth zeigt: .*(gesendet|eingezogen|gedruckt|aufgetragen)/, { timeout: T_UI + POLL });
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 60_000 });
    await shows('Booth zeigt: Startseite');
    await openGallery(booth);
    await shows('Booth zeigt: Galerie');
    await booth.evaluate('photoBooth.closeGallery()');
    await shows('Booth zeigt: Startseite');
});

test('T-12c-d kiosk page closed → "Booth-Bildschirm antwortet nicht" in red after T_kiosk_gone; opened again → gone (FR-12c.5)', async ({ booth, operator }) => {
    test.setTimeout(90_000);
    await usb(true, true);
    await setSupplies(operator, 12, 31);
    await openTab(operator, 'uebersicht');
    await openBooth(booth);
    await expect(kiosk(operator)).toHaveText('Booth zeigt: Startseite', { timeout: T_UI + POLL });
    await booth.goto('about:blank');
    await sleep(5_000);
    await expect(kiosk(operator), 'not before T_kiosk_gone').toHaveText('Booth zeigt: Startseite');
    await expect(kiosk(operator)).toHaveText('Booth-Bildschirm antwortet nicht', { timeout: T_KIOSK_GONE });
    await expect(bp(operator, 'overall')).toHaveAttribute('data-level', 'error');
    await openBooth(booth);
    await expect(kiosk(operator)).toHaveText('Booth zeigt: Startseite', { timeout: T_UI + POLL });
    await expect(bp(operator, 'overall-text')).not.toHaveText('Booth-Bildschirm antwortet nicht');
});

test('T-12c-f printer leaves the USB bus while idle → "Drucker aus oder nicht verbunden" within T_presence, no printer query; back → gone (FR-12c.7)', async ({ booth, operator }) => {
    await usb(true, true);
    await openPrinterPage(operator, 'uebersicht');
    await openBooth(booth);
    await expect(bp(operator, 'tile-printer')).toHaveText('bereit');
    const queries = async () => (await boothPrint.log()).filter((e) => String(e.event).startsWith('query')).length;
    const asked = await queries();
    await usb(false, true);
    await expect(bp(operator, 'overall-text')).toHaveText('Drucker aus oder nicht verbunden', { timeout: T_PRESENCE });
    await expect(bp(operator, 'tile-printer')).toHaveText('aus');
    await usb(true, true);
    await expect(bp(operator, 'tile-printer')).toHaveText('bereit', { timeout: T_PRESENCE });
    expect(await queries(), 'no printer query').toBe(asked);
});

test('T-12c-o result open · "Booth pausieren", "new photo", booth restarted, "Weiter" → the result stays, then the pause screen and no photo, still paused, start screen (FR-12c.16)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    await openPrinterPage(operator, 'uebersicht');
    await openBooth(booth);
    await takePhoto(booth);
    await bp(operator, 'pause').click();
    await expect(bp(operator, 'pause-note')).toHaveText(HELD, { timeout: T_UI });
    await sleep(1_500);
    await expect(stage(booth, 'result')).toHaveClass(/stage--active/);
    await expect(pause(booth)).toBeHidden();
    const seen = watch(booth);
    await newPhoto(booth).click();
    await expect(pause(booth)).toHaveText('Gleich geht’s weiter', { timeout: T_UI });
    await expect(bp(operator, 'pause-note')).toHaveText('Gäste sehen „Gleich geht’s weiter“', { timeout: T_UI });
    await boothPrint.restart();
    await booth.goto('/');
    await expect(pause(booth)).toBeVisible({ timeout: T_UI + POLL });
    const answer = await booth.evaluate(`fetch('/api/capture.php', { method: 'POST', body: new URLSearchParams({ style: 'photo', [csrf.key]: csrf.token }) }).then((r) => r.json())`) as { error?: string };
    expect(answer.error, 'refused by the server too').toBe("Gleich geht's weiter");
    await booth.mouse.click(960, 600);
    await booth.evaluate(`photoBooth.thrill('photo')`);
    await sleep(1_000);
    expect(seen.captures, 'no photo but the refused request').toBe(1);
    await bp(operator, 'pause').click();
    await expect(pause(booth)).toBeHidden({ timeout: 5_000 });
    await expect(stage(booth, 'start')).toHaveClass(/stage--active/, { timeout: 5_000 });
    await takePhoto(booth);
});

test('T-12c-p event start stored · three settings changed, "Zurück auf Event-Start" confirmed → all three back at the next safe moment, nothing else changed (FR-12c.17)', async ({ booth, operator }) => {
    test.setTimeout(120_000);
    try {
        await openPrinterPage(operator, 'system');
        await expect(bp(operator, 'restore')).toBeDisabled();
        await testOp('mode', { m: 'event', app: '1' });
        await expect(bp(operator, 'restore')).toBeEnabled({ timeout: T_UI });
        const start = await serverSettings();
        await openBooth(booth);
        await openTab(operator, 'aufnahme');
        await step(operator, 'picture.cntdwn_time', 7);
        await expect(note(operator, 'picture.cntdwn_time')).toHaveText(ACTIVE, { timeout: 10_000 });
        await toggle(operator, 'collage.enabled').click();
        await expect(note(operator, 'collage.enabled')).toHaveText(ACTIVE, { timeout: 10_000 });
        await openTab(operator, 'drucker');
        await toggle(operator, 'print.allowed').click();
        await expect(toggle(operator, 'print.allowed')).toHaveAttribute('aria-checked', 'false', { timeout: T_UI });
        await openTab(operator, 'system');
        await bp(operator, 'restore').click();
        await answerAsk(operator, 'Zurück auf Event-Start?', true);
        await expect.poll(serverSettings, { timeout: 10_000 }).toEqual(start);
        await openTab(operator, 'drucker');
        await expect(toggle(operator, 'print.allowed')).toHaveAttribute('aria-checked', 'true', { timeout: T_UI });
    } finally {
        await testOp('mode', { m: 'none' });
    }
});

test('T-12c-q, T-12c-w each action cancelled, then confirmed → nothing on cancel, exactly that action once; setting, pause and restart in the log with time, values and browser (FR-12c.18, 12c.24)', async ({ booth, operator, admin }) => {
    test.setTimeout(150_000);
    // Recording stubs in place of the laptop's commands.
    await testOp('panel-commands', { on: '1' });
    try {
        await openPrinterPage(operator, 'system');
        await openBooth(booth);
        await expect(kiosk(operator)).toHaveText('Booth zeigt: Startseite', { timeout: T_UI + POLL });
        const seen = watch(booth);
        const ran = async () => (await testOp('panel-commands')).ran as string[];
        const service = async () => (await boothPrint.state()).service.started_at;
        const started = await service();
        const titles = { reload: 'Booth-Seite neu laden?', printd: 'Druckdienst neu starten?', reboot: 'Laptop neu starten?', shutdown: 'Laptop herunterfahren?' };
        for (const [action, title] of Object.entries(titles)) {
            await operator.locator(`[data-action="${action}"]`).click();
            await answerAsk(operator, title, false);
        }
        await sleep(2_000);
        expect([seen.loads, await service(), await ran()], 'nothing on cancel').toEqual([0, started, []]);
        await operator.locator('[data-action="reload"]').click();
        await answerAsk(operator, titles.reload, true);
        await expect.poll(() => seen.loads, { timeout: 5_000 }).toBe(1);
        await operator.locator('[data-action="printd"]').click();
        await answerAsk(operator, titles.printd, true);
        await expect.poll(service, { timeout: 30_000 }).toBeGreaterThan(started);
        for (const action of ['reboot', 'shutdown'] as const) {
            await operator.locator(`[data-action="${action}"]`).click();
            await answerAsk(operator, titles[action], true);
            await expect.poll(async () => (await ran()).filter((x) => x === action).length).toBe(1);
        }
        expect(await ran()).toEqual(['reboot', 'shutdown']);
        await expect(bp(operator, 'action-note')).toBeHidden();

        await openTab(operator, 'aufnahme');
        await step(operator, 'picture.cntdwn_time', 6);
        await expect(note(operator, 'picture.cntdwn_time')).toBeVisible({ timeout: T_UI });
        await openTab(operator, 'uebersicht');
        await bp(operator, 'pause').click();
        await expect(bp(operator, 'pause')).toHaveText('Weiter', { timeout: T_UI });
        await openTab(operator, 'system');
        const line = (text: string) => bp(operator, 'log').locator('li').filter({ hasText: new RegExp('^\\d\\d:\\d\\d:\\d\\d ' + text + ' · b-') });
        for (const text of ['Countdown Timer: 5 → 6', 'Booth pausiert', 'Druckdienst neu gestartet', 'Booth-Seite neu geladen', 'Neustart', 'Herunterfahren']) {
            await expect(line(text), text).toHaveCount(1, { timeout: T_UI });
        }
        const log = (await panelState(operator)).log as Record<string, unknown>[];
        expect(log.find((e) => e.key === 'picture.cntdwn_time')).toMatchObject({ old: 5, new: 6 });
        await bp(operator, 'pause').isVisible();
    } finally {
        await testOp('panel-commands', { on: '0' });
    }
});

test('T-12c-s during LAYER_2 every action is refused with the reason; in ERROR the print service restarts and the copy still waits (FR-12c.19)', async ({ booth, operator }) => {
    test.setTimeout(180_000);
    await testOp('panel-commands', { on: '1' });
    try {
        await openPrinterPage(operator, 'system');
        await sim.scenarioText('id: slow\nprinter: {tray: ok, ink: ok}\nclock: {scale: 0.5}\n');
        await boothPrint.timeScale(0.5);
        await openBooth(booth);
        await takePhoto(booth);
        await printFromResult(booth);
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'LAYER_2', 'LAYER_2');
        const started = (await boothPrint.state()).service.started_at;
        for (const action of ['reload', 'printd', 'reboot', 'shutdown']) {
            const r = await operator.evaluate(`boothPrinter.post('action.php', { action: ${JSON.stringify(action)}, confirmed: true })`);
            expect(r, action).toMatchObject({ ok: false, error: 'printing' });
        }
        await operator.locator('[data-action="printd"]').click();
        await answerAsk(operator, 'Druckdienst neu starten?', true);
        await expect(bp(operator, 'action-note')).toHaveText('Nicht möglich: gerade wird gedruckt', { timeout: T_UI });
        expect((await testOp('panel-commands')).ran).toEqual([]);
        expect((await boothPrint.state()).service.started_at).toBe(started);
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'printed', 60_000);
        await boothPrint.screenClosed();
        expect((await sim.state()).outputs.length).toBe(1);

        await sim.scenario('empty-tray');
        await boothPrint.timeScale(0.1);
        await openPrinterPage(operator);
        await setAutoResume(operator, false);
        await openBooth(booth);
        await takePhoto(booth);
        await printFromResult(booth);
        await boothPrint.waitFor((s) => copyOf(s)?.stage === 'ERROR', 'ERROR');
        await openTab(operator, 'system');
        await operator.locator('[data-action="printd"]').click();
        await answerAsk(operator, 'Druckdienst neu starten?', true);
        const after = await boothPrint.waitFor((s) => s.service.started_at > started && s.request !== null, 'restarted', 30_000);
        expect(['ERROR', 'AWAIT_OPERATOR']).toContain(copyOf(after)?.stage);
        await expect(choice(operator, 'foto-da')).toBeVisible({ timeout: 10_000 });
    } finally {
        await testOp('panel-commands', { on: '0' });
    }
});

test('T-12c-t Event-Check: all green with test photo and test print, the photo gone; camera and printer away → both red with reasons, no print (FR-12c.20)', async ({ booth, operator, admin }) => {
    test.setTimeout(180_000);
    await mailReady(admin);
    await sim.scenario('normal');
    await usb(true, true);
    await testOp('power', { mains: '1', charge: '97' });
    await setSupplies(operator, 12, 31);
    await openBooth(booth);
    await openTab(operator, 'uebersicht');
    await expect(bp(operator, 'tile-internet')).toHaveText('ok', { timeout: 10_000 });
    await expect(bp(operator, 'tile-printer')).toHaveText('bereit');
    await sleep(4_000); // the USB bus is read every 3 s
    const item = (id: string) => bp(operator, 'check-list').locator(`[data-check="${id}"]`);
    const files = await testOp('photo-list');
    const run = async () => {
        await bp(operator, 'check').click();
        await expect(bp(operator, 'check')).toHaveText('Prüfen', { timeout: 60_000 });
        await expect(bp(operator, 'check-list')).toBeVisible();
    };
    await bp(operator, 'check-photo').click();
    await bp(operator, 'check-print').click();
    await run();
    const bad = await bp(operator, 'check-list').locator('[data-ok="0"]').allTextContents();
    // The host this runs on may have less than 10 GB free; that item is then rightly red.
    expect(bad.filter((t) => !t.startsWith('Speicherplatz'))).toEqual([]);
    for (const id of ['camera', 'printer', 'supplies', 'internet', 'mail', 'ftp', 'disk', 'power', 'photo', 'print']) await expect(item(id), id).toHaveCount(1);
    await expect(item('photo')).toHaveText(/^Testfoto: Foto aufgenommen \(\d+ × \d+\) und gelöscht$/);
    const now = await testOp('photo-list');
    expect([now.images, now.thumbs, now.tmp]).toEqual([files.images, files.thumbs, files.tmp]);
    await boothPrint.waitFor((s) => copyOf(s)?.stage === 'DONE', 'the test print');
    await boothPrint.screenClosed();
    const jobs = (await sim.state()).outputs.length;
    await usb(false, false);
    await expect(bp(operator, 'tile-printer')).toHaveText('aus', { timeout: T_PRESENCE });
    await run();
    await expect(item('camera')).toHaveText('Kamera: nicht verbunden');
    await expect(item('camera')).toHaveAttribute('data-ok', '0');
    await expect(item('printer')).toHaveText('Drucker: aus oder nicht verbunden');
    await expect(item('printer')).toHaveAttribute('data-ok', '0');
    await expect(item('photo')).toHaveCount(0);
    await expect(item('print')).toHaveCount(0);
    expect((await sim.state()).outputs.length, 'no print not asked for').toBe(jobs);
    await testOp('power', { clear: '1' });
});

test('T-12c-u each warning appears in the header and goes with its cause (FR-12c.21)', async ({ booth, operator }) => {
    test.setTimeout(150_000);
    await usb(true, true);
    await testOp('power', { mains: '1' });
    await setSupplies(operator, 12, 31);
    await openTab(operator, 'uebersicht');
    await openBooth(booth);
    const problems = async () => ((await panelState(operator)).problems as { text: string }[]).map((p) => p.text).filter((t) => !t.startsWith('Wenig Speicherplatz'));
    await expect.poll(problems, { timeout: 10_000 }).toEqual([]);
    const cause = async (on: () => Promise<unknown>, text: string | RegExp, off: () => Promise<unknown>) => {
        await on();
        await expect(bp(operator, 'overall-text'), String(text)).toHaveText(text, { timeout: T_PRESENCE + 2_000 });
        await off();
        await expect.poll(problems, { timeout: T_PRESENCE + 2_000 }).toEqual([]);
    };
    await cause(() => usb(true, false), 'Kamera nicht verbunden', () => usb(true, true));
    await cause(() => testOp('power', { mains: '0', charge: '80' }), 'Akkubetrieb – 80 %', () => testOp('power', { mains: '1' }));
    const net = (await testOp('net-probe', { to: '127.0.0.1:9' })) && 1;
    await expect(bp(operator, 'tile-internet')).toHaveText('keins', { timeout: 10_000 });
    expect(net && (await problems())).toEqual(['Kein Internet']);
    await testOp('net-probe', { to: 'webdav:80' });
    await expect.poll(problems, { timeout: 10_000 }).toEqual([]);
    await cause(() => testOp('upload-age', { s: '900' }), 'Upload wartet seit 15 min', () => testOp('upload-age', { s: '0' }));
    await testOp('power', { mains: '1' });
    await openTab(operator, 'drucker');
    await cause(
        () => operator.evaluate(`boothPrinter.post('supplies.php', { kind: 'paper', value: 2 })`),
        'Papier fast leer – noch 2 Blatt',
        () => operator.evaluate(`boothPrinter.post('supplies.php', { kind: 'paper', value: 12 })`),
    );
    await testOp('power', { clear: '1' });
});

test('T-12c-v with login: photos and guest mails exist · every page and answer of the panel → no photo, guest address or password; nothing without login (NFR-12c.22, FR-12b.2)', async ({ booth, operator, admin }) => {
    test.setTimeout(150_000);
    await mailReady(admin);
    await openBooth(booth);
    await takePhoto(booth);
    await stage(booth, 'result').locator('[data-command="mailbtn"]').click();
    await booth.locator('#send-mail-recipient').fill('guest@mail-sink.test');
    await booth.locator('#send-mail-submit').click();
    await mailSink.waitFor(1, 'guest mail sent', 30_000);
    await withLogin(admin, async () => {
        const open = (await (await fetch((process.env.BOOTH_URL ?? 'http://host.docker.internal:18080') + '/api/booth/state.php')).json()) as Record<string, unknown>;
        expect(Object.keys(open)).not.toContain('operator_panel');
        const bodies: string[] = [];
        operator.on('response', async (r) => {
            if (/\/api\/booth\/|\/quick-settings\//.test(r.url())) bodies.push(await r.text().catch(() => ''));
            expect(r.headers()['content-type'] ?? '', r.url()).not.toMatch(/^image\/jpe?g/);
        });
        await login(operator);
        await openPrinterPage(operator, 'uebersicht');
        for (const tab of ['drucker', 'aufnahme', 'teilen', 'system'] as const) await openTab(operator, tab);
        await openTab(operator, 'uebersicht');
        await bp(operator, 'check').click();
        await expect(bp(operator, 'check-list')).toBeVisible({ timeout: 60_000 });
        const all = bodies.join('\n');
        expect(all).toContain('operator_panel');
        for (const secret of ['guest@mail-sink.test', 'guest\\u0040', 'test-only']) expect(all.includes(secret), secret).toBe(false);
        expect(await operator.locator('img').count()).toBe(0);
    });
});

test('T-12c-x connection cut → every control disabled within T_ui; restored → enabled after fresh data (FR-12c.23)', async ({ booth, operator }) => {
    await openPrinterPage(operator, 'aufnahme');
    await openBooth(booth);
    const enabled = () => operator.locator('main button:enabled, main input:enabled').count();
    expect(await enabled()).toBeGreaterThan(20);
    let changes = 0;
    operator.on('request', (r) => {
        if (/\/api\/booth\/(panel|action|check)\.php/.test(r.url())) changes++;
    });
    await operator.locator('[data-setting="picture.take_frame"]').scrollIntoViewIfNeeded();
    await operator.context().setOffline(true);
    await expect(bp(operator, 'offline')).toBeVisible({ timeout: T_UI });
    expect(await enabled()).toBe(0);
    await toggle(operator, 'picture.take_frame').click({ force: true });
    await sleep(1_000);
    expect(changes, 'nothing sent').toBe(0);
    await operator.context().setOffline(false);
    await expect(bp(operator, 'offline')).toBeHidden({ timeout: T_UI + POLL });
    expect(await enabled()).toBeGreaterThan(20);
    await expect(setting(operator, 'picture.take_frame')).toBeVisible();
    expect(T_APPLY).toBeGreaterThan(T_UI);
});
