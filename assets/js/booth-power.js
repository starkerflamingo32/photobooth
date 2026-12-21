/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools */
// Power cut in event mode (FSD FR-16b.17): a full-screen red message over every
// booth page of the kiosk, the guest print screen included, while
// api/booth/power.php says so; gone again as soon as it does not. While it shows
// it takes every touch, click and key, so no photo can be started; work already
// started (processing, print, upload, mail) carries on behind it.
// Loaded only by the booth start page (index.php), not the printer or admin pages.
(function () {
    'use strict';

    const POLL_MS = 1000;
    let box = null;

    function make() {
        box = document.createElement('div');
        box.id = 'booth-power-cut';
        box.setAttribute('role', 'alert');
        box.style.cssText = [
            'position:fixed',
            'inset:0',
            'z-index:2147483647',
            'background:#c62828',
            'color:#fff',
            'display:none',
            'flex-direction:column',
            'align-items:center',
            'justify-content:center',
            'text-align:center',
            'font-family:inherit',
            'padding:5vh 5vw',
            'gap:3vh',
            'cursor:default'
        ].join(';');
        box.innerHTML =
            '<div data-power="title" style="font-size:12vh;font-weight:700;line-height:1.1">Stromausfall</div>' +
            '<div data-power="hint" style="font-size:5vh">Bitte Stromversorgung wiederherstellen</div>' +
            '<div data-power="countdown" style="font-size:5vh"></div>' +
            '<div data-power="charge" style="font-size:3.5vh;opacity:.9"></div>';
        const swallow = (e) => {
            if (box.style.display !== 'none') {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        };
        ['pointerdown', 'pointerup', 'mousedown', 'mouseup', 'click', 'touchstart', 'touchend'].forEach((t) =>
            box.addEventListener(t, swallow, true)
        );
        ['keydown', 'keyup', 'keypress'].forEach((t) => window.addEventListener(t, swallow, true));
        document.body.appendChild(box);
    }

    function countdownText(s) {
        if (s.low) {
            return 'Akku fast leer – die Fotobox schaltet sich jetzt aus';
        }
        if (s.shutdown_in === null) {
            return '';
        }
        if (s.shutdown_in < 60) {
            return 'Die Fotobox schaltet sich in weniger als 1 min aus';
        }
        return 'Die Fotobox schaltet sich in ' + Math.ceil(s.shutdown_in / 60) + ' min aus';
    }

    function apply(s) {
        if (!box) {
            make();
        }
        if (!s || !s.show) {
            box.style.display = 'none';
            return;
        }
        box.querySelector('[data-power="countdown"]').textContent = countdownText(s);
        box.querySelector('[data-power="charge"]').textContent = s.charge === null ? '' : 'Akku: ' + s.charge + ' %';
        if (box.style.display === 'none') {
            photoboothTools.console.log('booth power: power cut message shown');
        }
        box.style.display = 'flex';
    }

    async function poll() {
        try {
            const r = await fetch(environment.publicFolders.api + '/booth/power.php', { cache: 'no-store' });
            apply(await r.json());
        } catch {
            // Unreachable: keep what is shown; the next poll decides.
        }
    }

    function start() {
        poll();
        setInterval(poll, POLL_MS);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
