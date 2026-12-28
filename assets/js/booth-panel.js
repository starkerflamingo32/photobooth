/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals boothDecision boothPrinter */

// Quick Settings, the operator panel (FSD §12c, quick-settings/index.php): tabs, status header, settings, pause, actions,
// Event-Check and log. The poll and the printer's own cards are booth-printer.js; every answer comes
// here as the event "booth-panel". Texts: Appendix C.
(function () {
    const TABS = ['uebersicht', 'drucker', 'aufnahme', 'teilen', 'system'];
    const STEP_WAIT_MS = 500; // several taps on + or − become one change
    const $ = (name) => document.querySelector('[data-bp="' + name + '"]');
    const all = (selector) => Array.from(document.querySelectorAll(selector));

    const panel = {
        connected: false,
        data: null,
        waiting: false,
        // Values tapped but not yet in an answer: setting -> value.
        mine: {},
        timers: {},
        ask: null,
        checking: false
    };

    // --- texts ---

    const two = (n) => String(n).padStart(2, '0');
    const hm = (t) => {
        const d = new Date(t * 1000);
        return two(d.getHours()) + ':' + two(d.getMinutes());
    };
    const duration = (s) => {
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        return h ? h + ' h ' + m + ' min' : m + ' min';
    };
    const label = (key) => {
        const row = document.querySelector('[data-setting="' + key + '"] .bp-row__text > div');
        return row ? row.textContent : key;
    };
    const valueText = (v) => (v === true ? 'an' : v === false ? 'aus' : String(v));

    const ACTIONS = {
        reload: ['Booth-Seite neu laden?', 'Ein laufendes Foto wird abgebrochen. Dauert wenige Sekunden.'],
        printd: ['Druckdienst neu starten?', 'Dauert wenige Sekunden. Ein wartender Druck bleibt erhalten.'],
        reboot: ['Laptop neu starten?', 'Die Fotobox ist einige Minuten nicht nutzbar.'],
        shutdown: ['Laptop herunterfahren?', 'Danach nur am Gerät wieder einschaltbar.']
    };
    const LOG_TEXT = {
        'event-start': 'Event-Start gespeichert',
        apply: 'Änderungen trotzdem angewendet',
        check: 'Event-Check',
        reload: 'Booth-Seite neu geladen',
        'staff-pin-ok': 'PIN richtig',
        'staff-pin-wrong': 'Falsche PIN',
        'staff-pin-locked': 'PIN-Eingabe gesperrt',
        'staff-release': 'Warteschlange freigegeben',
        printd: 'Druckdienst neu gestartet',
        reboot: 'Neustart',
        shutdown: 'Herunterfahren'
    };
    const REFUSED = {
        printing: 'Nicht möglich: gerade wird gedruckt',
        service: 'Druckdienst nicht erreichbar',
        'no-command': 'Kein Befehl eingerichtet (Admin-Panel, Befehle)',
        command: 'Der Befehl ist fehlgeschlagen'
    };

    function logText(e) {
        if (e.what === 'setting' || e.what === 'event-start-restore') {
            const back = e.what === 'setting' ? '' : ' (Event-Start)';
            return label(e.key) + ': ' + valueText(e.old) + ' → ' + valueText(e.new) + back;
        }
        if (e.what === 'pause') {
            return e.new ? 'Booth pausiert' : 'Pause beendet';
        }
        if (e.what === 'alarm') {
            return 'Alarm: ' + e.new + (e.push ? ' (Push gesendet)' : '');
        }
        if (e.what === 'staff-supply') {
            return (e.key === 'paper' ? 'Papier nachgefüllt: ' : 'Farbkassette gewechselt: ') + e.new;
        }
        if (e.what === 'staff-decision') {
            return 'Entschieden: ' + (boothDecision.TEXT[e.new] || e.new);
        }
        return LOG_TEXT[e.what] || e.what;
    }

    // --- tabs (FR-12c.2) ---

    function currentTab() {
        const hash = window.location.hash.slice(1);
        return TABS.includes(hash) ? hash : TABS[0];
    }

    function renderTabs() {
        const tab = currentTab();
        all('[data-tab]').forEach((el) => {
            // FR-12c.6: what the waiting copy is about, above every tab.
            const always = el.dataset.bp === 'current' && panel.waiting;
            el.classList.toggle('bp-away', el.dataset.tab !== tab && !always);
        });
        all('[data-tab-link]').forEach((a) => {
            if (a.dataset.tabLink === tab) {
                a.setAttribute('aria-current', 'page');
            } else {
                a.removeAttribute('aria-current');
            }
        });
    }
    window.addEventListener('hashchange', () => {
        renderTabs();
        window.scrollTo(0, 0);
    });

    // --- confirmation ---

    function ask(title, text, yes) {
        panel.ask = yes;
        $('ask-title').textContent = title;
        $('ask-text').textContent = text;
        $('ask').showModal();
    }
    $('ask').addEventListener('close', () => {
        panel.ask = null;
    });
    $('ask-no').addEventListener('click', () => $('ask').close());
    $('ask-yes').addEventListener('click', () => {
        const yes = panel.ask;
        $('ask').close();
        if (yes && panel.connected) {
            yes();
        }
    });

    // --- status header (FR-12c.3) ---

    function tile(name, text, level) {
        const el = $('tile-' + name);
        el.textContent = text;
        el.dataset.level = level || 'ok';
    }

    function renderHeader(page) {
        const d = panel.data;
        const s = page.state;
        const worst = d.problems[0];
        $('overall').dataset.level = worst ? worst.level : 'ok';
        $('overall-text').textContent = worst ? worst.text : 'Alles in Ordnung';
        let shown = d.kiosk.text;
        if (!d.kiosk.gone) {
            if (d.kiosk.screen === 'print' && page.screen) {
                shown = page.screen.guest || page.screen.text;
            }
            shown = 'Booth zeigt: ' + shown;
        }
        $('kiosk').textContent = shown;
        // Said once when it is the most urgent problem itself.
        $('kiosk').classList.toggle('bp-away', Boolean(worst && worst.text === shown));
        $('kiosk').dataset.gone = d.kiosk.gone ? '1' : '';

        const l = d.laptop;
        if (panel.waiting) {
            tile('printer', 'wartet', 'error');
        } else if (d.printing) {
            tile('printer', 'druckt');
        } else if (l.printer === false) {
            tile('printer', 'aus', 'error');
        } else if (s.cups && s.cups.queue_stopped) {
            tile('printer', 'angehalten', 'error');
        } else if (!d.settings['print.allowed'].value) {
            tile('printer', 'gesperrt', 'warn');
        } else {
            tile('printer', 'bereit');
        }
        const sup = s.supplies || {};
        const n = (v) => (Number.isInteger(v) ? String(v) : '?');
        const level = { empty: 'error', low: 'warn' };
        const levels = [sup.paper_level, sup.prints_level];
        tile(
            'supplies',
            n(sup.paper) + ' / ' + n(sup.prints),
            levels.includes('empty') ? level.empty : levels.includes('low') ? level.low : 'ok'
        );
        const charge = l.charge === null ? '' : l.charge + ' %';
        tile(
            'power',
            l.mains === false ? 'Akku ' + charge : l.mains ? 'Netz' : '?',
            l.mains === false ? 'error' : 'ok'
        );
        tile('internet', l.internet === null ? '?' : l.internet ? 'ok' : 'keins', l.internet === false ? 'warn' : 'ok');
        $('uptime').textContent = l.uptime === null ? '' : 'an seit ' + duration(l.uptime);

        $('problems-card').hidden = d.problems.length < 2;
        list($('problems'), d.problems, (p) => p.text);

        $('sys-power').textContent =
            (l.mains === null ? 'nicht lesbar' : l.mains ? 'Netz' : 'Akku') + (charge ? ' · Akku ' + charge : '');
        $('sys-internet').textContent =
            l.internet === null ? 'wird geprüft' : l.internet ? 'verbunden' : 'nicht erreichbar';
        $('sys-disk').textContent = l.disk === null ? 'nicht lesbar' : String(l.disk).replace('.', ',') + ' GB';
        $('sys-camera').textContent = l.camera === null ? 'nicht lesbar' : l.camera ? 'verbunden' : 'nicht verbunden';
        $('sys-uptime').textContent = l.uptime === null ? 'nicht lesbar' : duration(l.uptime);
    }

    // Rebuilt only when the texts change, so a poll does not disturb scrolling or a screen reader.
    function list(el, items, text) {
        const texts = items.length ? items.map(text) : ['Noch keine'];
        const key = texts.join('\n');
        if (el.dataset.key === key) {
            return;
        }
        el.dataset.key = key;
        el.textContent = '';
        texts.forEach((t) => {
            const li = document.createElement('li');
            li.textContent = t;
            el.appendChild(li);
        });
    }

    // --- settings (FR-12c.8, FR-12c.12) ---

    const wanted = (key) => {
        const s = panel.data.settings[key];
        if (key in panel.mine) {
            return panel.mine[key];
        }
        return s.held === null ? s.value : s.held;
    };

    function renderSettings() {
        all('[data-setting]').forEach((row) => {
            const key = row.dataset.setting;
            const s = panel.data.settings[key];
            const value = wanted(key);
            const sw = row.querySelector('[role="switch"]');
            if (sw) {
                sw.setAttribute('aria-checked', value ? 'true' : 'false');
            } else {
                const out = row.querySelector('[data-value]');
                const unit = out.dataset.unit;
                out.textContent = value + (unit ? ' ' + unit : '');
                row.querySelector('[data-step="-1"]').disabled = value <= Number(out.dataset.min);
                row.querySelector('[data-step="1"]').disabled = value >= Number(out.dataset.max);
            }
            const note = row.querySelector('[data-note]');
            let text = '';
            if (s.held !== null) {
                text = 'Wartet auf nächstes Foto';
            } else if (s.active_since) {
                text = 'Aktiv seit ' + hm(s.active_since);
            }
            note.textContent = text;
            note.hidden = !text;
            note.dataset.held = s.held === null ? '' : '1';
        });
    }

    const EFFECT = {
        'no-photo': 'Gäste können dann kein Foto und keine Collage mehr starten.',
        'no-buttons': 'Gäste sehen dann keine Auslöse-Taste mehr. Fotos gehen nur noch mit Buzzer oder Tastatur.'
    };

    async function send(key, value, confirmed) {
        panel.mine[key] = value;
        let r;
        try {
            r = await boothPrinter.post('panel.php', { op: 'set', changes: { [key]: value }, confirmed });
        } finally {
            delete panel.mine[key];
            await boothPrinter.poll();
        }
        if (key === 'booth.standalone') {
            // FR-12d.3
            const missing = Boolean(r && r.error === 'no-pin');
            $('standalone-note').textContent = missing
                ? 'Erst im Admin-Panel unter Login die Personal-PIN setzen (6 Ziffern)'
                : '';
            $('standalone-note').hidden = !missing;
        }
        if (r && r.confirm) {
            ask(label(key) + ': ' + valueText(value) + '?', EFFECT[r.confirm] || '', () => send(key, value, true));
        }
    }

    all('[data-setting]').forEach((row) => {
        const key = row.dataset.setting;
        const sw = row.querySelector('[role="switch"]');
        if (sw) {
            sw.addEventListener('click', () => {
                if (panel.data && !(key in panel.mine)) {
                    send(key, !wanted(key), false);
                }
            });
        }
        row.querySelectorAll('[data-step]').forEach((b) =>
            b.addEventListener('click', () => {
                if (!panel.data) {
                    return;
                }
                const out = row.querySelector('[data-value]');
                const next = wanted(key) + Number(b.dataset.step);
                panel.mine[key] = Math.min(Number(out.dataset.max), Math.max(Number(out.dataset.min), next));
                renderSettings();
                clearTimeout(panel.timers[key]);
                panel.timers[key] = setTimeout(() => {
                    if (panel.connected) {
                        send(key, panel.mine[key], false);
                    } else {
                        delete panel.mine[key];
                    }
                }, STEP_WAIT_MS);
            })
        );
    });

    // --- the other cards ---

    function renderRest() {
        const d = panel.data;
        const paused = d.paused || d.pause_held;
        $('pause').textContent = paused ? 'Weiter' : 'Pause';
        $('pause-text').textContent = paused ? 'Booth pausiert' : 'Booth pausieren';
        $('pause-note').hidden = !paused;
        $('pause-note').textContent = d.paused ? 'Gäste sehen „Gleich geht’s weiter“' : 'Wartet auf nächstes Foto';
        $('pause-note').dataset.held = d.paused ? '' : '1';

        $('push-note').hidden = d.push_ready;
        const t = d.today;
        $('today-title').textContent = d.event_start ? 'Seit Event-Start' : 'Heute';
        $('today-photos').textContent = t.photos;
        $('today-prints').textContent = t.prints;
        $('today-last').textContent = t.last_photo ? hm(t.last_photo) : '–';
        $('waiting-uploads').textContent = t.uploads;
        $('waiting-mails').textContent = t.mails;

        const held = d.pause_held || Object.values(d.settings).some((s) => s.held !== null);
        $('apply-card').hidden = !(d.kiosk.gone && held);
        $('restore').disabled = !d.event_start;
        $('event-start').textContent = d.event_start
            ? 'Stand von ' + hm(d.event_start)
            : 'Noch kein Event-Start gespeichert';

        list($('log-short'), d.log.slice(0, 5), (e) => hm(e.t) + ' ' + logText(e));
        list(
            $('log'),
            d.log,
            (e) => boothPrinter.hms(e.t) + ' ' + logText(e) + ' · ' + String(e.browser || '').split(' ')[0]
        );
    }

    const change = async (body) => {
        try {
            return await boothPrinter.post('panel.php', body);
        } finally {
            await boothPrinter.poll();
        }
    };
    $('pause').addEventListener('click', () => {
        const d = panel.data;
        if (d) {
            change({ op: 'pause', on: !(d.paused || d.pause_held) });
        }
    });
    $('apply').addEventListener('click', () =>
        ask(
            'Änderungen trotzdem anwenden?',
            'Sie gelten dann sofort, auch wenn der Booth-Bildschirm gerade ein Foto zeigt.',
            () => change({ op: 'apply', confirmed: true })
        )
    );
    $('restore').addEventListener('click', () =>
        ask(
            'Zurück auf Event-Start?',
            'Alle Einstellungen dieser Seite werden auf den Stand vom Event-Start gesetzt.',
            () => change({ op: 'restore', confirmed: true })
        )
    );
    all('[data-action]').forEach((b) =>
        b.addEventListener('click', () => {
            const action = b.dataset.action;
            $('action-note').hidden = true;
            ask(ACTIONS[action][0], ACTIONS[action][1], async () => {
                const r = await boothPrinter.post('action.php', { action, confirmed: true });
                $('action-note').hidden = Boolean(r.ok);
                $('action-note').textContent = r.ok ? '' : REFUSED[r.error] || 'Nicht möglich';
                await boothPrinter.poll();
            });
        })
    );

    // --- Event-Check (FR-12c.20) ---

    const chosen = (name, value) => {
        const sw = $(name);
        if (value !== undefined) {
            sw.setAttribute('aria-checked', value ? 'true' : 'false');
        }
        return sw.getAttribute('aria-checked') === 'true';
    };
    ['check-photo', 'check-print'].forEach((name) =>
        $(name).addEventListener('click', () => chosen(name, !chosen(name)))
    );

    $('check').addEventListener('click', async () => {
        const out = $('check-list');
        panel.checking = true;
        $('check').disabled = true;
        $('check').textContent = 'Wird geprüft …';
        out.hidden = true;
        let items;
        try {
            const r = await boothPrinter.post('check.php', {
                photo: chosen('check-photo'),
                print: chosen('check-print')
            });
            items = r.ok ? r.items : null;
        } catch {
            items = null;
        }
        out.textContent = '';
        (items || [{ ok: false, label: 'Event-Check', text: 'keine Antwort' }]).forEach((i) => {
            const li = document.createElement('li');
            li.dataset.ok = i.ok ? '1' : '0';
            li.dataset.check = i.id || '';
            li.textContent = i.label + ': ' + i.text;
            out.appendChild(li);
        });
        out.hidden = false;
        // The next test photo or print is chosen again.
        chosen('check-photo', false);
        chosen('check-print', false);
        panel.checking = false;
        $('check').disabled = false;
        $('check').textContent = 'Prüfen';
    });

    // --- every answer ---

    document.addEventListener('booth-panel', (ev) => {
        const page = ev.detail;
        panel.connected = page.connected;
        // FR-12c.23: nothing can be changed from what is not current.
        $('controls').disabled = !page.connected;
        $('ask-yes').disabled = !page.connected;
        const data = page.answer && page.answer.operator_panel;
        if (!page.connected || !data) {
            renderTabs();
            return;
        }
        panel.data = data;
        panel.waiting = data.problems.some((p) => p.id === 'print');
        renderTabs();
        renderHeader(page);
        renderSettings();
        renderRest();
    });
    renderTabs();
})();
