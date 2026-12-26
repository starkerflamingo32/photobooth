# Photobooth Booth — Test infrastructure

How the tests behind the FSD's verification contracts are run: where they live, the virtual test setup, the browser setup and the CI workflows. The tiers and what each covers are in the FSD ([§17.0](../../Functionality/fsd.md#170-test-architecture)); which test exists and what it produced is in `testing/test-plan.yaml` ([test plan](#test-plan)). Requirement IDs (FR-…, NFR-…) and R-numbers refer to the [FSD](../../Functionality/fsd.md).

## Where tests live

all test code, scenarios, simulators and test workflows live in this fork (`starkerflamingo32/photobooth`, public), under `testing/` and `.github/workflows/`. `[user]` photobooth-setup (private) stays the deployment repo; the fork's CI checks it out read-only at a pinned commit to build the `cups` and `dummy-dslr` images, so the queue options under test are the deployed ones (NFR-13.1). `[derived]`

## Where tests run

The same test stack (one compose file in `testing/`) runs in two places. `[user]`

| Where | Role |
|---|---|
| **Development VM, local Docker** | The development loop: build, run and debug single tests and scenarios without a push. photobooth-setup is used from its sibling clone (`../photobooth-setup`), so no token is needed. |
| **GitHub Actions** | The gate: every push runs the suites on clean runners ([GitHub Actions plan](#github-actions-plan)). A change is done when CI is green, not when it passed locally. |

- Local and CI use the same compose file and scenario files; nothing is set up differently for CI except where photobooth-setup comes from (sibling clone locally, pinned checkout in CI).
- Local runs must fit the VM's memory: integration runs need the stack only; e2e runs with several browsers need more. If an e2e run fails locally for lack of memory, it is run in CI instead, never skipped.
- The development VM (VirtualBox) can freeze as a whole for 20 s to minutes (kernel `soft lockup`, seen ~35 times on 2026-11-29); afterwards its clock jumps and every pending timeout fires at once (simulator layers all at the same instant, booth stall, slow countdowns). Before debugging a local timeout, check `journalctl -k` for a `soft lockup` in the test's window; a failure inside one is re-run, not fixed.
- Local evidence stays on the VM under `test-results/` (ignored by git); CI evidence is uploaded as workflow artifacts.
- From a Claude cloud session (no Docker, PHP 8.3): only phpunit runs locally; the suites run in GitHub Actions.
  The workflow artifacts cannot be downloaded there, and a job's log is readable only after the job ended, so the
  test plan is updated by hand from the log's `✓`/`✘` lines, naming the run (details in [handover.md](handover.md)).
- The test stack's admin panel is in English (`ui.language`). Tests check German admin labels in
  `/resources/lang/de.json`, never by looking for them on the page (`expectAdminLabels()`).
- `e2e.yml` runs three jobs side by side, each with 2 stacks (`--parallel 2`): the integration suite in two Playwright
  shards (`--shard=1/2`, `2/2`, split by spec file, ~28 serial minutes each) and the e2e suite. Serially, in one job,
  they took ~63 + 24 min (run 49486510377; e2e 49533221282 was cancelled at 90 min). Keep each job's limit (90 min)
  well above its run time when adding tests, or the job is cancelled and its results are lost.

## Test plan

`testing/test-plan.yaml` lists every test. It is this project's own format; the Embedded-AI-Harness `/build` and `/harness` skills are not used, since they target an ESP32 workbench. `[user]`

```yaml
tests:
  - id: T-5.2-a                      # T-<chapter>-<letter>, stable, never reused
    verifies: [FR-5.2]               # requirement IDs; coverage is computed from these
    contract: "<stimulus> → <expected observation>"   # the FSD contract row it implements
    tier: unit                       # unit | integration | e2e | bench (FSD §17.0)
    file: testing/unit/tracker_stage_test.php
    scenario: null                   # scenario file for integration/e2e
    status: planned                  # planned | written | passing | failing | not-done | retired
    last_run: {date: null, commit: null, where: null, evidence: null}
```

- One entry per contract row in the FSD; a contract row with no entry is a gap. `testing/tools/test_plan.py sync` adds an entry for every new contract row (§5.4 contracts once per tier, §17.5 scenarios as `T-17.5-*`) and never renames existing ones.
- `status` and `last_run` are updated from real runs only; a test is never marked `passing` without a run that produced evidence.
- An entry whose FSD contract row was replaced is `retired` (with a `note:`): its ID stays taken, coverage ignores it.
- How a test names its entries: a Playwright test's title starts with the IDs (`T-6-d, T-6-e …`); a PHPUnit or Python unit test has them leading the docblock or `#` comment right above it (`/** T-5-a, FR-5.1: … */`, `# T-8b-b (FR-8b.2)`). An ID mentioned later in a comment is a reference, not coverage.
- Coverage (requirements with no test, with failing tests, with tests not yet run) is generated from this file, never written by hand.

## Virtual test setup

The FSD (§17.1, Phase 1) requires it before booth logic is built.

| Part | What it does |
|---|---|
| Docker stack | `testing/compose.yaml`: photobooth-setup's `cups`, `dummy-dslr` and `web-ftp` images (built from `SETUP_DIR`), Photobooth built from the source under test with photobooth-setup's glue (fake `gphoto2`, `client.conf`, `apply-config`), the simulator below, and a Playwright runner. The fake DSLR lets the booth take photos without a camera `[code]`; `web-ftp` is included because the booth shows an error instead of the result screen when its upload fails. |
| Simulated SELPHY | `testing/stack/cups-sim/selphy_sim.py`. The deployed CUPS image runs unchanged (its entrypoint creates the `selphy` queue with the deployed options, NFR-13.1); the queue's device is then switched to `sim-selphy://`. A daemon holds a physical printer model (tray, ink cassette, held job, power, USB); the backend `sim-selphy` writes the stderr lines and exit codes of Gutenprint 5.3.4's `canonselphyneo` as recorded in P-1/B-1 (`Printer state: Feeding Paper`, `Printing YELLOW/MAGENTA/CYAN/LAMINATE`, `Print complete (0 copies remaining)`, `Printer error: <text> (<code>)` with `CUPS_BACKEND_STOP`, `CUPS_BACKEND_CANCEL` for `0x0A`). Fast return follows the `FAST_RETURN` value CUPS gives the backend, as the real backend does. Held jobs, self-printing after a fix, loss on a power cycle and duplicates after `cupsenable` come out of the model, not out of scripts. Every job the printer receives and every photo that comes out is logged, so a duplicate is visible. Real CUPS stays in the loop, so stopped queues, pending jobs and `cupsenable` behave as on the laptop. |
| Simulated printer query | The command line of the booth host, `BACKEND=canonselphyneo /usr/lib/cups/backend/gutenprint53+usb -s`, exists in the Photobooth container and asks the simulator over the stack network. It answers from the printer model with the lines the real query printed (held photo printed after a fix, *Idle* without printing after a power cycle, ~17 s hangs with `libusb error -7` at layer changes, a wrong layer name after a hang, or scripted answers). A query while the queue is enabled or a backend is attached is recorded as a violation, and any violation fails the test (FR-9.11). |
| Control API | HTTP on `cups:8631`, for tests only: load a scenario, physical actions (`fix`, `refill_paper`, `remove_tray`, `insert_empty_tray`, `remove_ink`, `print_button`, `power_cycle`, `unplug`, `plug`), the logs (`/state`), CUPS helpers (`lp`, `cupsenable`, `cancel`, status, `error_log`) and `SetEnv FAST_RETURN` in `cups-files.conf` (for NFR-13.2/13.4; it also refreshes the copy booth-printd reads on the shared `cups-files` volume, which the deployed entrypoint writes at the container's start). Each test starts from a reset: deployed `cups-files.conf`, no jobs, queue enabled, default printer. |
| Test mail server | `testing/stack/mail-sink/` (FSD §8c): a stdlib Python SMTP server on `mail-sink:587` with STARTTLS (its own CA, made at start and shared with the Photobooth container through the `mail-ca` volume as `BOOTH_PRINT_MAIL_CAFILE`) and AUTH PLAIN/LOGIN. Control API on `mail-sink:8025`: `GET /messages` (envelope, headers, body, login, TLS, attachments with name, type, size and SHA-256), `POST /reset`, `POST /mode` (`ok`, `refuse` = 421 at connect, `hang` = never answers, `fail` = 451 to `MAIL FROM`). `testing/e2e/lib/mail.ts` points the admin panel's mail settings at it; the browser rig clears it before each test and attaches the received mails. Test data only, no real address. The Photobooth container also trusts that CA system-wide at start (`entrypoint.d/60-mail-sink-ca.sh`), so upstream's photo mail (PHPMailer, verification on) reaches it too (§8d tests); before 2026-12-14 every photo mail in the stack failed at STARTTLS. |
| Test WebDAV server | `testing/stack/webdav/` (FSD §8f): Apache `mod_dav` on the official `php:8.4-apache` image (no apt, so it also builds where Debian mirrors are not reachable). WebDAV with Basic login on `webdav/dav/` (`booth` / `test-only-webdav`), the same files read-only with PHP on `webdav/` (the public website the QR codes and the gallery webpage point to), and port 8099 that accepts connections and never answers (stall test). `testing/e2e/lib/webdav.ts` points the admin panel's WebDAV section at it, reads files back with SHA-256 and decodes QR codes (`jsqr`, `pngjs`); every test uploads into a fresh folder, and each WebDAV spec puts the WebDAV section back to its defaults and FTP and its QR back on when it ends. `run.sh collect` lists the uploaded files in `webdav-files.txt`. Test data only. |
| Scenario files | `testing/scenarios/*.yaml`: the printer side of a test (initial physical state, per-job faults, query behaviour, timing overrides, timed actions). The browser steps are the Playwright spec that loads the scenario, so the same spec and scenario run against upstream refs and against `booth`. |
| Simulated clock | `SIM_TIME_SCALE` (default 0.1) real seconds per simulated second: a print takes ~5.6 s instead of 56 s. The booth's Appendix A limits are scaled by the same value, which the stack passes to the Photobooth container. |

### Scenario files

```yaml
id: ink-sheet-0c
description: what it reproduces and its source (P-1/B-1 job, R-number)
clock: {scale: 0.1}                     # optional, overrides SIM_TIME_SCALE — the simulator only (see below)
printer:                                # physical state at the start
  tray: ok                              # ok | empty | missing
  ink: ok                               # ok | missing | empty | wrong
  paper_sheets: 18                      # optional counts; 0 → Paper Feed (02) / Ink Cassette Empty (06)
  ink_prints: 56
  wrong_media: false                    # → Incorrect media for job (0a)
  self_print: true                      # false: after a fix the printer shows Idle but keeps the held job until print_button
jobs:                                   # per job the printer receives, in order (resends count)
  - fault: {code: "0c", layer: MAGENTA, after: 2}   # or error: "02" while feeding
query:
  hang_on_layer_change: true
  hang_s: 17
  wrong_layer_after_hang: true
  answers: [idle, "printing:MAGENTA", {hang: 17}, "error:Paper Feed"]  # scripted, consumed first
  answer_exit: 1                        # exit code with a printer state (default 0; the laptop's query exits 1)
  media: "None"                         # Media type line (default P, None with the ink cassette missing)
timing: {layers: [10, 21, 33, 44]}      # overrides of the B-1 timeline (simulated s)
events: [{at: 30, action: fix}]         # timed physical actions (simulated s after loading)
```

A scenario's `clock` changes only the simulator. booth-printd keeps its stall limits at `SIM_TIME_SCALE` until the
test calls `boothPrint.timeScale(<same scale>)` (the per-test reset restores it). A real-time scenario without it
stalls the copy after a few seconds (`AWAIT_OPERATOR`, "Drucker reagiert nicht") while the simulated printer is
still feeding; tests that only look at the end state can pass anyway, by timing (CI aa52e2ee: T-7-aa, T-6-t). And a
test that reads the guest text right after a state change must wait for the expected text, not just for "not the
previous one": the booth polls, so the screen may still show an earlier stage.

### Running

```sh
testing/run.sh test integration            # or e2e, characterisation; extra args go to playwright test
testing/run.sh test integration --parallel 2   # 2 stacks, one Playwright worker each
testing/run.sh test e2e -g T-17.1-k        # one test
BOOTH_REF=49b09a94 testing/run.sh test characterisation   # Photobooth built from another ref
TEST_PROJECT=booth-mine TEST_PORT_BASE=19080 testing/run.sh test e2e   # next to another run
testing/run.sh up [--parallel N] | collect | down
```

**Parallel stacks.** Tests on one stack share its state (simulated printer, booth-printd, config, mail server), so a
stack runs one test at a time. `--parallel N` starts N independent stacks — compose projects `booth-test`,
`booth-test-2` … (`TEST_PROJECT`), each with its own volumes and network, from images built once — and one runner with
N workers: `playwright.config.ts` points worker k at stack k through its host ports (booth `TEST_PORT_BASE + 10·(k-1)`,
gallery +1, camera +2, simulator +3, mail server +4, WebDAV +5, slow WebDAV proxy +6; `compose.parallel.yaml` publishes the last four). The runner sits in stack 1's network, so a service name (`webdav`, `web-ftp`) always reaches stack 1: a test that reads back what stack k's booth uploaded must use stack k's published port (`WEBDAV_RUNNER_URL`, `GALLERY_URL`; `runnerUrl()` in `lib/webdav.ts`) — T-8f-b/T-8f-j got 404 in CI from stack 1's WebDAV while the file was on stack 2's (fixed 2026-12-16). Playwright hands
each free worker the next spec file, so a file still runs in order on one stack, and the run gives one report as before.
Every test carries an annotation `stack` naming its stack; `collect` writes that stack's logs to `test-results/stack-<k>/`
(stack 1: `stack/`). A spec file that may spread its tests over stacks says so (`test.describe.configure({ mode:
'parallel' })`, the wording walks); a test must then set up everything it needs itself. On the 8-CPU / 7 GB
development VM use N = 2: N = 3 was faster (integration 25.5 instead of 31.4 min, serial 59 min) but the VM then
swapped and five tests with tight real-time limits failed (2026-12-15). `down` removes every stack of the project.

The runner writes the Playwright report, per-role videos, traces and screenshots, and per test the simulator state and CUPS `error_log`, to `test-results/` (artifacts under `artifacts/<suite>/`, so one suite's run keeps the other's; the JSON report as `results.json` and, copied by `run.sh`, `results-<suite>.json`); `collect` adds the stack logs and the booth's `data/` print files. `testing/tools/test_plan.py record test-results/results-<suite>.json <where>` sets `status`/`last_run`; for the unit tier `test_plan.py record-junit <report.xml> <where>` does the same from the JUnit reports CI uploads as `unit-results` (PHPUnit `--log-junit`, `testing/tools/unittest_junit.py` for Python) and fills an empty `file`; `test_plan.py coverage` prints the coverage. The setup's own checks (positive controls of the simulator, browser roles) are `T-17.1-*` and run in every integration and e2e run.

**Slow WebDAV proxy** (`testing/stack/webdav/slow.php`, port 8098 of the webdav service; §8g.4 tests):
`http://webdav:8098/slow/<ms>/dav/…` holds every PUT `<ms>` ms, `GET /log` lists the finished PUTs
(`<unix ms> <status> <path>`; `slowLog()` in `lib/qr.ts`). Two traps (2026-12-16): Apache answers a folder without its
trailing slash with a 301 to its own address, so the proxy rewrites `Location` back onto itself (else the booth's
WebDAV client followed it to the booth and got 405); and the WebDAV login is HTTP Digest, so every PUT appears twice in
the log, first 401 (challenge, also held `<ms>`), then 201 — count only status 201.

**Fresh-stack order traps.** A run that starts on a fresh stack has an empty gallery, and upstream then renders no
`#galimages` list, so photos taken afterwards are not added until the page reloads (upstream `addImage`): a test that
opens the gallery after its own photo must reload when the list is missing (`openGallery()` in `e2e/qr.spec.ts`). It
passed in a longer run only because earlier tests had left photos.

**Page-load races (full runs, 2026-12-17).** Two tests passed alone and failed once in a full `--parallel 2` run:
after a print the booth page goes to `?refresh=1` by itself (FR-7.15) and interrupts any `page.goto` made at that
moment (T-7-j: use `gotoAfterPrint()` from `lib/booth.ts`, which `openBooth()` also uses); and `tools.js` fetches
the translations after the page has loaded, so calling page JS right after `goto` can hit
`translations === null` (T-8g-j on the chroma page: `waitForFunction('photoboothTools.translations !== null')`
first).

**Serial files and the test plan.** `qr.spec.ts` runs serially: one failure skips the rest of the file, and
`test_plan.py record` counts a skipped test as not passed, so those entries come out `failing`. After fixing,
run the whole file again and record that report. Reruns overwrite `test-results/results-<project>.json`: copy the
report of a full run away before rerunning single tests; if it is lost, the list reporter log still holds one
`✓`/`✘` line per test.

**Strict 403 for private files.** A web-rule test that accepts 403 or 404 proves nothing for a path that does
not exist. For a folder that only fills at runtime (the upload queue `data/booth-upload`), create its files first
(take a photo) and expect exactly 403 (T-15-h; with the old rules the queue's state file answered 200).

### Browser test setup (e2e)

Real browsers do what people do at an event, against the virtual stack. `[user]`

| Browser | Viewport | Acts as | Typical steps |
|---|---|---|---|
| Booth | Acer Switch 3 screen, kiosk page | Guest | Start a photo, wait for the countdown, press "Drucken", choose copies, watch the print screen, open the gallery and print again |
| Admin | Desktop | Staff setting up | Log in, change `print.limit`, `print.max_multi`, `print.auto`; unlock printing, raise the limit, reset the print database |
| Operator phone (×2 where needed) | Phone size, touch | Operator | Log in, open "Drucker" in the menu (FR-12b.13), read the error and the printer query evidence, confirm "Foto ist da" / "Foto fehlt" |
| Stale page | Booth viewport | Guest on an old page | Gallery or result page opened before a print started, used later (FR-6.8, FR-6.9) |

- Several browsers run at the same time in one test, so cross-page effects (busy gate, stale pages, two operator phones) are tested as they happen.
- Each test checks what is on screen (texts from Appendix B/C, enabled/disabled buttons) and what reached the simulated SELPHY (number of jobs, duplicates).
- Each run keeps, per browser: video only with `BOOTH_VIDEO=on testing/run.sh …` (off by default, also in CI, owner 2026-12-15: never used, and recording every browser starves the booth's timers on the dev VM), screenshots at every step, a Playwright trace; plus the CUPS `error_log`, the simulated SELPHY job log, the printer query log, the tracker log and the booth's `data/` print files (`printed.csv`, `print.count`, `print.lock`).
- Roles are fixtures in `testing/e2e/lib/fixtures.ts`: `booth` (1920×1200, touch), `admin` (1440×900), `operator`/`operator2` (360×800, touch), `stale` (booth viewport).
- Test data is synthetic only (fake-DSLR images, test passwords); no event photos or real credentials, since artifacts of the public fork can be downloaded by others. `[derived]`

## GitHub Actions plan

All workflows run in the fork. `[user]`

| Workflow | Trigger | Does | Time |
|---|---|---|---|
| `ci.yml` | every push / PR to `booth` except docs-only ones | upstream build and checks (cgl, lint, PHPStan, PHPUnit, ESLint), test plan coverage in the run summary, shellcheck of `testing/` scripts | ~3 min |
| `e2e.yml` | every push to `booth` except docs-only ones, by hand | three jobs (integration shard 1 and 2, e2e), each building the virtual stack (above; the `cups-base` and Photobooth images through the Actions layer cache) and running its part on 2 stacks; upload Playwright report, traces and logs as artifacts `e2e-evidence-integration-1`, `-integration-2`, `-e2e` (each with its own `results-<suite>.json` for `test_plan.py record`); failed tests listed in the run summary | see below |
| `upstream-characterisation.yml` | by hand, inputs: refs (default upstream `dev` 49b09a94, `76d76e36^`, and `booth`), grep (optional test-title filter, e.g. `S4`) | run the FSD §17.5 suite against each ref; publish the L-Q answers as the run summary and an artifact | ~17 min for all of S1–S5; artifacts ~315 MB per ref |
| `upstream-drift.yml` | monthly (the 1st), by hand | merge upstream `dev` into a scratch branch, run `ci.yml` + `e2e.yml`; open an issue if anything breaks | |
| `package.yml` (existing, adapted) | tag | prebuilt release package so the laptop needs no npm/gulp build | |
| shellcheck | in photobooth-setup, on push | `native/*.sh` | |

- Docs-only pushes start neither `ci.yml` nor `e2e.yml`: changes only under `docs/` or to `*.md` files, and for
  `e2e.yml` also `testing/test-plan.yaml`. `docs/Functionality/fsd.md` is not docs-only: PHPUnit (`ScreenTextTest`), the
  test plan coverage, the wording walks and `print-stack.spec.ts` read it. A push that mixes docs and code runs
  everything; `workflow_dispatch` always runs.
- Upstream workflows not needed by the fork (crowdin ×3, `publish_docs.yml`, `build-faq.yml`, `release.yml`, `installer.yaml`) are disabled.
- photobooth-setup is checked out at the commit in `testing/setup-ref`; bumping that file is how the fork picks up a deployment change.
- Access to the private photobooth-setup repo: a fine-grained token, read-only on that one repo, stored as the Actions secret `PHOTOBOOTH_SETUP_TOKEN`; `e2e.yml` fails with that message when it is missing. Secrets are not given to pull requests from other forks, so those runs skip `e2e.yml` and run `ci.yml` only. (R13)
- **Not possible in Actions:** USB hardware — the real SELPHY (bench, acceptance); deploying to the laptop. No self-hosted runner on the booth laptop: on a public repo it would run code from strangers' pull requests. `[derived]`
- Public repo: standard GitHub-hosted runners cost nothing. `[code]` (repository visibility)
