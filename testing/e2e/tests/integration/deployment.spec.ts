// The CUPS configuration photobooth-setup deploys, checked through a
// simulated print (FSD NFR-13.2). The rig reset restores the deployed
// cups-files.conf, so these tests see it as shipped. Plan: T-13-a.
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';

test('T-13-a deployed CUPS runs the backend with FAST_RETURN=0 from cups-files.conf', async () => {
    await sim.scenario('normal');
    const lp = await sim.lp();
    expect(lp.exit, lp.stderr).toBe(0);
    const s = await sim.waitFor((s) => s.backend_runs.length > 0 && s.backend_runs.at(-1)!.exit !== null, 'backend exit');
    const run = s.backend_runs.at(-1)!;
    expect(run.fast_return_env).toBe('0');
    expect(run.fast_return).toBe(false);
    // CUPS 2.4 ignores SetEnv in cupsd.conf and only logs this hint.
    expect(await sim.errorLog()).not.toContain('to cups-files.conf');
});

// FSD NFR-15.8 (acceptance A-1, 2026-11-29): the laptop's Debian Apache ignored
// upstream's .htaccess files and handed out config backups, source, the git
// checkout and folder listings. The stack runs photobooth-setup's
// native/booth-apache.conf; the pages still load their files.
test('T-15-h the web server hands out no config, source, git checkout, booth state or folder listing; pages and their files still load (NFR-15.8)', async () => {
    const base = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
    const status = async (path: string) => (await fetch(base + '/' + path, { redirect: 'manual' })).status;
    for (const path of ['config/my.config.inc.php', 'config/', 'src/Helper.php', 'lib/boot.php', 'bin/booth-printd',
        'resources/template/', 'vendor/autoload.php', 'data/booth-print/state.json', 'data/booth-print/mail-copy/', 'var/log/main.log', 'var/', 'data/', 'data/images/', '.htaccess', 'config/.htaccess']) {
        expect([403, 404], `/${path}`).toContain(await status(path));
    }
    for (const path of ['', 'node_modules/normalize.css/normalize.css', 'vendor/Seriously/seriously.js', 'api/booth/state.php']) {
        expect(await status(path), `/${path}`).toBe(200);
    }
});
