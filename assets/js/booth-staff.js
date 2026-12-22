/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals boothDecision boothPrint csrf photoboothTools */
/* exported boothStaff */

// Standalone mode (FSD §12d): "Personal" on the booth screen while a printer problem waits, the number
// pad, and the staff view with the problem at hand. The server decides what is open
// (api/booth/staff.php); this page keeps only the key it gave for this problem, in memory.
const boothStaff = (function () {
    const DIGITS = 6;
    const VIEW_MS = 1000;
    const IDLE_MS = 60000; // T_staff_idle (Appendix A)
    const MESSAGE_MS = 6000;
    const SUPPLY = {
        paper: { button: 'Papier nachgefüllt', entry: 'Blatt im Papierfach', fallback: 18 },
        prints: { button: 'Farbkassette gewechselt', entry: 'Drucke auf der Farbkassette', fallback: 56 }
    };

    const api = {
        // 'copy' | 'queue' | null: what the server offers to resolve (FR-12d.2).
        offer: null,
        // 'closed' | 'pad' | 'view'
        mode: 'closed'
    };
    let root = null;
    let key = '';
    let digits = '';
    let sending = false;
    let problem = null;
    let supplies = {};
    let entry = null; // { kind, value }
    let confirming = null; // { decision, via } or { release: true }
    let lastInput = 0;
    let inputSeen = false;
    let messageTimer = null;
    // Counts openings: an answer that belongs to an earlier one must not close or fill this one.
    let opening = 0;
    let viewing = false;

    // FR-12d.10: the admin panel's theme colours, as upstream's dialogs use them (assets/sass/components/_modal.scss).
    const css = `
[data-booth-staff] { font-family: inherit; box-sizing: border-box; }
[data-booth-staff][hidden], [data-booth-staff] [hidden] { display: none !important; }
#booth-staff-open, #booth-staff button { border: 0; border-radius: 1vh; background: var(--modal-button-background);
  color: var(--modal-button-color); font: inherit; font-weight: 600; cursor: pointer; }
#booth-staff-open { position: fixed; right: 3vh; bottom: 3vh; z-index: 2147483647; min-width: 20vh; min-height: 9vh;
  padding: 0 4vh; font-size: 3.4vh; }
#booth-staff { position: fixed; inset: 0; z-index: 2147483647; display: flex; align-items: center; justify-content: center;
  padding: 3vh; background: color-mix(in srgb, var(--primary-color), #000 60%); font-size: 3.2vh; line-height: 1.35;
  text-align: center; user-select: none; }
#booth-staff .bs-box { box-sizing: border-box; width: 100%; max-width: 116vh; max-height: 94vh; overflow: auto;
  display: flex; flex-direction: column; gap: 2.4vh; padding: 4vh; background: var(--modal-background);
  color: var(--modal-color); }
#booth-staff .bs-title { margin: 0; color: inherit; font-size: 4.6vh; font-weight: 700; line-height: 1.2; }
#booth-staff button { min-height: 10vh; padding: 1vh 2vh; }
#booth-staff button:active { background: var(--modal-button-focus-background); }
#booth-staff button:disabled { opacity: .5; }
#booth-staff .bs-quiet { background: var(--secondary-color); }
#booth-staff .bs-row { display: flex; gap: 2vh; }
#booth-staff .bs-row > * { flex: 1; }
#booth-staff .bs-pad { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1.6vh; width: 66vh;
  max-width: 100%; margin: 0 auto; }
#booth-staff .bs-dots { display: flex; justify-content: center; gap: 2.4vh; }
#booth-staff .bs-dots i { width: 3vh; height: 3vh; border: 2px solid var(--primary-color); border-radius: 50%; }
#booth-staff .bs-dots i.on { background: var(--primary-color); }
#booth-staff .bs-message { min-height: 1.35em; margin: 0; color: var(--error-color); font-weight: 600; }
#booth-staff .bs-value { align-self: center; font-size: 6vh; font-weight: 700; }
#booth-staff p { margin: 0; }`;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    function button(name, text, className, onClick) {
        const b = el('button', className, text);
        b.type = 'button';
        b.dataset.bs = name;
        b.disabled = sending;
        b.addEventListener('click', onClick);
        return b;
    }

    function row(...nodes) {
        const r = el('div', 'bs-row');
        r.append(...nodes);
        return r;
    }

    async function post(body) {
        const r = await fetch(environment.publicFolders.api + '/booth/staff.php', {
            method: 'POST',
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...body, key, csrf: csrf.token })
        });
        return r.json();
    }

    let message = '';
    function say(text) {
        message = text;
        clearTimeout(messageTimer);
        if (text) {
            messageTimer = setTimeout(() => {
                message = '';
                render();
            }, MESSAGE_MS);
        }
    }

    // --- open and close ---

    function open() {
        opening++;
        lastInput = Date.now();
        digits = '';
        say('');
        api.mode = 'pad';
        render();
    }

    api.close = function () {
        if (api.mode === 'closed') {
            return;
        }
        opening++;
        if (key) {
            post({ op: 'close' }).catch(() => undefined);
        }
        api.mode = 'closed';
        key = '';
        digits = '';
        problem = null;
        entry = null;
        confirming = null;
        say('');
        render();
    };

    // --- number pad ---

    async function digit(d) {
        if (sending || digits.length >= DIGITS) {
            return;
        }
        digits += d;
        say('');
        render();
        if (digits.length < DIGITS) {
            return;
        }
        const pin = digits;
        const mine = opening;
        sending = true;
        render();
        try {
            const r = await post({ op: 'pin', pin });
            if (mine !== opening) {
                return;
            }
            if (r.ok) {
                key = r.key;
                await view();
            } else if (r.error === 'locked') {
                say('Gesperrt – noch ' + Math.ceil(r.wait / 60) + ' min');
            } else if (r.error === 'wrong') {
                say('Falsche PIN');
            } else {
                api.close();
            }
        } catch (e) {
            photoboothTools.console.log('booth staff: ' + e);
            say('Nicht möglich');
        } finally {
            digits = '';
            sending = false;
            render();
        }
    }

    function padBox() {
        const box = el('div', 'bs-box');
        box.append(el('h2', 'bs-title', 'PIN eingeben'));
        const dots = el('div', 'bs-dots');
        for (let i = 0; i < DIGITS; i++) {
            dots.append(el('i', i < digits.length ? 'on' : ''));
        }
        const pad = el('div', 'bs-pad');
        ['1', '2', '3', '4', '5', '6', '7', '8', '9'].forEach((d) =>
            pad.append(button('digit-' + d, d, '', () => digit(d)))
        );
        pad.append(
            button('cancel', 'Abbrechen', 'bs-quiet', api.close),
            button('digit-0', '0', '', () => digit('0')),
            button('back', 'Löschen', 'bs-quiet', () => {
                digits = digits.slice(0, -1);
                render();
            })
        );
        const note = el('p', 'bs-message', message);
        note.dataset.bs = 'message';
        box.append(dots, note, pad);
        return box;
    }

    // --- staff view ---

    async function view() {
        const mine = opening;
        const input = inputSeen;
        inputSeen = false;
        const r = await post({ op: 'view', input });
        if (mine !== opening) {
            return;
        }
        if (!r.ok) {
            // Solved, decided on the phone, or closed by the server.
            api.close();
            return;
        }
        problem = r.problem;
        supplies = r.supplies;
        api.mode = 'view';
        render();
    }

    async function send(body) {
        if (sending) {
            return;
        }
        sending = true;
        render();
        try {
            const r = await post(body);
            if (r.ok) {
                entry = null;
                confirming = null;
            } else if (r.prompt) {
                // The evidence changed since the question: ask the right one (FR-12b.40).
                confirming = { decision: 'foto-fehlt', prompt: r.prompt };
            } else if (r.decided) {
                confirming = null;
                say('Bereits entschieden: ' + (boothDecision.TEXT[r.decided] || ''));
            } else if (r.error !== 'no-problem' && r.error !== 'closed') {
                confirming = null;
                say('Nicht möglich');
            }
        } catch (e) {
            photoboothTools.console.log('booth staff: ' + e);
            say('Nicht möglich');
        } finally {
            sending = false;
            render();
        }
        await view().catch(() => undefined);
    }

    const copyLabel = () => 'Kopie ' + problem.k + ' von ' + problem.n;

    function question(text, yes, no, onYes) {
        const p = el('p', '', text);
        p.dataset.bs = 'question';
        return [
            p,
            row(
                button('yes', yes, '', onYes),
                button('no', no, 'bs-quiet', () => {
                    confirming = null;
                    render();
                })
            )
        ];
    }

    function entryNodes() {
        const step = (by) => () => {
            entry.value = Math.min(999, Math.max(0, entry.value + by));
            render();
        };
        const value = el('div', 'bs-value', String(entry.value));
        value.dataset.bs = 'value';
        return [
            el('p', '', SUPPLY[entry.kind].entry),
            row(button('minus', '−', '', step(-1)), value, button('plus', '+', '', step(1))),
            row(
                button('save', 'Speichern', '', () => send({ op: 'supply', kind: entry.kind, value: entry.value })),
                button('no', 'Abbrechen', 'bs-quiet', () => {
                    entry = null;
                    render();
                })
            )
        ];
    }

    function supplyRow() {
        return row(
            ...Object.keys(SUPPLY).map((kind) =>
                button(kind, SUPPLY[kind].button, '', () => {
                    entry = { kind, value: (supplies.defaults || {})[kind] ?? SUPPLY[kind].fallback };
                    render();
                })
            )
        );
    }

    function decisionNodes() {
        if (problem.kind === 'queue') {
            return [
                button('release', 'Warteschlange freigeben', '', () => {
                    confirming = { release: true };
                    render();
                })
            ];
        }
        const ask = (decision, prompt) => () => {
            confirming = { decision, prompt };
            render();
        };
        const T = boothDecision.TEXT;
        return problem.mismatch
            ? [button('behoben', T.behoben, '', ask('behoben', 'behoben'))]
            : [
                  row(
                      button('foto-da', T['foto-da'], '', ask('foto-da', 'foto-da')),
                      button('foto-fehlt', T['foto-fehlt'], '', ask('foto-fehlt', problem.prompt || 'confirm'))
                  )
              ];
    }

    function viewBox() {
        const box = el('div', 'bs-box');
        const title = el('h2', 'bs-title', problem.text);
        title.dataset.bs = 'problem';
        box.append(title);
        if (problem.hint) {
            const hint = el('p', '', problem.hint);
            hint.dataset.bs = 'hint';
            box.append(hint);
        }
        if (message) {
            const note = el('p', 'bs-message', message);
            note.dataset.bs = 'message';
            box.append(note);
        }
        if (entry) {
            box.append(...entryNodes());
        } else if (confirming && confirming.release) {
            box.append(
                ...question(
                    'Warteschlange freigeben? Aufträge, die noch in der Warteschlange stehen, werden gelöscht.',
                    'Bestätigen',
                    'Abbrechen',
                    () => send({ op: 'release' })
                )
            );
        } else if (confirming) {
            const p = boothDecision.PROMPTS[confirming.prompt](copyLabel());
            const { decision } = confirming;
            const { request, k } = problem;
            box.append(
                ...question(p.text, p.yes, p.no, () => send({ op: 'decide', decision, request, copy: k, via: p.via }))
            );
        } else {
            box.append(supplyRow(), ...decisionNodes(), button('close', 'Schließen', 'bs-quiet', api.close));
        }
        return box;
    }

    // --- drawing ---

    function build() {
        const style = document.createElement('style');
        style.textContent = css;
        document.head.appendChild(style);
        api.button = el('button', '', 'Personal');
        api.button.id = 'booth-staff-open';
        api.button.type = 'button';
        api.button.dataset.boothStaff = '';
        api.button.hidden = true;
        api.button.addEventListener('click', open);
        root = el('div');
        root.id = 'booth-staff';
        root.dataset.boothStaff = '';
        root.hidden = true;
        document.body.append(api.button, root);
        ['pointerdown', 'keydown'].forEach((type) =>
            root.addEventListener(type, () => {
                lastInput = Date.now();
                inputSeen = true;
            })
        );
    }

    // On the print screen for a copy; for the stopped queue, which shows no print screen, on the idle
    // start screen (FR-12d.2).
    function wanted() {
        return (api.offer === 'copy' && boothPrint.isOpen()) || (api.offer === 'queue' && boothPrint.idleStart());
    }

    let drawn = '';
    function render() {
        api.button.hidden = api.mode !== 'closed' || !wanted();
        root.hidden = api.mode === 'closed';
        // Above the print screen, which has the highest z-index too: later in the page wins.
        if (!(api.button.hidden && root.hidden) && document.body.lastElementChild !== root) {
            document.body.append(api.button, root);
        }
        // Drawn again only when something changed, so a press is never lost to a redraw.
        const now = JSON.stringify([api.mode, digits, message, sending, problem, supplies, entry, confirming]);
        if (now === drawn) {
            return;
        }
        drawn = now;
        root.replaceChildren(...(api.mode === 'pad' ? [padBox()] : api.mode === 'view' ? [viewBox()] : []));
    }

    function tick() {
        if (api.mode === 'closed') {
            return;
        }
        // FR-12d.7
        if (Date.now() - lastInput > IDLE_MS) {
            api.close();
            return;
        }
        if (api.mode === 'view' && !sending && !viewing) {
            viewing = true;
            view()
                .catch((e) => photoboothTools.console.log('booth staff: ' + e))
                .finally(() => {
                    viewing = false;
                });
        }
    }

    api.start = function () {
        build();
        document.addEventListener('booth-state', (ev) => {
            const panel = (ev.detail && ev.detail.panel) || {};
            api.offer = panel.kiosk ? panel.staff || null : null;
            if (!api.offer && api.mode === 'pad') {
                api.close();
            }
            render();
        });
        setInterval(tick, VIEW_MS);
    };

    return api;
})();

$(function () {
    boothStaff.start();
});
