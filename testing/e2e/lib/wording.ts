// Wording walks (T-7-q FR-7.3, T-12b-ai FR-12b.9): every text the guest print
// screen or the printer status page shows must come from FSD Appendix B / C.
// The appendices are read from the FSD itself (mounted at /work/fsd.md), so a
// wording change there is a change here.
import { readFileSync } from 'node:fs';
import type { Page } from '@playwright/test';

const FSD = process.env.BOOTH_FSD ?? '/work/fsd.md';

/** Annotations in the appendix that stand for text the page fills in. */
const PLACEHOLDERS = new Set(['text', 'photo', 'hint', 'raw CUPS message', 'address', 'SMTP error']);
/** Annotations that give displayed alternatives (German), by annotation → the displayed text; all others are notes. */
const ALTERNATIVES: Record<string, string> = {
    '1 Druck': '1 Druck',
    '· läuft / · abgebrochen': 'läuft / abgebrochen',
    'for `0x0A`: Behoben – nochmal drucken, FR-5.18': 'Behoben – nochmal drucken',
};

export type Catalog = { patterns: RegExp[]; words: Set<string> };

/** Stands for an optional " · <alternative>" ending until patternSource() turns it into a group. */
const OPTIONAL_END = '\u0001';
const escape = (s: string) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const wordsOf = (s: string) => s.toLowerCase().match(/[\p{L}_]+/gu) ?? [];

/** One appendix text (no annotations left) → a regexp source; k, N, n, P, F and hh:mm:ss are numbers. */
function patternSource(text: string): string {
    return text
        .split(/(\.\+|hh:mm:ss|\u0001)/)
        .map((part) => {
            if (part === '.+') return '.+';
            if (part === OPTIONAL_END) return '(?: · (?:läuft|abgebrochen))?';
            if (part === 'hh:mm:ss') return '\\d\\d:\\d\\d:\\d\\d';
            return escape(part).replace(/(^|[\s(])([kNnPF])(?=$|[\s)])/g, '$1\\d+');
        })
        .join('');
}

/** The table cells of Appendix B and C that hold displayed text, by column header. */
function textCells(md: string): string[] {
    const start = md.indexOf('## Appendix B');
    const end = md.indexOf('## Appendix D');
    const lines = md.slice(start, end).split('\n');
    const cells: string[] = [];
    let columns: number[] = [];
    for (let i = 0; i < lines.length; i++) {
        const line = lines[i].trim();
        if (!line.startsWith('|')) {
            columns = [];
            continue;
        }
        const row = line.slice(1, -1).split(' | ').map((c) => c.trim());
        if (/^\|[-| ]+\|$/.test(line)) continue;
        if (columns.length === 0) {
            columns = row.map((h, j) => (['Text', 'Guest text', 'Staff hint'].includes(h) ? j : -1)).filter((j) => j >= 0);
            continue;
        }
        for (const j of columns) if (row[j]) cells.push(row[j]);
    }
    return cells;
}

export function catalog(path = FSD): Catalog {
    const patterns: RegExp[] = [];
    const words = new Set<string>();
    for (const raw of textCells(readFileSync(path, 'utf8'))) {
        // *(…)*: a placeholder, a displayed alternative, or a note about the text (English, dropped).
        const alternatives: string[] = [];
        const cell = raw
            .replace(/\*\(([^*]*)\)\*/g, (_, inner: string) => {
                const key = inner.trim();
                if (PLACEHOLDERS.has(key)) return '.+';
                if (!ALTERNATIVES[key]) return '';
                alternatives.push(...ALTERNATIVES[key].split(' / '));
                // "· läuft / · abgebrochen": an optional ending of the text before it.
                return key.startsWith('·') ? OPTIONAL_END : '';
            })
            .replace(/\s+\u0001/g, OPTIONAL_END)
            .replace(/\*([^*]+)\*/g, '$1')
            .replace(/`/g, '')
            .replace(/\s+/g, ' ')
            .trim();
        for (const w of wordsOf(cell + ' ' + alternatives.join(' '))) words.add(w);
        const variants = new Set<string>([cell, ...alternatives]);
        for (const sep of [' · ', ' / ', '; ']) {
            for (const v of [...variants]) for (const part of v.split(sep)) variants.add(part.trim());
        }
        // A variant that is only a placeholder (the raw CUPS message) would match anything.
        for (const v of variants) if (/\p{L}/u.test(v.replace(/\.\+/g, ''))) patterns.push(new RegExp('^' + patternSource(v) + '$'));
    }
    return { patterns, words };
}

export type Finding = { text: string; unknown: string[] };

/**
 * Strings that are neither an appendix text (with its placeholders filled in)
 * nor made only of appendix words (a text put together from two entries, e.g.
 * "Kopie 1 von 2" next to a stage). Numbers, times and punctuation pass.
 */
export function check(strings: Iterable<string>, cat: Catalog): Finding[] {
    const out: Finding[] = [];
    for (const s of strings) {
        const text = s.replace(/\s+/g, ' ').trim();
        if (!/\p{L}/u.test(text)) continue;
        if (cat.patterns.some((p) => p.test(text))) continue;
        const unknown = wordsOf(text).filter((w) => !cat.words.has(w));
        if (unknown.length) out.push({ text, unknown: [...new Set(unknown)] });
    }
    return out;
}

/**
 * Collect every text shown inside `root` (CSS selector) from now on, on every
 * DOM change, across page loads: own text of each visible element, button
 * labels, input placeholders. The raw CUPS / backend message ([data-bp="raw"])
 * is left out (FR-7.6, FR-12b.26: it may be English).
 */
export async function collectTexts(page: Page, root: string): Promise<() => Promise<string[]>> {
    const seen = new Set<string>();
    const name = '__bpWording' + Math.random().toString(36).slice(2, 8);
    await page.exposeFunction(name, (texts: string[]) => {
        for (const t of texts) seen.add(t);
    });
    const script = `(() => {
        const send = window[${JSON.stringify(name)}];
        const root = ${JSON.stringify(root)};
        let queued = false;
        const snap = () => {
            queued = false;
            const out = [];
            for (const top of document.querySelectorAll(root)) {
                for (const el of [top, ...top.querySelectorAll('*')]) {
                    if (el.closest('[data-bp="raw"]')) continue;
                    if (!el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) continue;
                    let own = '';
                    for (const n of el.childNodes) if (n.nodeType === 3) own += n.textContent;
                    if (own.trim()) out.push(own.trim());
                    if (el.placeholder) out.push(el.placeholder);
                }
            }
            if (out.length) send(out);
        };
        const start = () => {
            new MutationObserver(() => { if (!queued) { queued = true; setTimeout(snap, 30); } })
                .observe(document.documentElement, { subtree: true, childList: true, characterData: true, attributes: true });
            snap();
        };
        if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
    })()`;
    await page.addInitScript(script);
    await page.evaluate(script);
    return async () => [...seen];
}
