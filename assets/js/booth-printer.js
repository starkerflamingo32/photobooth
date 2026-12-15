/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals boothPrinterConfig */

// Printer status page (FSD §12b): polls booth-printd's state, shows it in
// full and sends the operator's decisions. Texts: Appendix B (from the
// server's `screen`) and Appendix C.
(function () {
    const POLL_MS = 500; // T_ui 2 s (Appendix A)
    const TIMEOUT_MS = 1500; // a poll slower than this counts as no connection (FR-12b.7)
    const cfg = boothPrinterConfig;
    const $ = (name) => document.querySelector('[data-bp="' + name + '"]');

    const DECISION_TEXT = {
        'foto-da': 'Foto ist da',
        'foto-fehlt': 'Foto fehlt',
        behoben: 'Behoben – nochmal drucken'
    };

    const PROMPTS = {
        'foto-da': (c) => ({
            text: c + ': Foto ist da – bestätigen?',
            yes: 'Bestätigen',
            no: 'Abbrechen',
            via: 'confirm'
        }),
        behoben: (c) => ({
            text: c + ': Behoben – nochmal drucken?',
            yes: 'Bestätigen',
            no: 'Abbrechen',
            via: 'confirm'
        }),
        confirm: (c) => ({
            text: c + ': Foto fehlt – nochmal drucken?',
            yes: 'Bestätigen',
            no: 'Abbrechen',
            via: 'confirm'
        }),
        // FR-12b.22, FR-12b.23
        'power-cycle': () => ({
            text: 'Der Drucker hat das Foto vielleicht noch und druckt es nach dem Beheben. Bitte Drucker aus- und wieder einschalten.',
            yes: 'Drucker wurde aus- und eingeschaltet – Foto fehlt bestätigen',
            no: 'Abbrechen',
            via: 'power-cycle'
        }),
        // FR-12b.40, FR-12b.41
        wait: () => ({
            text: 'Hat der Drucker wirklich nicht gedruckt? Nach dem Beheben druckt er das Foto oft erst nach bis zu 20 Sekunden von selbst. Bitte 20 Sekunden warten.',
            yes: 'Trotzdem senden',
            no: 'Abbrechen und warten',
            via: 'wait'
        })
    };

    const page = {
        connected: false,
        state: null,
        // The open confirmation: { request, k, decision, via }.
        confirm: null,
        sending: false,
        // A decision this page sent, so it does not report it as "Bereits entschieden".
        sent: null,
        // The open count entry: 'paper' | 'prints' (FR-8.3, FR-8.11).
        entry: null,
        // The queue release confirmation is open (FR-12b.43).
        releaseConfirm: false,
        // The mail recipient entry is open (FR-8c.22).
        mailToEntry: false,
        // The settings section is open (FR-12b.44); closed on every load (FR-12b.45).
        settings: false,
        // The threshold entry is open (FR-8.18).
        thresholdEntry: false,
        notices: []
    };

    // Appendix C: counter card and entry (FR-8.3, FR-8.9, FR-8.11).
    const SUPPLY = {
        paper: { label: 'Papier', unit: () => 'Blatt', entry: 'Blatt im Papierfach' },
        prints: {
            label: 'Farbkassette',
            unit: (n) => (n === 1 ? 'Druck' : 'Drucke'),
            entry: 'Drucke auf der Farbkassette'
        }
    };

    let browserId = '';
    try {
        browserId = localStorage.getItem('boothPrinterBrowser') || '';
        if (!browserId) {
            browserId = 'b-' + Math.random().toString(36).slice(2, 10);
            localStorage.setItem('boothPrinterBrowser', browserId);
        }
    } catch {
        browserId = 'b-' + Math.random().toString(36).slice(2, 10);
    }

    function hms(t) {
        return new Date(t * 1000).toLocaleTimeString('de-DE', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit'
        });
    }

    function show(name, text) {
        const el = $(name);
        if (text === undefined) {
            el.hidden = false;
            return;
        }
        el.textContent = text || '';
        el.hidden = !text;
    }

    function current() {
        const r = page.state && page.state.request;
        if (!r || !r.copies.length || r.phase === 'finished') {
            return null;
        }
        return { r, c: r.copies[r.copies.length - 1] };
    }

    function waiting(cur) {
        return Boolean(cur && (cur.c.stage === 'ERROR' || cur.c.stage === 'AWAIT_OPERATOR'));
    }

    function copyLabel(cur) {
        return 'Kopie ' + cur.c.k + ' von ' + cur.r.n;
    }

    // Query results as the evidence list shows them (FR-12b.28); no-answer runs become one period,
    // and so does a run of equal answers ("hh:mm:ss–hh:mm:ss Drucker bereit (Idle)").
    function evidenceItems(evidence) {
        const items = [];
        let gap = null;
        let same = null;
        const flushSame = () => {
            if (same) {
                items.push(hms(same.from) + (same.to > same.from ? '–' + hms(same.to) : '') + ' ' + same.text);
                same = null;
            }
        };
        const flush = () => {
            flushSame();
            if (gap) {
                items.push(
                    'Drucker antwortet nicht ' +
                        hms(gap.from) +
                        (gap.to > gap.from ? '–' + hms(gap.to) : '') +
                        (gap.why ? ' (' + gap.why + ')' : '')
                );
                gap = null;
            }
        };
        evidence.forEach((e) => {
            const [kind, ...rest] = e.text.split(': ');
            const detail = rest.join(': ');
            if (e.source === 'printer-query' && kind === 'no-answer') {
                flushSame();
                gap = gap ? { ...gap, to: e.t } : { from: e.t, to: e.t, why: detail };
                return;
            }
            let text = e.text;
            if (e.source === 'printer-query') {
                text =
                    { printing: 'Drucker druckt', idle: 'Drucker bereit (Idle)', error: 'Druckerfehler' }[kind] || kind;
                if (detail) {
                    text += ': ' + detail;
                }
                if (same && same.text === text && !gap) {
                    same.to = e.t;
                    return;
                }
                flush();
                same = { from: e.t, to: e.t, text };
                return;
            }
            flush();
            items.push(hms(e.t) + ' ' + text);
        });
        flush();
        return items;
    }

    function queryLine(s, cur) {
        if (!waiting(cur)) {
            return '';
        }
        const ev = cur.c.evidence.filter((e) => e.source === 'printer-query');
        const last = ev[ev.length - 1];
        if (s.query.outcome === 'printed') {
            const idle = ev.filter((e) => e.text.startsWith('idle')).pop();
            return 'Drucker hat gedruckt (' + hms(idle ? idle.t : last.t) + ')';
        }
        if (s.query.outcome === 'nothing-printed') {
            return 'Drucker meldet keinen Druck – Foto vermutlich verloren';
        }
        if (!last) {
            return '';
        }
        if (last.text.startsWith('printing')) {
            return 'Drucker druckt gerade …';
        }
        if (last.text.startsWith('no-answer')) {
            return 'Drucker antwortet nicht – neuer Versuch …';
        }
        return '';
    }

    function decidedLine(cur) {
        if (!cur || waiting(cur) || !cur.c.decision) {
            return '';
        }
        const d = cur.c.decision;
        if (cur.c.decision_source === 'printer-query') {
            return d === 'foto-da'
                ? 'Automatisch entschieden: Foto ist da – Drucker hat gedruckt (' +
                      hms(cur.c.decisions[cur.c.decisions.length - 1].t) +
                      ')'
                : 'Automatisch entschieden: Foto fehlt – Drucker meldet keinen Druck';
        }
        const mine = page.sent && page.sent.request === cur.r.id && page.sent.k === cur.c.k && page.sent.decision === d;
        return (mine ? 'Entschieden: ' : 'Bereits entschieden: ') + DECISION_TEXT[d];
    }

    function renderHistory(history) {
        const list = $('history');
        list.textContent = '';
        if (!history.length) {
            const li = document.createElement('li');
            li.textContent = 'Noch keine';
            list.appendChild(li);
            return;
        }
        history
            .slice()
            .reverse()
            .forEach((h) => {
                const li = document.createElement('li');
                const status = h.cancelled ? ' · abgebrochen' : h.finished ? '' : ' · läuft';
                li.textContent =
                    hms(h.created_at) +
                    ' ' +
                    h.photo +
                    ': ' +
                    h.requested +
                    ' bestellt · ' +
                    h.printed +
                    ' gedruckt · ' +
                    h.failed +
                    ' fehlgeschlagen' +
                    status;
                (h.decisions || []).forEach((d) => {
                    const sub = document.createElement('div');
                    sub.className = 'bp-muted';
                    sub.textContent =
                        hms(d.t) +
                        ' Kopie ' +
                        d.k +
                        ': ' +
                        DECISION_TEXT[d.decision] +
                        (d.source === 'printer-query' ? ' (automatisch)' : ' (Bedienung)');
                    li.appendChild(sub);
                });
                list.appendChild(li);
            });
    }

    function renderSupplies(s) {
        const sup = s.supplies || {};
        ['paper', 'prints'].forEach((kind) => {
            const n = sup[kind];
            const t = SUPPLY[kind];
            // FR-8.7: never set since installation.
            $(kind).textContent = t.label + ': ' + (Number.isInteger(n) ? n + ' ' + t.unit(n) : 'unbekannt');
        });
        // FR-8.2, FR-8.4: wording from the server (Appendix B "Information").
        const warn = $('supply-warnings');
        warn.textContent = '';
        page.notices.forEach((text) => {
            const div = document.createElement('div');
            div.textContent = text;
            warn.appendChild(div);
        });
        warn.hidden = !page.notices.length;
        warn.dataset.level = page.notices.some((t) => t.includes('laut Zähler leer')) ? 'empty' : 'low';

        const entry = $('entry');
        entry.hidden = !page.entry;
        $('supply-buttons').hidden = Boolean(page.entry);
        document.querySelectorAll('[data-supply]').forEach((b) => {
            b.disabled = !page.connected;
        });
        $('entry-save').disabled = !page.connected || page.sending;

        // FR-8.10: "Blatt verbraucht?" while the request is unfinished; FR-8.17: the resend does not wait.
        const q = sup.sheet_question;
        $('sheet').hidden = !q;
        if (q) {
            $('sheet').dataset.request = q.request;
            $('sheet').dataset.k = String(q.k);
            $('sheet-detail').textContent = 'Kopie ' + q.k + ' von ' + q.n + ', Foto fehlt um ' + hms(q.t);
            document.querySelectorAll('[data-sheet]').forEach((b) => {
                b.disabled = !page.connected || page.sending;
            });
        }
    }

    function openEntry(kind) {
        const sup = (page.state && page.state.supplies) || {};
        page.entry = kind;
        $('entry-label').textContent = SUPPLY[kind].entry;
        // FR-8.3, FR-8.11: a full tray / cassette offered.
        $('entry-value').value = String((sup.defaults || {})[kind] ?? (kind === 'paper' ? 18 : 56));
        render();
        $('entry-value').focus();
    }

    async function saveEntry(ev) {
        ev.preventDefault();
        const kind = page.entry;
        const value = $('entry-value').valueAsNumber;
        if (!kind || page.sending || !Number.isInteger(value) || value < 0 || value > 999) {
            return;
        }
        page.sending = true;
        render();
        try {
            const r = await post('supplies.php', { kind, value });
            if (r.ok) {
                page.entry = null;
            }
        } finally {
            page.sending = false;
            await poll();
        }
    }

    async function answerSheet(used) {
        const box = $('sheet');
        if (box.hidden || page.sending) {
            return;
        }
        page.sending = true;
        render();
        try {
            await post('sheet.php', { request: box.dataset.request, copy: Number(box.dataset.k), used });
        } finally {
            page.sending = false;
            await poll();
        }
    }

    function renderConfirm(cur) {
        const box = $('confirm');
        const c = page.confirm;
        if (!c || !cur || cur.r.id !== c.request || cur.c.k !== c.k || !waiting(cur)) {
            page.confirm = null;
            box.hidden = true;
            $('choices').hidden = false;
            return;
        }
        const p = PROMPTS[c.prompt](copyLabel(cur));
        $('confirm-text').textContent = p.text;
        $('confirm-yes').textContent = p.yes;
        $('confirm-no').textContent = p.no;
        c.via = p.via;
        box.hidden = false;
        $('choices').hidden = true;
    }

    function render() {
        const s = page.state;
        show('offline', page.connected ? '' : 'Keine Verbindung zur Booth');
        // FR-12b.7: what is still shown is not current.
        document.querySelector('.bp').classList.toggle('bp--offline', !page.connected);
        const card = $('current');
        if (!s) {
            return;
        }
        // FR-12b.19: the startup check found FAST_RETURN 0 missing (NFR-13.4).
        show(
            'fast-return',
            s.service && s.service.fast_return === 'missing'
                ? 'Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt'
                : ''
        );
        const cur = current();
        const screen = page.screen;
        card.dataset.tone = screen ? screen.tone : '';
        show('stage', screen ? screen.text : 'Kein Druckauftrag');
        show('copies', cur && cur.r.n > 1 ? copyLabel(cur) : '');
        // FR-12b.26: the full CUPS error text with guest text and staff hint.
        show('raw', cur && cur.c.stage === 'ERROR' ? cur.c.error : '');
        show('hint', screen ? screen.hint : '');
        show('queue', s.cups.queue_stopped ? 'Druckwarteschlange angehalten' : '');
        // FR-6.18, FR-12b.43: release a stopped queue no copy waits on, after a confirmation.
        const canRelease = page.connected && Boolean(s.cups.release);
        if (!canRelease) {
            page.releaseConfirm = false;
        }
        $('release').hidden = !canRelease || page.releaseConfirm;
        $('release-confirm').hidden = !(canRelease && page.releaseConfirm);
        $('release-yes').disabled = page.sending;
        show('query', queryLine(s, cur));
        // FR-12b.27
        show('message', cur && cur.c.last_message ? 'Letzte Druckermeldung: ' + cur.c.last_message : '');
        show('decided', decidedLine(cur));

        // FR-12b.4, FR-12b.30: decisions only while a copy waits and the data is current.
        const canDecide = page.connected && waiting(cur);
        $('decide').hidden = !canDecide;
        // What "Foto fehlt" will ask for, from the last poll (FR-12b.22, FR-12b.40).
        $('decide').dataset.prompt = (canDecide && s.query.prompt) || '';
        if (canDecide) {
            document.querySelectorAll('[data-choice]').forEach((b) => {
                const offered = cur.c.media_mismatch ? b.dataset.choice === 'behoben' : b.dataset.choice !== 'behoben';
                b.hidden = !offered;
                b.disabled = page.sending;
            });
            $('confirm-yes').disabled = page.sending;
            renderConfirm(cur);
        } else {
            page.confirm = null;
            $('confirm').hidden = true;
        }

        const evItems = cur && waiting(cur) ? evidenceItems(cur.c.evidence) : [];
        $('evidence-card').hidden = !evItems.length;
        const list = $('evidence');
        list.textContent = '';
        evItems.forEach((t) => {
            const li = document.createElement('li');
            li.textContent = t;
            list.appendChild(li);
        });

        const sw = $('auto-resume');
        sw.setAttribute('aria-pressed', s.auto_resume ? 'true' : 'false');
        sw.textContent = 'Automatisch fortsetzen: ' + (s.auto_resume ? 'an' : 'aus');
        sw.disabled = !page.connected;
        renderMail(s.mail);
        renderSupplies(s);
        renderHistory(s.history || []);
        renderSettings(s);
    }

    // Settings section (FR-12b.44, FR-12b.45): threshold (FR-8.18) and the
    // supply mail switches (FR-8c.25, FR-8c.26); Appendix C.
    function renderSettings(s) {
        const toggle = $('settings-toggle');
        toggle.setAttribute('aria-expanded', page.settings ? 'true' : 'false');
        toggle.textContent = page.settings ? 'Einstellungen ▾' : 'Einstellungen ▸';
        $('settings').hidden = !page.settings;
        const sup = s.supplies || {};
        if (Number.isInteger(sup.low_threshold)) {
            $('threshold').textContent = 'Warnung „fast leer“ ab ' + sup.low_threshold + ' (Papier und Farbe)';
        }
        $('threshold-buttons').hidden = page.thresholdEntry;
        $('threshold-change').disabled = !page.connected;
        $('threshold-entry').hidden = !page.thresholdEntry;
        $('threshold-save').disabled = !page.connected || page.sending;
        const m = s.mail || {};
        [
            ['mail-low', 'E-Mail bei fast leer: ', m.low],
            ['mail-last', 'E-Mail bei letztem Blatt / Druck: ', m.last]
        ].forEach(([name, label, on]) => {
            const sw = $(name);
            sw.hidden = m.available === false;
            sw.setAttribute('aria-pressed', on === false ? 'false' : 'true');
            sw.textContent = label + (on === false ? 'aus' : 'an');
            sw.disabled = !page.connected;
        });
    }

    // Mail alerts (FSD §8c): switch and status (FR-8c.16, FR-8c.18, FR-8c.19; Appendix C).
    function renderMail(m) {
        const card = $('mail-card');
        card.hidden = !m || !m.available;
        if (card.hidden) {
            return;
        }
        const sw = $('mail-alerts');
        sw.setAttribute('aria-pressed', m.on ? 'true' : 'false');
        sw.textContent = 'E-Mail bei Druckerproblemen: ' + (m.on ? 'an' : 'aus');
        sw.disabled = !page.connected;
        show('mail-setup', m.configured ? '' : $('mail-setup').dataset.text);
        show('mail-to', m.configured && m.to ? 'E-Mail an ' + m.to + (m.to_set ? '' : ' (Absenderadresse)') : '');
        // FR-8c.22: change the recipient; empty = the sender address.
        $('mail-to-buttons').hidden = page.mailToEntry;
        $('mail-to-change').disabled = !page.connected;
        $('mail-to-entry').hidden = !page.mailToEntry;
        $('mail-to-save').disabled = !page.connected || page.sending;
        show('mail-sent', m.last_sent ? 'Zuletzt gesendet: ' + hms(m.last_sent) : '');
        show(
            'mail-waiting',
            m.waiting > 0 && m.next ? 'Nicht gesendet: ' + m.waiting + ' – neuer Versuch ' + hms(m.next) : ''
        );
        show('mail-error', m.waiting > 0 && m.last_error ? 'Fehler: ' + m.last_error : '');
    }

    async function post(path, body) {
        const r = await fetch(cfg.api + '/' + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...body, csrf: cfg.csrf, browser: browserId })
        });
        const data = await r.json().catch(() => ({ ok: false }));
        if (data.error === 'login') {
            window.location.href = cfg.menu;
        }
        return data;
    }

    function choose(decision) {
        const cur = current();
        if (!waiting(cur)) {
            return;
        }
        // FR-12b.25: nothing is sent on the first tap.
        const prompt = decision === 'foto-fehlt' ? page.state.query.prompt || 'power-cycle' : decision;
        page.confirm = { request: cur.r.id, k: cur.c.k, decision, prompt };
        render();
    }

    async function confirmYes() {
        const c = page.confirm;
        if (!c || page.sending) {
            return;
        }
        page.sending = true;
        render();
        try {
            const r = await post('decide.php', { decision: c.decision, request: c.request, copy: c.k, via: c.via });
            if (r.prompt) {
                // The evidence changed since the prompt was shown: ask again with the right one.
                page.confirm = { ...c, prompt: r.prompt };
            } else {
                page.confirm = null;
                if (r.ok) {
                    page.sent = { request: c.request, k: c.k, decision: c.decision };
                }
            }
        } finally {
            page.sending = false;
            await poll();
        }
    }

    async function poll() {
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), TIMEOUT_MS);
        try {
            const r = await fetch(cfg.api + '/state.php', {
                cache: 'no-store',
                credentials: 'same-origin',
                signal: ctrl.signal
            });
            const data = await r.json();
            if (!data.operator) {
                // FR-12b.2: without operator access the page shows nothing.
                window.location.href = cfg.menu;
                return;
            }
            page.connected = Boolean(data.ok && data.state);
            if (page.connected) {
                page.state = data.state;
                page.screen = data.screen;
                page.notices = data.supply_notices || [];
            }
            // FSD §16b, FR-16b.3: the laptop's mode next to the title.
            const mode = $('mode');
            const label = { event: 'Event-Modus', dev: 'Dev-Modus' }[data.mode] || '';
            mode.textContent = label;
            mode.hidden = label === '';
        } catch {
            page.connected = false;
        } finally {
            clearTimeout(timer);
        }
        render();
    }

    document
        .querySelectorAll('[data-choice]')
        .forEach((b) => b.addEventListener('click', () => choose(b.dataset.choice)));
    $('confirm-yes').addEventListener('click', confirmYes);
    $('confirm-no').addEventListener('click', () => {
        // FR-12b.23, FR-12b.41: closing sends nothing.
        page.confirm = null;
        render();
    });
    document
        .querySelectorAll('[data-supply]')
        .forEach((b) => b.addEventListener('click', () => openEntry(b.dataset.supply)));
    $('entry').addEventListener('submit', saveEntry);
    $('entry-cancel').addEventListener('click', () => {
        page.entry = null;
        render();
    });
    document
        .querySelectorAll('[data-sheet]')
        .forEach((b) => b.addEventListener('click', () => answerSheet(b.dataset.sheet === 'yes')));
    $('release-btn').addEventListener('click', () => {
        page.releaseConfirm = true;
        render();
    });
    $('release-no').addEventListener('click', () => {
        page.releaseConfirm = false;
        render();
    });
    $('release-yes').addEventListener('click', async () => {
        if (page.sending) {
            return;
        }
        page.sending = true;
        render();
        try {
            await post('release-queue.php', {});
        } finally {
            page.sending = false;
            page.releaseConfirm = false;
            await poll();
        }
    });
    $('mail-setup').dataset.text = $('mail-setup').textContent;
    $('mail-to-change').addEventListener('click', () => {
        const m = (page.state && page.state.mail) || {};
        page.mailToEntry = true;
        $('mail-to-value').value = m.to_set ? m.to : '';
        $('mail-to-invalid').hidden = true;
        render();
        $('mail-to-value').focus();
    });
    $('mail-to-cancel').addEventListener('click', () => {
        page.mailToEntry = false;
        render();
    });
    $('mail-to-entry').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        if (page.sending) {
            return;
        }
        page.sending = true;
        render();
        try {
            const r = await post('mail-to.php', { to: $('mail-to-value').value.trim() });
            $('mail-to-invalid').hidden = r.error !== 'invalid';
            if (r.ok) {
                page.mailToEntry = false;
            }
        } finally {
            page.sending = false;
            await poll();
        }
    });
    $('mail-alerts').addEventListener('click', async () => {
        if (!page.state || !page.state.mail) {
            return;
        }
        $('mail-alerts').disabled = true;
        await post('mail-alerts.php', { on: !page.state.mail.on });
        await poll();
    });
    $('settings-toggle').addEventListener('click', () => {
        page.settings = !page.settings;
        if (!page.settings) {
            page.thresholdEntry = false;
        }
        render();
    });
    $('threshold-change').addEventListener('click', () => {
        const sup = (page.state && page.state.supplies) || {};
        page.thresholdEntry = true;
        $('threshold-value').value = Number.isInteger(sup.low_threshold) ? String(sup.low_threshold) : '';
        $('threshold-invalid').hidden = true;
        render();
        $('threshold-value').focus();
    });
    $('threshold-cancel').addEventListener('click', () => {
        page.thresholdEntry = false;
        $('threshold-invalid').hidden = true;
        render();
    });
    $('threshold-entry').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        if (page.sending) {
            return;
        }
        // FR-8.19: booth-printd decides; the typed text goes as a number, or null when it is none.
        const typed = $('threshold-value').value.trim();
        const value = typed === '' || Number.isNaN(Number(typed)) ? null : Number(typed);
        page.sending = true;
        render();
        try {
            const r = await post('low-threshold.php', { value });
            $('threshold-invalid').hidden = r.error !== 'invalid';
            if (r.ok) {
                page.thresholdEntry = false;
            }
        } finally {
            page.sending = false;
            await poll();
        }
    });
    ['low', 'last'].forEach((which) => {
        $('mail-' + which).addEventListener('click', async () => {
            if (!page.state || !page.state.mail) {
                return;
            }
            $('mail-' + which).disabled = true;
            await post('supply-mails.php', { which, on: page.state.mail[which] === false });
            await poll();
        });
    });
    $('auto-resume').addEventListener('click', async () => {
        if (!page.state) {
            return;
        }
        $('auto-resume').disabled = true;
        await post('auto-resume.php', { on: !page.state.auto_resume });
        await poll();
    });

    poll();
    let busy = false;
    setInterval(async () => {
        if (busy) {
            return;
        }
        busy = true;
        try {
            await poll();
        } finally {
            busy = false;
        }
    }, POLL_MS);
})();
