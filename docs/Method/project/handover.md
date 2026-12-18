# Handover — branch `claude/wonderful-ritchie-8s7wht` (2026-12-15)

State of the work on this branch, for the next session. Read this first, then the FSD change history (Appendix D,
v0.59 and v0.60). Durable rules found on the way are also in [booth.md](booth.md) and
[test-infrastructure.md](test-infrastructure.md); this file holds what is only true until the branch is merged.

## Where the branch stands

- Based on `booth` 75f0c63. **Not merged, no pull request, photobooth-setup not bumped** (owner's choice
  2026-12-15: fork branch only).
- **The owner tests locally before anything else.** Do not dispatch `ci.yml` / `e2e.yml` from a session until the
  owner asks again (owner 2026-12-15).
- FSD v0.59–v0.62: everything **approved** by the owner 2026-12-15 (v0.61: threshold 2 to 60, `T_mail_wait` 30 s,
  rate-limit text "in einer Minute"; v0.62: all Appendix B/C texts and requirements). No requirement left proposed.

| Commit | What |
|---|---|
| 379017c | FSD v0.59 (proposed): adjustable low warning, last alert at 1, settings section (event 1 findings §4, §5) |
| a849aa4, 94c3aeb, 4167600 | v0.59 code and tests |
| 0f40a8b, 2559cb8 | test plan: v0.59 results (ci 49486677097, e2e 49486510377 green) |
| a04885b | FSD v0.60 (proposed): guest mail dialog (§8e), photo view after a mail or a print (FR-7.30, 7.31) |
| af61a78 | v0.60 code and tests |
| 2241198 | fixes from e2e 49516454603 (print screen `[hidden]`, T-8e-e timing) |
| e004496 | fixes from e2e 49533221282 (mail server reply limit, admin label tests, e2e job 120 min); **not run yet** |
| 1b65aed, c3c8237 | FSD v0.61: threshold 2 to 60, `T_mail_wait` 30 s, rate-limit text "in einer Minute" (owner) |
| d2e5e7b | FSD v0.62: v0.59–v0.61 texts and requirements approved (owner) |
| 8c5a033 | FSD v0.63: the mail switch hides the mail button after a mail (`mail.hide_mail_button`, on), not the print button |

## What was built

**v0.59 — event 1 findings §4 and §5** (photobooth-setup `event-1-findings.md`; owner 2026-12-15):

- `LOW_THRESHOLD` is an operator setting: one value for paper and ink, 2–99, default 3 (FR-8.18–8.22).
- New mail at count 1 ("Papier – nur noch 1 Blatt" / "Farbkassette – nur noch 1 Druck", FR-8c.24); the low
  mail now covers 2…threshold (FR-8c.4 amended).
- Two switches, mail only — the printer page warnings stay: "E-Mail bei fast leer", "E-Mail bei letztem Blatt /
  Druck" (FR-8c.25–8c.27).
- All three in a new section **Einstellungen**, closed on every page load (FR-12b.44, 12b.45).

**v0.60 — the spinner while a photo mail is sent** (acceptance E-1, F-E1-2; owner 2026-12-15):

- `assets/js/booth-mail.js` replaces upstream's `photoBooth.showMailForm` with the same form. While the mail is
  on its way, a dark layer covers the whole dialog with the print screen's circle and "E-Mail wird gesendet …";
  everything is locked, the close button included (owner's choice). On success: the drawn check mark and "E-Mail
  gesendet" for 2 s, then the dialog closes. Refusals in German under the field. No answer within 30 s → "not
  sent".
- `api/sendPic.php`: a `code` per refusal (`empty`, `invalid`, `rate`, `image`, `send`); the session is released
  before SMTP; PHPMailer timeout 20 s per wait.
- Four admin switches (owner 2026-12-15, defaults chosen by the owner): `mail.back_to_photo` (on; off = start
  screen after a mail), `mail.hide_mail_button` (on; v0.63, replaced `mail.hide_print_button`: the owner wants
  the mail button hidden after a mail, not the print button), `print.back_to_photo` (off; on = photo view again
  after "Fertig"), `print.hide_button_after` (on). A hidden button stays hidden until the next photo; the print
  key does not print meanwhile; gallery prints and gallery mails stay possible. From the gallery only the spinner and texts apply.

## Waiting for the owner

1. **Branch protection on `booth`**: the owner wants force pushes and deletion blocked (2026-12-15). A session
   cannot do it — the GitHub proxy refuses writes to repository settings (`POST …/rulesets` → 403). The owner
   creates the ruleset by hand: Settings → Rules → Rulesets → New branch ruleset, target the default branch,
   only "Restrict deletions" and "Block force pushes", no bypass. A session can check it afterwards with
   `gh api repos/starkerflamingo32/photobooth/rulesets`.
2. Merge into `booth`, then bump photobooth-setup (`PHOTOBOOTH_REF`, `BOOTH_REF`) — after the owner's local test.

## Findings from this session

- **Print screen did not hide without a page load.** `#booth-print-screen { display: flex }` beats the browser's
  `[hidden] { display: none }`, so `element.hidden = true` left it on screen. It never showed before because the
  screen always closed by a reload. Fixed with `#booth-print-screen[hidden] { display: none }` (found by T-7-ag).
- **A photo mail held the PHP session.** `lib/boot.php` starts the session (file lock) on every request, and
  upstream's `sendPic.php` kept it during SMTP; a silent mail server would block the page's state poll, print
  requests and a second tab of the same browser for up to PHPMailer's default 300 s. Now released before SMTP
  (FR-8e.6, T-8e-j).
- **PHPMailer's `Timeout` does not limit waiting for a reply.** It covers the connect (and `stream_set_timeout`),
  but each reply is read in `SMTP::get_lines` with `stream_select` bounded by `SMTP::Timelimit` (default 300 s,
  doubled for the end of DATA). With a mail server that accepts the connection and then never answers, the guest
  waited the whole T_mail_wait (30 s) and the PHP request ran on for minutes (found by T-8e-j). `sendPic.php` now
  sets both: `$mail->Timeout = 20` and `$mail->getSMTPInstance()->Timelimit = 20` (T_mail_send).
- **The test stack's admin panel is English** (`ui.language`), so tests must not look for German labels on the
  page. `expectAdminLabels()` (`testing/e2e/lib/photo-mail.ts`) checks the German label in
  `/resources/lang/de.json` and that the panel shows the label of either language (T-7-ai, T-8e-n).
- **The full e2e workflow no longer fits in 90 min** (integration ~1.1 h + e2e ~0.5 h since v0.60): run
  49533221282 was cancelled at the job's `timeout-minutes: 90` during the e2e part. Raised to 120.
- **Upstream's mail limit** (`sendPic.php`): 10 per PHP session in a fixed 60 s window (reset by the first request
  more than 60 s after the window started), checked before the address. On the kiosk every guest shares one
  browser session, so it is **10 mails a minute for the whole booth**. Since v0.60 it counts each send that
  reaches the mail server, failed ones included (before: successful ones only); stored addresses
  (`send_all_later`) never count. It is not the provider's send limit (that is an SMTP error → "not sent").
- **Upstream's mail dialog is a `div.modal`, not a `<dialog>`**, so FR-7.24's "no reload under a dialog" check
  (`dialog[open]`) did not see it, nor an open gallery: a saved setting could reload the start page under a mail
  being sent from the gallery. Fixed in `booth-print.js` (T-7-af).
- **Upstream's on-screen keyboard has no Enter key**; Enter comes only from a real keyboard (FR-8e.1 text fixed).
- **The print key (`print.key`) presses the print button through jQuery `trigger`**, which runs even on a hidden
  button. `booth-print.js` stops that keyup in the capture phase while the button is hidden.
- **`testing/tools/test_plan.py` coverage ignored §8d and §8e**: its requirement pattern allowed only chapter
  letters b and c. Fixed (`[a-z]`); coverage went from 183 to 196 requirements.
- **Conflict with branch `claude/blissful-wright-eyp85w`** (another session, WebDAV photo upload): it also uses
  **FSD §8e and test IDs `T-8e-*`**, and changes `fsd.md`, `test-plan.yaml`, `configsetup.inc.php`, the language
  files and the User Manual. Whichever merges second renumbers; proposed: WebDAV becomes §8f. WebDAV is close to a
  drop-in for the FTP upload inside the app (same paths, QR, delete, webpage; a failed upload does not stop the
  photo), but not for the deployment: photobooth-setup has no WebDAV server or config, and the server must also
  serve the photos over HTTP (and PHP for the gallery page) — a plain Nextcloud folder does not.
- **Event 1 plans** (photobooth-setup `event-1-findings.md`): §4, §5 and the mail spinner are built on this branch
  (approved 2026-12-15). Still open: §1 mail accounts with failover (reproduce the limit first), §2 paper tray (hardware),
  §3 ink vs paper count, F-E1-1 (CUPS log rotation restarts CUPS during a print), the E-Q1 repeat at the next event.

## Working in a cloud session (limits met here)

- Local PHP is 8.3, `composer.lock` needs 8.4: `composer install --ignore-platform-req=php` gives phpunit;
  php-cs-fixer and phpstan do not run locally, so CI checks them.
- No Docker daemon: the integration and e2e suites run only in GitHub Actions or on the owner's VM.
- To list the Playwright tests: `cd testing/e2e && npm install --no-save --no-package-lock` (no lock file), then
  `npx playwright test --list`.
- CI artifacts (Playwright `results.json`, JUnit) cannot be downloaded from a session (the proxy blocks
  `*.blob.core.windows.net`), so `test_plan.py record` cannot read them. A job's log is readable with
  `gh api repos/starkerflamingo32/photobooth/actions/jobs/<job id>/logs`, **only after the whole job has ended**;
  pass/fail per test is in its `✓`/`✘` lines. The test plan is then updated by hand from that log, naming the run.
- `ci.yml` and `e2e.yml` run on push to `booth` only; on other branches they are started with
  `workflow_dispatch` (`gh api -X POST …/actions/workflows/e2e.yml/dispatches -f ref=<branch>`), when allowed.
- `e2e.yml` has no inputs: always the full run, ~1.1 h integration + ~25–30 min e2e (job limit 120 min). The new spec files run in serial
  mode, so after one failure the rest of that file is reported "did not run".

## Test results of this branch

| Run | Commit | Result |
|---|---|---|
| ci 49486677097 | 4167600 | green (cgl, lint, phpstan, phpunit, eslint, coverage, shellcheck, python) |
| e2e 49486510377 | 94c3aeb | green, 163 tests (v0.59 tests passing) |
| ci 49516448151 | af61a78 | green |
| e2e 49516454603 | af61a78 | 2 failed: T-8e-e (test measured 2.9 s through its polling; now timed in the page), T-7-ag (print screen stayed on the photo view: `[hidden]` bug above). 14 did not run (rest of `integration/mail-dialog.spec.ts` and `print-return.spec.ts`). All 7 e2e-tier mail dialog tests and every older test passed. |
| ci 49533224697 | 2241198 | green |
| e2e 49533221282 | 2241198 | **cancelled** at the job's 90 min limit (11:50–13:25 UTC), during the e2e part. Integration: 127 passed, 2 failed, 9 did not run. Passed: T-8e-e, T-8e-g, T-8e-h, T-7-ag, T-7-ah and every older integration test; the 7 e2e-tier mail dialog tests passed again before the cut. Failed: **T-8e-j** (layer still shown ~29 s after the send: `SMTP::Timelimit`, above), **T-7-ai** (test looked for the German label on the English admin page). Did not run (serial files): T-8e-k, T-8e-l, T-8e-m, T-8e-n, T-8e-o, T-7-af, T-7-aj, T-7-ak, T-7-al. |
| — | e004496 | fixes for T-8e-j and T-7-ai (also T-8e-n, same label check), e2e job limit 120 min. **Not run**: the owner tests locally first. |

## Next steps

1. The owner runs the integration and e2e suites locally. Record the result in `testing/test-plan.yaml` (by
   hand, naming the run) and here. Still to see pass for the first time: T-8e-j, T-8e-k, T-8e-l, T-8e-m, T-8e-n,
   T-8e-o, T-7-af, T-7-ai, T-7-aj, T-7-ak, T-7-al. Quick run of only the new files:
   `npx playwright test tests/integration/mail-dialog.spec.ts tests/integration/print-return.spec.ts
   tests/e2e/mail-dialog.spec.ts` (in `testing/e2e`, against the test stack).
   Also run again (their texts changed in v0.61): T-8-y, T-12b-az, T-8e-h; and T-8e-k, T-8e-n, T-8e-o, T-8e-p (changed
   for FR-8e.8 v0.63).
   The label "E-Mail-Knopf nach dem Senden ausblenden" was approved by the owner 2026-12-15 (FSD v0.64).
2. After the owner's local test: merge to `booth`, setup bump.

## Photo file names (FSD §8h, v0.82) — notes for building it

Taken over 2026-12-18 from branch `claude/brave-curie-pxz9dh` (its §8g, v0.73–v0.75; renumbered to §8h here
because booth's §8g is the QR code). From the owner's requirement document (2026-12-18), a suggestion only, to be
checked against the code:
- `Image::createNewFilename(string $naming, string $ext, ?string $dir)`: `bin2hex(random_bytes(16)) . $ext`,
  up to 5 tries while `$dir/<name>` exists, then throw; never catch `random_bytes()`'s exception inside it
  (`\Random\RandomException` on PHP 8.2+). Callers pass `FolderEnum::IMAGES->absolute()` and turn the exception
  into the normal capture error with a log entry.
- Call sites: `api/capture.php` (2), `api/selfie.php`, `api/chromakeying/save.php` (2), `api/print.php`.
  `api/capture.php` accepts a client-sent `file` matching `[a-z0-9_]+\.jpg` for the following collage shots.
- Upstream merges: re-check `createNewFilename()` so the change is not overwritten.

**Built 2026-12-18 (branch `secure-names`):** `src/Booth/Naming/SecureName.php` behind upstream's
`Image::createNewFilename()` (extra args `$dir`, `$prefix`); test hook `random-fail` (a flag file in
`data/booth-print/`). Chroma and video are not used at the booth (owner): left out of FR-8h.6 and blocked as
FR-8h.11 by the install check. `bin/booth-config-check` (`EventConfigCheck`) holds the event config rules
(FR-8h.10, FR-8h.11, NFR-15.13, NFR-15.14); photobooth-setup's `install-booth.sh --check` prints its lines.
`ftp.type` is an enum in the effective config (compare `->value`). NFR-15.12: only `login.rental_pin` was
still sent (its bcrypt hash); `api/settings.php` masks it. NFR-15.14–15.16: `RemoteStorageService` refuses a
non-https address (`InsecureWebdav`) and sets curl to HTTPS only, also for redirects (sabre follows them on the
same handle), with the certificate checked; `webdavRefusal()` turns those failures into a WARNING. Test
WebDAV server: TLS on 443 (valid), 8443 (slow proxy), 8444 self-signed, 8445 expired, 8446 other host; its CA
is made at every start and trusted by the photobooth container (volume `webdav-ca`); request logs at
`/_logs/<http|tls-PORT>` (requests from the server itself are not logged). Booth-side test addresses use
`WEBDAV_TLS` (`https://webdav`), the runner keeps plain HTTP.

The same take-over brought NFR-15.9–15.16 (security review, WebDAV only over HTTPS). The branch was written as if no
WebDAV feature existed; on booth NFR-15.14–15.16 apply to the §8f upload, so the test stack's WebDAV server needs
HTTPS with a test certificate authority the booth trusts, and the existing T-8f-* tests move to `https://`.
