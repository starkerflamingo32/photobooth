/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoBooth photoboothTools csrf onStandaloneGalleryView boothKiosk */
/* exported boothPrint */

// Booth print screen (FSD §7) and print buttons (FR-6.9, FR-6.16, FR-6.17).
// Polls booth-printd's state (api/booth/state.php, FSD §2.3) and replaces
// upstream's photoboothTools.printImage. All texts come from the server
// (Appendix B, src/Booth/Print/Web/ScreenText.php).
const boothPrint = (function () {
    const POLL_MS = 500; // T_ui is 2 s (Appendix A)
    const BUSY_NOTICE_MS = 3000; // T_busy_notice
    const BLOCKED = [
        'keydown',
        'keyup',
        'keypress',
        'click',
        'dblclick',
        'mousedown',
        'mouseup',
        'pointerdown',
        'pointerup',
        'touchstart',
        'touchend',
        'contextmenu',
        'wheel',
        'submit'
    ];

    const api = {
        busy: false,
        screen: null,
        // A print request from this page is on its way to the server (image preparation).
        pending: false,
        // An upstream page reload came while the print screen was open (FR-7.23).
        reloadHeld: false,
        // The screen was open on this page: when it closes, go to the start screen (FR-7.15, FR-7.22).
        shown: false,
        element: null,
        // Time of the last poll answer; exposed for tests.
        polledAt: 0,
        // FR-7.24: the settings version this page was loaded with, and whether it changed since.
        configSeen: null,
        configChanged: false,
        // FR-7.30: the request was started from the photo view of this page, and its screen
        // reached "Fertig" (the check mark, FR-7.29).
        fromPhotoView: false,
        finished: false,
        // FR-7.31, FR-8e.8: the photo view's print button is hidden until the photo view closes.
        resultPrintHidden: false
    };

    // FR-7.25: background as upstream's full-screen overlay (assets/sass/components/_overlay.scss
    // --overlay-background: rgba(0, 0, 0, 0.8), no blur), the same in every state.
    const style = `
#booth-print-screen { position: fixed; inset: 0; z-index: 2147483647; display: flex; flex-direction: column;
  align-items: center; justify-content: center; gap: 3vh; padding: 6vh 6vw; text-align: center;
  background: rgba(0, 0, 0, 0.8); color: #fff; font-family: inherit; cursor: default; user-select: none; }
#booth-print-screen .bp-text { font-size: 6vh; font-weight: 700; line-height: 1.2; }
#booth-print-screen .bp-copies { font-size: 4vh; }
#booth-print-screen .bp-indicator { width: 9vh; height: 9vh; color: currentColor; }
#booth-print-screen .bp-indicator svg { width: 100%; height: 100%; display: block; }
#booth-print-screen .bp-spinner { animation: bp-turn 1s linear infinite; }
#booth-print-screen .bp-check path { stroke-dasharray: 1; stroke-dashoffset: 1; }
#booth-print-screen .bp-check.bp-go path { animation: bp-draw .6s ease-out forwards; }
@keyframes bp-turn { to { transform: rotate(360deg); } }
@keyframes bp-draw { to { stroke-dashoffset: 0; } }
@media (prefers-reduced-motion: reduce) { #booth-print-screen .bp-spinner { animation-duration: 3s; } }
#booth-print-screen [hidden] { display: none; }
/* FR-7.30: the screen itself closes without a page load; its display: flex would beat [hidden]. */
#booth-print-screen[hidden] { display: none; }
.booth-print-disabled { opacity: .4 !important; filter: grayscale(1); }
.booth-print-hidden { display: none !important; }
`;

    function ensureElement() {
        if (api.element) {
            return api.element;
        }
        const css = document.createElement('style');
        css.textContent = style;
        document.head.appendChild(css);
        const el = document.createElement('div');
        el.id = 'booth-print-screen';
        el.setAttribute('role', 'alertdialog');
        el.setAttribute('aria-live', 'assertive');
        el.hidden = true;
        el.innerHTML =
            '<div class="bp-text" data-bp="text"></div>' +
            '<div class="bp-copies" data-bp="copies"></div>' +
            '<div class="bp-indicator" data-bp="indicator" hidden></div>';
        document.body.appendChild(el);
        api.element = el;
        return el;
    }

    function setField(el, name, value) {
        const node = el.querySelector('[data-bp="' + name + '"]');
        node.textContent = value || '';
        node.hidden = !value;
    }

    // FR-7.28 loading circle, FR-7.29 check mark drawn once (pathLength 1 = the dash length).
    const INDICATOR = {
        spinner:
            '<svg class="bp-spinner" viewBox="0 0 50 50" aria-hidden="true"><circle cx="25" cy="25" r="20" fill="none" ' +
            'stroke="currentColor" stroke-opacity=".25" stroke-width="4"/><path d="M25 5a20 20 0 0 1 20 20" fill="none" ' +
            'stroke="currentColor" stroke-width="4" stroke-linecap="round"/></svg>',
        check:
            '<svg class="bp-check" viewBox="0 0 50 50" aria-hidden="true"><path d="M12 26l9 9 17-19" pathLength="1" ' +
            'fill="none" stroke="currentColor" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    };

    // The same circle and check mark for the guest mail dialog (booth-mail.js, FR-8e.1, FR-8e.3).
    api.indicators = INDICATOR;

    function setIndicator(el, kind) {
        const node = el.querySelector('[data-bp="indicator"]');
        const want = INDICATOR[kind] ? kind : '';
        // Only rebuilt on a change, so the circle keeps turning and the check is drawn once.
        if (node.dataset.kind !== want) {
            node.dataset.kind = want;
            node.innerHTML = want ? INDICATOR[want] : '';
        }
        node.hidden = !want;
        // FR-7.29: start the draw only after the hidden check has been painted (two frames), so a busy
        // first frame on a slow laptop does not swallow the 0.6 s animation (acceptance A-4, F-A4-2).
        const check = node.querySelector('.bp-check:not(.bp-go)');
        if (check && !check.dataset.bpQueued) {
            check.dataset.bpQueued = '1';
            requestAnimationFrame(() => requestAnimationFrame(() => check.classList.add('bp-go')));
        }
    }

    // FR-7.25, FR-7.26: one background; the guest sees only the text, the copy count and the indicator.
    // Hint, raw CUPS line and counter notices are on the printer status page.
    function render(screen) {
        const el = ensureElement();
        el.dataset.tone = screen.tone;
        el.dataset.stage = screen.stage || '';
        setField(el, 'text', screen.guest || screen.text);
        setField(el, 'copies', screen.copies);
        setIndicator(el, screen.indicator);
        api.finished = screen.indicator === 'check';
        if (el.hidden) {
            el.hidden = false;
            // Close upstream's overlays and dialogs underneath (copies dialog, print overlay).
            photoboothTools.overlay.close();
            document.querySelectorAll('dialog[open]').forEach((d) => d.close());
        }
        api.shown = true;
        photoboothTools.isPrinting = true;
    }

    // FR-7.14: while the screen is open, no input reaches the page.
    function block(ev) {
        // The staff layer lies above the print screen (FSD §12d, booth-staff.js).
        const staff = ev.target instanceof Element && ev.target.closest('[data-booth-staff]');
        if (api.element && !api.element.hidden && !staff) {
            ev.preventDefault();
            ev.stopImmediatePropagation();
        }
    }
    BLOCKED.forEach((type) => window.addEventListener(type, block, { capture: true, passive: false }));

    // The photo view after taking a photo (upstream's result view), with no gallery over it.
    function photoViewShown() {
        return (
            typeof onStandaloneGalleryView === 'undefined' &&
            Boolean(document.querySelector('.stage[data-stage="result"].stage--active')) &&
            !document.querySelector('.gallery--open, .pswp--open')
        );
    }
    api.photoViewShown = photoViewShown;

    // FR-7.31: no print button on the photo view until it closes; core.js renders
    // the next photo through renderPic, which shows it again (wrapped in api.start).
    api.hideResultPrint = function () {
        api.resultPrintHidden = true;
        document
            .querySelectorAll('.stage[data-stage="result"] [data-command="printbtn"]')
            .forEach((b) => b.classList.add('booth-print-hidden'));
    };
    function showResultPrint() {
        api.resultPrintHidden = false;
        document
            .querySelectorAll('.stage[data-stage="result"] [data-command="printbtn"]')
            .forEach((b) => b.classList.remove('booth-print-hidden'));
    }

    // FR-7.30: back to the photo view the request was started from; upstream's automatic
    // return to the start screen (picture.time_to_live) starts again from now, so a reload
    // held back while the screen was open (FR-7.23) is dropped.
    function backToPhotoView() {
        api.shown = false;
        api.finished = false;
        api.fromPhotoView = false;
        api.reloadHeld = false;
        photoboothTools.isPrinting = false;
        if (api.element) {
            api.element.hidden = true;
        }
        if (config.print.hide_button_after) {
            api.hideResultPrint();
        }
        if (typeof photoBooth !== 'undefined' && typeof photoBooth.resetTimeOut === 'function') {
            photoBooth.resetTimeOut();
        }
        photoboothTools.console.log('booth print: back to the photo view (FR-7.30)');
    }

    function goToStart() {
        // replace(): the result view is not in the history (FR-7.22).
        const url = new URL(window.location.href);
        url.searchParams.set('refresh', '1');
        window.location.replace(url.toString());
    }

    // FR-6.9, FR-6.16: print buttons look disabled while the booth is busy.
    function markButtons() {
        document.querySelectorAll('[data-command="printbtn"], .pswp__button--print').forEach((b) => {
            b.classList.toggle('booth-print-disabled', api.busy);
            b.setAttribute('aria-disabled', api.busy ? 'true' : 'false');
        });
    }

    function apply(answer) {
        api.polledAt = Date.now();
        if (!answer || !answer.ok) {
            return;
        }
        api.busy = Boolean(answer.busy);
        api.screen = answer.screen;
        if (typeof answer.config === 'string') {
            if (api.configSeen === null) {
                api.configSeen = answer.config;
            } else if (answer.config !== api.configSeen) {
                api.configChanged = true;
            }
        }
        if (answer.screen) {
            api.pending = false;
            render(answer.screen);
        } else if (api.shown && !api.pending) {
            if (config.print.back_to_photo && api.fromPhotoView && api.finished && photoViewShown()) {
                backToPhotoView();
            } else {
                goToStart();
                return;
            }
        }
        markButtons();
        // FSD §12c: the operator panel's part of the answer (booth-kiosk.js).
        document.dispatchEvent(new CustomEvent('booth-state', { detail: answer }));
        reloadForNewSettings();
    }

    // FR-7.24: settings saved in the admin panel reach an open booth page by a
    // reload, only on the idle start screen: never during a photo, the result
    // view, a dialog or a print (upstream reads the settings once, at load).
    api.idleStart = function () {
        if (api.pending || api.shown || api.isOpen()) {
            return false;
        }
        if (!document.querySelector('.stage[data-stage="start"].stage--active')) {
            return false;
        }
        if (typeof photoBooth !== 'undefined' && photoBooth.takingPic) {
            return false;
        }
        return !document.querySelector(
            'dialog[open], .modal, .gallery--open, .pswp--open, #collageSelectorModal:not(.hidden), #booth-staff:not([hidden])'
        );
    };

    function reloadForNewSettings() {
        if (!api.configChanged || !api.idleStart()) {
            return;
        }
        // FR-12c.10: a press is being dealt with; booth-kiosk.js loads the page and starts the photo.
        if (typeof boothKiosk !== 'undefined' && boothKiosk.starting) {
            return;
        }
        api.configChanged = false;
        photoboothTools.console.log('booth print: settings changed, reloading the start screen');
        photoboothTools.reloadPage();
    }

    let polling = false;
    async function poll() {
        if (polling) {
            return;
        }
        polling = true;
        try {
            const r = await fetch(environment.publicFolders.api + '/booth/state.php', {
                cache: 'no-store',
                credentials: 'same-origin'
            });
            apply(await r.json());
        } catch (e) {
            photoboothTools.console.log('booth print state: ' + e);
        } finally {
            polling = false;
        }
    }

    function busyNotice(text) {
        photoboothTools.overlay.showWarning(text);
        setTimeout(() => photoboothTools.overlay.close(), BUSY_NOTICE_MS);
    }

    // Replaces upstream's printImage: the request goes to api/print.php,
    // which checks the Busy Gate and hands it to booth-printd.
    api.printImage = function (imageSrc, copies, cb) {
        const done = typeof cb === 'function' ? cb : () => undefined;
        if (photoboothTools.isVideoFile(imageSrc)) {
            photoboothTools.overlay.showError(photoboothTools.getTranslation('no_printing'));
            setTimeout(() => photoboothTools.overlay.close(), BUSY_NOTICE_MS);
            done();
            return;
        }
        if (api.pending || api.isOpen()) {
            return;
        }
        // FR-7.31, FR-8e.8: no print from the photo view while its print button is hidden.
        if (api.resultPrintHidden && photoViewShown()) {
            photoboothTools.console.log('booth print: print button hidden on this photo view');
            done();
            return;
        }
        api.fromPhotoView = photoViewShown();
        api.finished = false;
        const wasBusy = api.busy;
        if (!wasBusy) {
            // FR-7.21: the SENT text from the press on, during image preparation.
            api.pending = true;
            render({
                tone: 'info',
                stage: null,
                text: 'Druckauftrag gesendet',
                copies: copies > 1 ? 'Kopie 1 von ' + copies : null,
                // FR-7.28: the loading circle from the press on.
                indicator: 'spinner'
            });
        }
        const q = new URLSearchParams({ filename: imageSrc, copies: String(copies), [csrf.key]: csrf.token });
        fetch(environment.publicFolders.api + '/print.php?' + q.toString(), { credentials: 'same-origin' })
            .then((r) => r.json())
            .then((data) => {
                if (data.status === 'ok') {
                    poll();
                    return;
                }
                closeOptimistic();
                if (data.busy) {
                    busyNotice(data.error);
                } else {
                    photoboothTools.overlay.showError(data.error || photoboothTools.getTranslation('error'));
                    setTimeout(() => photoboothTools.overlay.close(), BUSY_NOTICE_MS);
                }
                done();
                poll();
            })
            .catch((e) => {
                photoboothTools.console.log('print request failed: ' + e);
                closeOptimistic();
                photoboothTools.overlay.showError(photoboothTools.getTranslation('error'));
                setTimeout(() => photoboothTools.overlay.close(), BUSY_NOTICE_MS);
                done();
            });
    };

    function closeOptimistic() {
        api.fromPhotoView = false;
        if (api.pending) {
            api.pending = false;
            api.shown = false;
            photoboothTools.isPrinting = false;
            if (api.element) {
                api.element.hidden = true;
            }
            // A page reload held back while the screen was open happens now (FR-7.23).
            if (api.reloadHeld) {
                api.reloadHeld = false;
                photoboothTools.reloadPage();
            }
        }
    }

    api.isOpen = () => Boolean(api.element && !api.element.hidden);

    api.start = function () {
        photoboothTools.printImage = api.printImage;
        // FR-7.23: upstream's automatic return to the start screen (result view
        // timeout, picture.time_to_live) must not reload the page under the open
        // print screen; the close goes to the start screen anyway (FR-7.15).
        const reloadPage = photoboothTools.reloadPage;
        photoboothTools.reloadPage = (...args) => {
            if (api.isOpen() || api.pending) {
                api.reloadHeld = true;
                photoboothTools.console.log('booth print: page reload held while the print screen is open');
                return undefined;
            }
            return reloadPage.apply(photoboothTools, args);
        };
        // FR-7.14: no photo starts while the print screen is open, also not
        // from upstream's own triggers (remote buzzer, keys handled in core.js).
        // core.js calls api.thrill on the same object, so this covers them.
        if (typeof photoBooth !== 'undefined' && typeof photoBooth.thrill === 'function') {
            const thrill = photoBooth.thrill;
            photoBooth.thrill = (...args) => (api.isOpen() ? undefined : thrill(...args));
        }
        // FR-7.31: a new photo has its print button again.
        if (typeof photoBooth !== 'undefined' && typeof photoBooth.renderPic === 'function') {
            const renderPic = photoBooth.renderPic;
            photoBooth.renderPic = (...args) => {
                showResultPrint();
                return renderPic(...args);
            };
        }
        // The print key (print.key, core.js keyup on document) presses the hidden button.
        window.addEventListener(
            'keyup',
            (ev) => {
                const key = parseInt(config.print.key, 10);
                if (api.resultPrintHidden && key && ev.keyCode === key && photoViewShown()) {
                    ev.stopImmediatePropagation();
                }
            },
            { capture: true }
        );
        poll();
        setInterval(poll, POLL_MS);
    };

    return api;
})();

$(function () {
    boothPrint.start();
});
