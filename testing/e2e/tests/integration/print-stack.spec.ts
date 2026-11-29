// The print stack's fixed package versions (NFR-13.5), read from the FSD row
// itself, against what the test stack's containers really run. Test IDs are
// the test plan's.
import { readFileSync } from 'node:fs';
import { test, expect } from '../../lib/fixtures';
import { sim } from '../../lib/sim';

const BASE = process.env.BOOTH_URL ?? 'http://host.docker.internal:18080';
const FSD = process.env.BOOTH_FSD ?? '/work/fsd.md';

/** The versions NFR-13.5 names: CUPS, cups-filters, Gutenprint. */
function fsdVersions(): { cups: string; filters: string; gutenprint: string } {
    const row = readFileSync(FSD, 'utf8').split('\n').find((l) => l.startsWith('| NFR-13.5 | Must |'));
    expect(row, 'NFR-13.5 row in the FSD').toBeTruthy();
    const pick = (label: string) => new RegExp(label + ' `([^`]+)`').exec(row!)?.[1] ?? '';
    return { cups: pick('CUPS'), filters: pick('cups-filters'), gutenprint: pick('Gutenprint') };
}

test('T-13-f test stack built from scratch · package versions in the cups container and the CUPS client in the Photobooth container → exactly the NFR-13.5 versions, held (NFR-13.5)', async () => {
    const want = fsdVersions();
    expect(want.cups).toMatch(/^2\.4\./);

    // cups container: the deployed script checks every pinned package.
    const stack = await sim.printStack();
    expect(stack.verify.exit, stack.verify.stderr).toBe(0);
    expect(stack.verify.stdout).toContain(`CUPS ${want.cups}, cups-filters ${want.filters}, Gutenprint ${want.gutenprint}`);
    for (const p of ['cups-daemon', 'libcups2', 'cups-filters', 'printer-driver-gutenprint']) {
        expect(stack.held, p + ' on hold').toContain(p);
    }

    // Photobooth container: lp and libcups at the same CUPS version.
    const r = await fetch(BASE + '/api/booth/test.php?op=packages', { method: 'POST' });
    const body = await r.json();
    expect(body.ok, 'test hook packages').toBe(true);
    expect(body.versions).toEqual({ 'cups-client': want.cups, 'cups-common': want.cups, libcups2: want.cups });
    expect(body.held.sort()).toEqual(['cups-client', 'cups-common', 'libcups2']);
});
