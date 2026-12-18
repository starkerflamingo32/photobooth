/* eslint n/no-unsupported-features/node-builtins: "off" */
/*
 * Booth QR code (FSD §8g): the login lines under the QR (FR-8g.4–8g.6) and the
 * placeholder while the photo uploads (FR-8g.11–8g.15).
 *
 * While the upload the QR points to (FR-8f.8) has not finished, the QR is a
 * fixed, blurred dummy pattern with the loading icon on top; when it is done,
 * the real QR fades in; when it failed, the caller decides (small box: fade
 * out; enlarged window: "QR-Code nicht verfügbar"). Without an upload feeding
 * the QR (qr.url) the real QR is shown at once, as upstream.
 */
// eslint-disable-next-line no-unused-vars
const boothQr = (function () {
    const api = {};
    const POLL_MS = 400;
    // Unconnected elements (never shown) stop being watched after this.
    const UNSEEN_MS = 10000;
    api.FADE_MS = 500; // T_qr_fade
    api.FAIL_CLOSE_MS = 5000; // T_qr_fail_close
    // Booth guest text (FSD Appendix C, FR-8g.15), German as the booth's other texts.
    api.TEXT_UNAVAILABLE = 'QR-Code nicht verfügbar';

    const watches = new Map();

    api.qrSrc = (filename) => environment.publicFolders.api + '/qrcode.php?filename=' + filename;

    api.placeholderSrc = () => environment.publicFolders.resources + '/img/qr-placeholder.svg';

    /** True while an upload feeds the QR (FR-8f.8): only then can it be pending. */
    api.uploadFeedsQr = () =>
        Boolean(
            (config.webdav && config.webdav.enabled && config.webdav.useForQr) ||
            (config.ftp && config.ftp.enabled && config.ftp.useForQr)
        );

    /** The login lines of FR-8g.4 as <p> elements (text only, never markup). */
    api.loginLines = (className) => {
        if (!config.qr.show_login) {
            return [];
        }
        const lines = [];
        [
            [config.qr.login_user_label, config.qr.login_user],
            [config.qr.login_password_label, config.qr.login_password]
        ].forEach(([label, value]) => {
            if (value === undefined || value === null || String(value) === '') {
                return;
            }
            const line = document.createElement('p');
            line.classList.add('booth-qr-login');
            if (className) {
                line.classList.add(className);
            }
            line.textContent = String(label ?? '') + ': ' + String(value);
            lines.push(line);
        });

        return lines;
    };

    const fetchState = async (filename) => {
        try {
            const response = await fetch(
                environment.publicFolders.api + '/booth/upload-status.php?photo=' + encodeURIComponent(filename),
                { cache: 'no-store' }
            );
            const data = await response.json();
            return ['pending', 'done', 'failed', 'none'].includes(data.qr) ? data.qr : 'none';
        } catch {
            return 'pending';
        }
    };

    const poll = async (filename) => {
        const watch = watches.get(filename);
        if (!watch) {
            return;
        }
        const now = Date.now();
        watch.listeners = watch.listeners.filter((l) => {
            if (l.el.isConnected) {
                l.seen = true;
                return true;
            }
            return !l.seen && now - l.since < UNSEEN_MS;
        });
        if (watch.listeners.length === 0) {
            watches.delete(filename);
            return;
        }
        const state = await fetchState(filename);
        if (state === 'pending') {
            watch.timer = setTimeout(() => poll(filename), POLL_MS);
            return;
        }
        watches.delete(filename);
        watch.listeners.forEach((l) => l.cb(state));
    };

    /** Calls cb(state) once the QR's upload of filename is no longer pending. */
    const watch = (filename, el, cb) => {
        let w = watches.get(filename);
        const isNew = !w;
        if (isNew) {
            w = { listeners: [], timer: null };
            watches.set(filename, w);
        }
        w.listeners.push({ el: el, cb: cb, seen: false, since: Date.now() });
        if (isNew) {
            poll(filename);
        }
    };

    /**
     * Builds the QR for filename into a new element and appends it to parent.
     * opts.imageClass: class of the QR image (as upstream);
     * opts.onLoad(): the first image (dummy or real) has loaded;
     * opts.onFail(qrElement): the QR's upload failed.
     * Returns the QR element.
     */
    api.mount = (parent, filename, opts = {}) => {
        const box = document.createElement('div');
        box.classList.add('booth-qr');
        parent.appendChild(box);

        let loaded = false;
        const onLoad = () => {
            if (!loaded) {
                loaded = true;
                if (opts.onLoad) {
                    opts.onLoad();
                }
            }
        };

        const real = document.createElement('img');
        real.alt = 'QR-Code';
        real.classList.add('booth-qr__real');
        if (opts.imageClass) {
            real.classList.add(opts.imageClass);
        }

        const showReal = () => {
            real.addEventListener('load', onLoad);
            real.src = api.qrSrc(filename);
            box.appendChild(real);
        };

        if (!api.uploadFeedsQr()) {
            showReal();
            return box;
        }

        box.classList.add('booth-qr--pending');
        const dummy = document.createElement('img');
        dummy.alt = '';
        dummy.classList.add('booth-qr__dummy');
        if (opts.imageClass) {
            dummy.classList.add(opts.imageClass);
        }
        dummy.addEventListener('load', onLoad);
        dummy.src = api.placeholderSrc();
        box.appendChild(dummy);

        // FR-8g.11: the guest print screen's loading circle (booth-print.js), not upstream's spinner icon (a gear).
        const spinner = document.createElement('span');
        spinner.className = 'booth-qr__spinner';
        spinner.innerHTML =
            '<svg viewBox="0 0 50 50" aria-hidden="true"><circle cx="25" cy="25" r="20" fill="none" ' +
            'stroke="currentColor" stroke-opacity=".25" stroke-width="4"/><path d="M25 5a20 20 0 0 1 20 20" fill="none" ' +
            'stroke="currentColor" stroke-width="4" stroke-linecap="round"/></svg>';
        box.appendChild(spinner);

        watch(filename, box, (state) => {
            if (state === 'failed') {
                box.classList.add('booth-qr--failed');
                if (opts.onFail) {
                    opts.onFail(box);
                }
                return;
            }
            // done or none: fade from the dummy to the real QR (FR-8g.13).
            real.classList.add('booth-qr__real--over');
            real.addEventListener(
                'load',
                () => {
                    box.classList.add('booth-qr--ready');
                    setTimeout(() => {
                        box.classList.remove('booth-qr--pending', 'booth-qr--ready');
                        real.classList.remove('booth-qr__real--over');
                        dummy.remove();
                        spinner.remove();
                    }, api.FADE_MS + 50);
                },
                { once: true }
            );
            real.src = api.qrSrc(filename);
            box.appendChild(real);
        });

        return box;
    };

    /** Fades el out over T_qr_fade and keeps it hidden (FR-8g.14). */
    api.fadeOut = (el) => {
        el.classList.add('booth-qr-fadeout');
        setTimeout(() => {
            el.style.visibility = 'hidden';
        }, api.FADE_MS);
    };

    /** The enlarged QR window's text instead of the QR (FR-8g.15). */
    api.unavailable = (qrElement) => {
        const text = document.createElement('p');
        text.classList.add('booth-qr-unavailable');
        text.textContent = api.TEXT_UNAVAILABLE;
        qrElement.replaceWith(text);
        return text;
    };

    return api;
})();
