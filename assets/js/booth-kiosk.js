/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoBooth photoboothTools boothPrint onStandaloneGalleryView */
/* exported boothKiosk */

// The booth page's side of the operator panel (FSD §12c): reports what the booth shows
// (FR-12c.4), lets held changes take effect at a safe moment only (FR-12c.9–12c.11), shows the
// pause screen (FR-12c.16) and hides print and mail buttons switched off (FR-12c.13).
// The panel's state comes with booth-print.js's poll (event "booth-state").
const boothKiosk = (function () {
    const REPORT_MS = 250;
    const HEARTBEAT_MS = 5000; // well below T_kiosk_gone (15 s)
    const SAFE_WAIT_MS = 2000; // T_apply is 4 s, page load included
    const FIRST_STATE_MS = 1500;
    const START_KEY = 'boothStart';
    const START_MAX_AGE_MS = 15000;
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
        kiosk: false,
        held: false,
        // The operator's last "Booth-Seite neu laden" this page knows (FR-12c.18).
        reloadSeen: undefined,
        paused: false,
        // A press is waiting for the server or for the page to load again.
        starting: false,
        // 'capture' or 'processing' while the loader stage is shown.
        phase: null,
        reported: null,
        reportedAt: 0,
        pauseScreen: null
    };

    let stateSeen;
    const firstState = new Promise((resolve) => {
        stateSeen = resolve;
    });

    const active = (name) => Boolean(document.querySelector('.stage[data-stage="' + name + '"].stage--active'));

    function post(body, timeout) {
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), timeout);
        return fetch(environment.publicFolders.api + '/booth/kiosk.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            signal: ctrl.signal
        })
            .then((r) => r.json())
            .finally(() => clearTimeout(timer));
    }

    // --- pause screen (FR-12c.16) ---

    function showPause(on) {
        if (!api.pauseScreen) {
            if (!on) {
                return;
            }
            const css = document.createElement('style');
            css.textContent = `
#booth-pause { position: fixed; inset: 0; z-index: 2147483646; display: flex; align-items: center; justify-content: center;
  padding: 6vh 6vw; text-align: center; background: #111827; color: #fff; font-family: inherit; font-size: 9vh;
  font-weight: 700; line-height: 1.2; cursor: default; user-select: none; }
#booth-pause[hidden] { display: none; }`;
            document.head.appendChild(css);
            const el = document.createElement('div');
            el.id = 'booth-pause';
            el.setAttribute('role', 'alert');
            el.textContent = 'Gleich geht\u2019s weiter';
            document.body.appendChild(el);
            api.pauseScreen = el;
        }
        api.pauseScreen.hidden = !on;
    }
    const pauseShown = () => Boolean(api.pauseScreen && !api.pauseScreen.hidden);

    BLOCKED.forEach((type) =>
        window.addEventListener(
            type,
            (ev) => {
                if (pauseShown()) {
                    ev.preventDefault();
                    ev.stopImmediatePropagation();
                }
            },
            { capture: true, passive: false }
        )
    );

    // --- what the booth shows (FR-12c.4) ---

    api.screen = function () {
        const has = (selector) => Boolean(document.querySelector(selector));
        if (pauseShown()) {
            return 'pause';
        }
        if (boothPrint.isOpen()) {
            return 'print';
        }
        if (has('#send-mail-form')) {
            return 'mail';
        }
        if (has('.modal .booth-qr')) {
            return 'qr';
        }
        if (active('loader')) {
            if (has('.stage[data-stage="loader"] .stage-message--error')) {
                return 'error';
            }
            if (photoBooth.countdown.element) {
                return 'countdown';
            }
            if (!photoBooth.takingPic && photoBooth.nextCollageNumber > 0) {
                return 'collage';
            }
            return api.phase === 'processing' ? 'processing' : 'capture';
        }
        if (typeof onStandaloneGalleryView !== 'undefined' || has('.gallery--open, .pswp--open')) {
            return 'gallery';
        }
        if (active('result')) {
            return 'result';
        }
        if (active('start')) {
            return has('.screensaver-overlay--active') ? 'screensaver' : 'start';
        }
        return 'other';
    };

    function report() {
        if (!api.kiosk) {
            return;
        }
        const screen = api.screen();
        const now = Date.now();
        if (screen === api.reported && now - api.reportedAt < HEARTBEAT_MS) {
            return;
        }
        api.reported = screen;
        api.reportedAt = now;
        post({ screen }, HEARTBEAT_MS).catch(() => {
            // Not received: report again at the next look, but not before a second has passed.
            api.reportedAt = Date.now() - HEARTBEAT_MS + 1000;
        });
    }

    // --- held changes (FR-12c.9) ---

    // The idle start screen, or the pause screen, where nothing of a guest's can be lost.
    async function applyWhenIdle() {
        if (!api.kiosk || !api.held || api.starting || !(pauseShown() || boothPrint.idleStart())) {
            return;
        }
        api.starting = true;
        try {
            const r = await post({ op: 'safe' }, SAFE_WAIT_MS);
            if (r.paused) {
                showPause(true);
            }
            if (r.reload) {
                photoboothTools.console.log('booth panel: settings changed, loading the page again');
                photoboothTools.reloadPage();
                return;
            }
        } catch (e) {
            photoboothTools.console.log('booth panel: ' + e);
        }
        api.starting = false;
    }

    function remember(style) {
        sessionStorage.setItem(
            START_KEY,
            JSON.stringify({ style, layout: photoBooth.collageLayout, limit: photoBooth.collageLimit, t: Date.now() })
        );
    }

    // FR-12c.10: a press on the start or result screen is a safe moment. Changes take effect, the
    // page loads them and starts the pressed photo by itself. True when the press is dealt with.
    async function press(style) {
        api.starting = true;
        let answer = { reload: false, paused: false };
        try {
            if (api.kiosk && api.held) {
                answer = await post({ op: 'safe' }, SAFE_WAIT_MS);
            }
        } catch (e) {
            // The booth must go on without the panel: the photo starts with the values it has.
            photoboothTools.console.log('booth panel: ' + e);
        }
        if (answer.paused) {
            api.paused = true;
            showPause(true);
        } else if (answer.reload || boothPrint.configChanged) {
            remember(style);
            photoboothTools.console.log('booth panel: new settings, the photo starts after loading them');
            photoboothTools.reloadPage();
            return true;
        }
        api.starting = false;
        if (answer.reload) {
            photoboothTools.reloadPage();
        }
        return Boolean(answer.paused);
    }

    function startRemembered(thrill) {
        let saved = null;
        try {
            saved = JSON.parse(sessionStorage.getItem(START_KEY));
        } catch {
            // Nothing usable: the start screen stays.
        }
        sessionStorage.removeItem(START_KEY);
        if (!saved || Date.now() - saved.t > START_MAX_AGE_MS || !active('start')) {
            return;
        }
        // Switched off by the very change that was waiting: the start screen says what is possible now.
        if (
            (saved.style === 'photo' && !config.picture.enabled) ||
            (saved.style === 'collage' && !config.collage.enabled)
        ) {
            return;
        }
        if (saved.style === 'collage' && config.collage.allow_selection && saved.layout) {
            photoBooth.collageLayout = saved.layout;
            photoBooth.collageLimit = saved.limit;
        }
        thrill(saved.style);
    }

    function onState(answer) {
        const panel = answer && answer.panel;
        if (!panel) {
            return;
        }
        api.kiosk = Boolean(panel.kiosk);
        api.held = Boolean(panel.held);
        document.body.classList.toggle('booth-no-print', !panel.print);
        document.body.classList.toggle('booth-no-mail', !panel.mail);
        const paused = Boolean(panel.paused);
        const over = api.paused && !paused;
        api.paused = paused;
        stateSeen();
        if (typeof onStandaloneGalleryView !== 'undefined' || !api.kiosk) {
            return;
        }
        const reload = panel.reload || null;
        const wanted = api.reloadSeen !== undefined && reload !== api.reloadSeen;
        api.reloadSeen = reload;
        if (wanted) {
            // Past booth-print.js's hold: the operator wants the page fresh, whatever it shows.
            const url = new URL(window.location.href);
            url.searchParams.set('refresh', '1');
            window.location.replace(url.toString());
            return;
        }
        if (over) {
            // "Weiter": the start screen, whatever was shown before the pause.
            photoboothTools.reloadPage();
            return;
        }
        if (paused && !pauseShown() && (active('start') || active('result')) && !photoBooth.takingPic) {
            showPause(true);
        }
        applyWhenIdle();
    }

    api.start = function () {
        const css = document.createElement('style');
        css.textContent = `
.booth-no-print [data-command="printbtn"], .booth-no-print .pswp__button--print,
.booth-no-mail [data-command="mailbtn"], .booth-no-mail .pswp__button--mail { display: none !important; }`;
        document.head.appendChild(css);
        document.addEventListener('booth-state', (ev) => onState(ev.detail));

        const thrill = photoBooth.thrill;
        photoBooth.thrill = async (style, retry = 0) => {
            // Only a new photo or collage from the start or result screen (FR-12c.9): never a retry or
            // the next shot of a collage (FR-12c.11).
            if (retry > 0 || photoBooth.takingPic || !(active('start') || active('result'))) {
                return thrill(style, retry);
            }
            if (api.starting || boothPrint.isOpen() || boothPrint.pending) {
                return undefined;
            }
            await Promise.race([firstState, new Promise((resolve) => setTimeout(resolve, FIRST_STATE_MS))]);
            if (api.starting || photoBooth.takingPic) {
                return undefined;
            }
            if (api.paused) {
                showPause(true);
                return undefined;
            }
            if (((api.kiosk && api.held) || boothPrint.configChanged) && (await press(style))) {
                return undefined;
            }
            return thrill(style, retry);
        };
        ['thrill', 'processPic', 'processVideo', 'renderPic'].forEach((name) => {
            const original = photoBooth[name];
            if (typeof original !== 'function') {
                return;
            }
            photoBooth[name] = (...args) => {
                api.phase = name === 'processPic' || name === 'processVideo' ? 'processing' : 'capture';
                return original(...args);
            };
        });
        startRemembered(thrill);
        setInterval(report, REPORT_MS);
    };

    return api;
})();

$(function () {
    boothKiosk.start();
});
