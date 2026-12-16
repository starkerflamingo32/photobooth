import { defineConfig } from '@playwright/test';

// Parallel run (run.sh test <suite> --parallel N): N independent stacks, one
// Playwright worker per stack. Worker k (TEST_PARALLEL_INDEX, unique among the
// workers running at a time, kept by a worker restarted after a failure) talks
// only to stack k, through its published ports (compose.parallel.yaml). Tests
// share a stack's state (simulated printer, booth-printd, config) exactly as in
// a serial run, just with fewer tests per stack. This file is loaded in every
// worker before the test files, so lib/ modules read the right URLs.
const STACKS = Number(process.env.BOOTH_STACKS ?? '1');
if (STACKS > 1) {
    const k = Number(process.env.TEST_PARALLEL_INDEX ?? '0');
    const port = Number(process.env.BOOTH_STACK_PORT_BASE ?? '18080') + 10 * k;
    process.env.BOOTH_URL = `http://host.docker.internal:${port}`;
    process.env.SIM_URL = `http://host.docker.internal:${port + 3}`;
    process.env.MAIL_URL = `http://host.docker.internal:${port + 4}`;
    // The stack's own web-ftp and WebDAV server, as the runner reaches them; the
    // booth still reaches its own by name (WEBDAV_URL, settings).
    process.env.GALLERY_URL = `http://host.docker.internal:${port + 1}`;
    process.env.WEBDAV_RUNNER_URL = `http://host.docker.internal:${port + 5}`;
    process.env.WEBDAV_SLOW_RUNNER_URL = `http://host.docker.internal:${port + 6}`;
    process.env.BOOTH_STACK = String(k + 1);
}

// Suites of the virtual test setup (FSD §17.0/§17.1). Each project is one tier
// or suite; select with --project. Evidence per test: video (BOOTH_VIDEO, off by default), screenshots,
// trace, plus the simulator state and CUPS error_log attached by lib/fixtures.
export default defineConfig({
    testDir: './tests',
    outputDir: './test-results/artifacts',
    timeout: 180_000,
    expect: { timeout: 15_000 },
    // One booth, one simulated printer per stack: tests on a stack share them,
    // so one worker per stack.
    workers: STACKS,
    retries: 0,
    reporter: [
        ['list'],
        ['html', { outputFolder: './test-results/report', open: 'never' }],
        ['json', { outputFile: './test-results/results.json' }],
    ],
    use: {
        baseURL: process.env.BOOTH_URL ?? 'http://host.docker.internal:18080',
        video: process.env.BOOTH_VIDEO === 'off' ? 'off' : 'on',
        screenshot: 'on',
        trace: 'on',
        locale: 'de-DE',
    },
    // One artifacts folder per suite: a run cleans only its own, so the traces of an
    // integration run survive the e2e run after it (CI runs both in one job).
    projects: [
        { name: 'integration', testDir: './tests/integration', outputDir: './test-results/artifacts/integration' },
        { name: 'e2e', testDir: './tests/e2e', outputDir: './test-results/artifacts/e2e' },
        { name: 'characterisation', testDir: './tests/characterisation', outputDir: './test-results/artifacts/characterisation' },
    ],
});
