// The booth's print service (booth-printd) as the tests see it: its state
// endpoint, the test reset, and its log as evidence. Upstream refs built for
// characterisation (§17.5) have no booth-printd; then everything here is a no-op.
import { expect, type TestInfo } from '@playwright/test';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';

export type BoothCopy = {
    k: number;
    job: number | null;
    stage: string | null;
    stage_since: number;
    cause: string | null;
    error: string | null;
    media_mismatch: boolean;
    layer1_seen: boolean;
    last_message: string | null;
    evidence: { t: number; source: string; text: string }[];
    decision: string | null;
    decision_source: string | null;
    decisions: { t: number; decision: string; source: string; browser?: string; via?: string; power_cycle_confirmed?: boolean; wait_prompt?: boolean }[];
};
export type LogEntry = { t: number; source: string; event: string; [key: string]: unknown };
export type BoothState = {
    busy: boolean;
    auto_resume: boolean;
    cups: { queue_stopped: boolean; printer_message: string; reachable: boolean };
    request: null | { id: string; n: number; phase: string; created_at: number; finished_at: number | null; copies: BoothCopy[] };
    query: { running: boolean; last: string | null; outcome: string | null; prompt: 'power-cycle' | 'wait' | 'confirm' | null };
    history: unknown[];
};

let present: boolean | null = null;

async function get(path: string) {
    return fetch(BASE + path, { headers: { 'Cache-Control': 'no-cache' } });
}

export const boothPrint = {
    present: async () => {
        if (present === null) {
            present = (await get('/api/booth/state.php')).status === 200;
        }
        return present;
    },
    reset: async (base: string = BASE) => {
        if (!(await boothPrint.present())) return;
        const r = await fetch(base + '/api/booth/test.php?op=reset', { method: 'POST' });
        expect(r.status, 'booth-printd test reset: ' + (await r.text())).toBe(200);
    },
    /** Test stack only: the web side waits this long before preparing the print image (FR-7.21). */
    prepareDelay: async (seconds: number) => {
        const r = await fetch(BASE + '/api/booth/test.php?op=prepare-delay&s=' + seconds, { method: 'POST' });
        expect(r.status, 'booth-printd prepare delay: ' + (await r.text())).toBe(200);
    },
    /** Test stack only: booth-printd's stall limits for a simulator clock scale other than SIM_TIME_SCALE. */
    timeScale: async (scale: number) => {
        const r = await fetch(BASE + '/api/booth/test.php?op=time-scale&scale=' + scale, { method: 'POST' });
        expect(r.status, 'booth-printd time scale: ' + (await r.text())).toBe(200);
    },
    /** Test stack only: booth-printd's log (print.log, FR-14.1) since the last reset. */
    log: async (): Promise<LogEntry[]> => {
        const r = await fetch(BASE + '/api/booth/test.php?op=log', { method: 'POST' });
        const body = await r.json();
        expect(body.ok, 'booth-printd log').toBe(true);
        return body.log;
    },
    state: async (): Promise<BoothState> => {
        const body = await (await get('/api/booth/state.php')).json();
        expect(body.ok, 'booth-printd wrote a state').toBe(true);
        return body.state;
    },
    current: async (): Promise<BoothCopy | null> => (await boothPrint.state()).request?.copies.at(-1) ?? null,
    waitFor: async (cond: (s: BoothState) => boolean, what: string, timeoutMs = 60_000): Promise<BoothState> => {
        const end = Date.now() + timeoutMs;
        let s = await boothPrint.state();
        while (!cond(s)) {
            if (Date.now() > end) {
                throw new Error(`timeout waiting for: ${what}\nlast booth-printd state: ${JSON.stringify(s, null, 1).slice(0, 4000)}`);
            }
            await new Promise((r) => setTimeout(r, 250));
            s = await boothPrint.state();
        }
        return s;
    },
    attachEvidence: async (info: TestInfo) => {
        if (!(await boothPrint.present())) return;
        await info.attach('booth-printd-state.json', { body: JSON.stringify(await boothPrint.state(), null, 1), contentType: 'application/json' });
    },
};
