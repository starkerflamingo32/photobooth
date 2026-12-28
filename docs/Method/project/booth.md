# Photobooth Booth — Project bindings

## Repositories

| Repository | Role |
|---|---|
| `starkerflamingo32/photobooth` (public), branch `booth` | This fork: booth code, the three documentation planes, all tests and test workflows ([test infrastructure](test-infrastructure.md)). |
| upstream `PhotoboothProject/photobooth`, branch `dev` | Merged into `booth`; the booth builds on it and does not diverge from it outside the booth components. |
| `photobooth-setup` (private) | Deployment: Docker test stack (`compose.yaml`, `cups/`, `dummy-dslr/`, `web-ftp/`) and native install on the event laptop (`native/`). No application source. |

## Upstream code

- Upstream's contribution rules apply to code in this fork: [`../../contributing.md`](../../contributing.md).
- `[user]` Booth components go in their own files. Where upstream code must change (e.g. the "Drucker" button in
  `login/menu.php`, the print entry points behind the Busy Gate), the change is the smallest hook that calls into
  booth code, so upstream merges stay small. A hook is as small as the change allows; replacing a whole upstream flow
  (e.g. the guest print screen) takes a larger one.
- Upstream's photo mail (`api/sendPic.php`, unchanged in the fork) hands PHPMailer `mail.secure` as the
  `MailSecurityTypeEnum` object, not a string. With port 587 that works (PHPMailer switches to STARTTLS by itself); with
  `ssl` on port 465 PHPMailer does not see "ssl" and connects unencrypted, so photo mails fail. `bin/booth-print-mail`
  converts the enum and is not affected. sendPic logs its errors only at debug level, and shows "email sent" as soon as
  the SMTP server accepted the mail: a later refusal by the guest's provider (e.g. Gmail `5.7.30`, no DKIM) reaches
  only the sender's inbox. Found on the laptop 2026-12-05.
- More on upstream's photo mail (laptop logs, 2026-12-14): `api/sendPic.php` is otherwise unchanged; since v0.57 it only
  adds the original as a second attachment (§8d, `src/Booth/Mail/PhotoAttachments.php`). Its per-session limit
  ("Rate limit exceeded", 10 per minute) counts only successful sends, and the kiosk is one session for all guests.
  When the provider refuses (e.g. a send limit of the mail account), the guest sees the SMTP error. When the error
  text holds bytes that are not UTF-8 (a failed STARTTLS leaves TLS bytes in `ErrorInfo`), `json_encode` fails and the
  page gets an empty answer. With `dev.loglevel` 0 (errors only) nothing of the photo mail is logged; the only trace
  is Apache's access log (`POST /api/sendPic.php`, response size: a success is ~413 bytes). Guest photo mails and the
  booth's alerts share one mail account and so one send limit.
- Upstream's chroma page (`chroma/index.php`) did not load `resources/js/screensaver.js`, so `core.js` stopped at
  `createScreensaver is not defined` and `photoBooth` never existed there: the page's QR, print and delete buttons did
  nothing. The fork adds the script tag (found by T-8g-j, 2026-12-16; upstream bug since the screensaver commit
  aff8d53a).
- Upstream's gallery: when it is empty at page load, `gallery.images.php` renders only "no images" and no
  `#galimages`, so `addImage` has nowhere to add new photos until the page reloads (the booth reloads after its idle
  timeout). Left as upstream (2026-12-16).
- Upstream workflows the fork does not need are disabled, not deleted
  ([test infrastructure → GitHub Actions plan](test-infrastructure.md#github-actions-plan)).

## Layers

The component layers are defined in the FSD ([§2.4](../../Functionality/fsd.md#24-component-layering)): L2
application logic → L1 interfaces → L0 foundation, dependencies pointing downward only.

### Source layout

The print stack is one long-running PHP service, `booth-printd`, plus thin web endpoints (FSD §2.3, decided by the
owner 2026-11-28). Namespace `Photobooth\Booth\Print`, directory `src/Booth/Print/`:

| Path | FSD | Role |
|---|---|---|
| `Cups/` | §9 | CUPS status interface: job, queue and printer state through `ipptool` (IPP `Get-Jobs`, `Get-Job-Attributes`, `Get-Printer-Attributes`); job submission with `lp`; `cupsenable` / `cancel` for reconciliation only; `cancel -a` for the operator's queue release (FR-6.18). `FastReturnCheck`: the startup check of `cups-files.conf` (NFR-13.4), from `BOOTH_PRINT_CUPS_FILES_CONF` (Docker: the cups service's copy on the shared volume) or through `sudo -n cat /etc/cups/cups-files.conf` on the laptop. |
| `Query/` | §9 | Printer status query: runs the fixed `sudo` command line, stops it after `T_query_hang`, classifies each answer (*printing* / *idle* / *error* / *no answer*). |
| `Tracker/` | §5 | The job state model of §5.2 as a pure state machine: events in, state and log entries out, time from an injected clock. No I/O. |
| `Gate/` | §6 | Busy Gate decision and reconciliation (FR-6.4), auto-resume (FR-6.15). |
| `Supply/` | §8 | Paper and ink counters (`Supplies`, pure): lowered on the tracker's `done` and `sheet-used` effects, kept in `data/booth-print/settings.json`. |
| `Image/` | §8b | Print image preparation: `PrintImage` runs `bin/booth-print-image` (Python 3 + Pillow, the B-1 algorithm of FR-8b.3) as a child process, so the daemon loop keeps polling; one preparation per request, shared by all copies and resends; stopped after `T_prepare`. The prepared PNG (`data/booth-print/print-image/<request>.png`, the previous request's removed) is sent with `-o ppi=300`; on failure or timeout upstream's print image with `-o landscape -o fit-to-page`, logged as `print-image-fallback` with `level: warning` and the cause (`unreadable` / `timeout` / `failed`). Needs `python3-pil` (Debian) in every image and on the laptop. |
| `Notify/` | §8c | Mail alerts: `MailAlerts` (pure) turns state changes and lowered counts into alerts with their Appendix C texts and remembers what it alerted; `Outbox` (pure) holds them in order with retry, expiry and the size limit, and drops an alert whose problem is over (each alert's `ref`: the copy, the queue stop, or the count level; `MailAlerts::current`, FR-8c.20); `ProcessMailTransport` sends one at a time through `bin/booth-print-mail` (PHPMailer with the admin panel's `mail.*` settings, sender `mail.fromAddress`, recipient the one entered on the printer page (`mail_to` in `settings.json`, passed to the sender with each mail) or else `mail.fromAddress`) as a child process, stopped after `T_mail_send`; `MailSettings` decides "set up". Outbox and alert memory are kept in `data/booth-print/mail-outbox.json`; the switch is `mail_alerts` in `settings.json`. `BOOTH_PRINT_MAIL_CAFILE` adds a CA file for the server's certificate (test stack only; verification stays on). |
| `Service/` | — | The daemon loop (`bin/booth-printd`): socket server, timers, polling, state file. |
| `Web/` | §7, §12b | Code the web endpoints share: socket client, state reader, session checks; `ScreenText` holds the print screen wording (Appendix B) so the laptop and the phone show the same text. |

The guest side is `assets/js/booth-print.js` (built to `resources/js/` like upstream's scripts, loaded after `core.js`
on the start page, the gallery and the chroma page). It replaces `photoboothTools.printImage`, polls the state, shows
the print screen as a full-screen layer that swallows all input while a request is unfinished, marks print buttons
while busy, and loads the start page with `location.replace` when the request is finished.

- **One writer.** Only `booth-printd` changes print state. It keeps it in `data/booth-print/state.json` (written
  atomically: temp file + rename) and appends to `data/booth-print/print.log` (FR-14.1).
- **Web → service** over the Unix socket `data/booth-print/printd.sock`: one JSON request, one JSON answer per
  connection (`print`, `decide`, `set-supply`, `sheet`, `set-auto-resume`, `set-mail-alerts`, `set-mail-to`, `state`). The service answers a print request
  only after the Busy Gate has decided, so two requests cannot both pass.
- **Service → web** by polling: `api/booth/state.php` returns the state as JSON; the print screen and the printer
  status page poll it every 500 ms (`T_ui` 2 s).
- **Printer status page** (§12b): `printer/index.php` (behind `admin/admin_boot.php`, so the admin panel's login
  rule), `assets/js/booth-printer.js`, `assets/sass/booth-printer.scss`. Decisions go to `api/booth/decide.php`, the
  switch to `api/booth/auto-resume.php`, the mail switch to `api/booth/mail-alerts.php` (§8c; the alert recipient is set in the admin panel, `mail.admin_to`, FR-8c.35), counts to `api/booth/supplies.php`, the answer to "Blatt verbraucht?" to
  `api/booth/sheet.php` (POST, CSRF, `Web/OperatorEndpoint`); refused calls are logged by the service. Counter
  warnings are worded once in `ScreenText::supplyNotices` and shown on the page and as a staff notice on the print
  screen. booth-printd checks "Foto fehlt" against the prompt the evidence needs (power-cycle > wait > confirm,
  FR-12b.22, FR-12b.40), so a stale page cannot skip one. `state.php` gives the full state only with operator access.
- **Quick Settings** (§12c, the operator panel): `quick-settings/index.php` in tabs, `assets/js/booth-panel.js`. Its printer
  cards are the printer page's: both pages include `template/booth/printer-*.php` and load `booth-printer.js`, so change a
  printer function there, once. `src/Booth/Panel/` holds the rest: `PanelSettings` (the settings a phone may
  change, and only those), `Panel` (held changes, pause, event start, log), `KioskScreen` (what the kiosk reported),
  `PanelWatch` (runs inside `booth-printd`: USB bus from sysfs, internet probe, no printer query), `PanelStatus`
  (problems in order of urgency), `PanelAnswer` (the operator's part of `state.php`), `Today` (counts; prints from the
  `DONE` lines of `print.log`), `Actions`, `EventCheck`. Files in `data/booth-print/panel/`. Endpoints
  `api/booth/{panel,action,check}.php` (operator access, CSRF) and `kiosk.php` (only from the kiosk itself).
- **Alarms** (FR-12c.25–28): `Alarms` (pure: which problems, told once) runs in `PanelWatch` and keeps its memory and a
  counter in `panel/alarm.json`. The sound: photobooth-setup's `booth-alarm` in the kiosk user's session polls
  `api/booth/alarm.php` for that counter. Push: `PushSender` posts to the ntfy topic in `/etc/photobooth-push`, written by
  photobooth-setup's `native/push/install-push.sh`; without that file there is no push. ntfy.sh only gets a message ID and
  the hashed topic. Test hook: `?op=push`. The iPhone app only works when its default server equals ntfy's `base-url`
  exactly, so that is `http://debian.local:2586` (avahi) on every network; not yet tried on real phones (T-12c-y).
- **Standalone mode** (§12d): `StaffAccess` (PIN hash in `login.staff_pin`, lock and open key in `panel/staff.json`),
  `api/booth/staff.php` (kiosk only; its key is no login and nothing else accepts it), `assets/js/booth-staff.js`. The
  prompts are shared with the phone in `assets/js/booth-decision.js`. The layer carries `data-booth-staff`, which the
  print screen's input block lets through.
- **Held settings** (FR-12c.9): `my.config.inc.php` keeps the old value until the kiosk calls `kiosk.php` with
  `op: safe`; `assets/js/booth-kiosk.js` does that on the idle start screen and on a press for a new photo, then
  reloads and starts the remembered photo (`sessionStorage`). So page and server never run with different settings. The
  panel is the only other writer of the configuration besides the admin panel.
- **Upstream hooks** stay minimal: `api/print.php` hands the request to the service; one `<script>` line each in
  `index.php`, `gallery/index.php` and `chroma/index.php`; the "Drucker" button in `login/menu.php`.
- **Running it**: systemd unit on the laptop (installed by photobooth-setup); in the Docker images a supervisor
  program next to Apache/PHP.
- **Tests**: unit tests in `tests/Unit/Booth/Print/` (PHPUnit, the Tracker and the classifiers without I/O);
  integration and e2e tests against the virtual test setup ([test infrastructure](test-infrastructure.md)).
  For §12c: `?op=usb`, `net-probe`, `upload-age`, `panel-config` and `panel-commands` fake the laptop's devices, set the
  panel's settings and record reboot/shutdown; `BOOTH_KIOSK_ADDR=*` lets the test browser report as the kiosk.
  `api/booth/test.php` (only with `BOOTH_PRINT_TEST_HOOKS=1`) resets the service and sets test-only values: a delay
  before image preparation, and the tracker's time scale for a simulator clock other than `SIM_TIME_SCALE`; returns
  the service log (`?op=log`); and restarts the service (`?op=restart`: it leaves its loop and supervisor starts it
  again). The reset also forgets the counts, as on a fresh install. For §8b: a delay inside the print image
  preparation (`?op=image-delay&s=`, T_prepare timeout), a preparation that reads a missing file
  (`?op=image-unreadable`), the current request's prepared PNG (`?op=print-image`), and `?op=prepare` (POST a JPEG,
  get the PNG and the job options) for checking camera-sized photos; the simulator's `/photo?w=&h=` makes such a
  photo and `/cups/cupsfilter?o=` runs the deployed PPD's filters to the CUPS raster and compares it with the image. For §8c: `?op=mail-keep&s=` sets `T_mail_keep` and `?op=mail-send&s=` `T_mail_send`; the mail timings are scaled like the others (`T_mail_send` at least 5 s, `T_mail_retry` at least 2 s, `T_mail_keep` at least 60 s).
- **Python unit tests** for the preparation: `testing/unit/` (`python3 -m unittest discover -s testing/unit`, needs
  Pillow; CI `unit` job), comparing `bin/booth-print-image` with the B-1 reference `testing/bench/prescale-for-selphy.py`.

Work in progress on a branch, and what a session found there, is in [handover.md](handover.md) until the branch
is merged.

## Commands

Run before every commit (as upstream's `build.yml` does):

```sh
npm install && npm run build      # also formats JS/SCSS and the language file
composer cgl:ci                   # PHP code style
composer lint                     # PHP syntax
composer phpstan                  # static analysis
composer phpunit                  # PHP unit tests
npm run eslint                    # JS lint
```

The integration and e2e suites run against the virtual test setup
([test infrastructure](test-infrastructure.md#running)):

```sh
testing/run.sh test integration   # needs Docker and ../photobooth-setup (or SETUP_DIR)
testing/run.sh test e2e
```

## Conventions

- **Commit messages**: imperative summary line; FSD changes start with `FSD v<version>: <what changed>` and bump
  `fsd_version` in Appendix D with one `change_history` line.
- **Language** `[user]`: code, comments, commits and the three planes in English; guest and operator texts in German, worded
  exactly as in FSD Appendices B and C.

## Credentials

- The fork's CI reads `photobooth-setup` with a fine-grained, read-only token on that one repository, stored as a
  GitHub Actions secret of the fork.
- The event laptop is reached over SSH with a key from the development VM; `sudo` there needs a password, so
  root steps are run by the booth owner on the laptop.
- No credential, Wi-Fi password or event photo is ever committed or uploaded as a test artifact.

## CUPS behaviour the print stack relies on

Found on CUPS 2.4 in the virtual test setup, 2026-11-28 (probes against the deployed CUPS image); the requirements
they led to are named.

- **Debian restarts CUPS every night** (laptop, 2026-12-14): `logrotate.timer` runs daily at 00:00, and
  `/etc/logrotate.d/cups-daemon` does `invoke-rc.d cups restart` in `postrotate`. A job printing at that moment is
  stopped and, after the restart, CUPS runs it again from the start: the printer finished the first sheet and printed
  a second one (job 267: backend `Sending spool data` again after `Printing LAMINATE`, YMCL again, paper count one
  short later). The booth took the repeated stages as "not later" and raised a stall (`AWAIT_OPERATOR`) while the
  printer was still printing. Fix planned: rotate the CUPS logs without a restart (or not during event hours), and
  treat a restarted job's stages as progress.
- **Stopping a queue under a running print** (`cupsdisable`, IPP Pause-Printer) ends the job's backend with
  SIGTERM and kills it only after `JobKillDelay` (default 30 s). From the stop on, IPP shows the job `pending`
  (reason `job-printing`) and the printer `stopped`/`paused`; nothing tells when the backend has gone. Hence
  FR-9.15 / `T_backend_gone` 35 s: no printer status query until then.
- **Cancelling a job another user sent** (e.g. `lp` from a terminal as root) is refused for the web server user
  ("Unauthorized"). `cancel -a selphy` sends IPP Cancel-Jobs, an admin operation: on the laptop a fixed sudo line
  (NFR-15.4), in Docker allowed from the stack network in photobooth-setup's `cupsd.conf` (FR-6.18 queue release).
- **A file the filters cannot read** stops the job (`processing-stopped`, reason `job-completed-with-errors`,
  "The print file could not be opened") whatever the queue's error policy; it never reaches `aborted`.
- **`printer-error-policy=retry-job`** (deployed) never aborts a job. `aborted` comes from a backend failure under
  `abort-job` (in the simulator: printer unplugged mid-print); T-9-c switches the policy for that one test only.
- **`cups-files.conf`** is root:lp 0640, so the web server user cannot read it: the FAST_RETURN startup check
  (NFR-13.4) reads it through a fixed sudo line on the laptop, and in Docker from the copy the cups container's
  entrypoint leaves on the shared `cups-files` volume (`BOOTH_PRINT_CUPS_FILES_CONF`).
- **Incorrect media (0a)** arrives in two steps: the backend's `Printer error: Incorrect media for job (0a)` line
  first gives an ordinary printer ERROR; only when CUPS reports the job cancelled does the tracker mark the copy
  as a media mismatch (FR-5.18). Tests wait for `media_mismatch`, not for the first ERROR. The mismatch is logged
  with the cancelled job's number before the copy drops it (FR-14.1).
- **The printer error and the stopped queue arrive separately**: the backend's `Printer error` line puts the copy in
  ERROR before the next CUPS poll sees the queue stopped. Tests that need the stopped queue wait for both (T-9-f).
- **Debian's cups 2.4.2-3+deb12u10** (2026-11-29) segfaults evaluating `Require user @OWNER @SYSTEM` for an
  unauthenticated network client (Send-Document, Cancel-Job). The print stack is pinned to the laptop's u9 anyway
  (NFR-13.5); photobooth-setup's Docker `cupsd.conf` omits those lines (nobody is authenticated there, so they only
  compared a claimed user name). u10 also reports job owners as `unknown`; booth-printd does not use the owner.
- **The real printer status query exits 1 with a valid answer** (event laptop, 2026-11-29, acceptance A-1 F-A1-2):
  `Printer state: Idle`, `Media type: None`, exit 1. Until v0.46 `QueryResult::classify` used a state only with
  exit 0, so every answer became *no answer* (`STATE: -connecting-to-device`, the last line) and auto-resume never
  fired, on the paper and the ink error alike. The bench logs of P-1/B-1 kept the lines but not the exit code, so
  this was never checked; the simulator always exited 0. Now the state lines count whatever the exit code
  (FR-9.8), every query is logged with its lines and exit code (FR-14.1), and the scenarios
  `*-laptop-query` answer like the laptop. Why the printer reports media `None` (B-1: `P`) is open.
- **The real printer status query hangs while the printer prints the held photo** (event laptop, 2026-11-30,
  acceptance A-2 prints 10 and 11): `Failure to receive data from printer (libusb error -7 …)`,
  `Unable to attach to printer!`, exit 1, ~17 s, twice per print at layer changes — between *printing* answers,
  as R14 measured at P-1. No `No matching printers found`, so `QueryResult` classifies it as a hang, not as
  *unreachable*. FR-6.15 (a) up to v0.46 demanded no *no answer* between *printing* and *Idle*, so it could never
  fire on the real printer (F-A2-1); v0.47 lets hangs pass and only *unreachable* after *printing* stops it. Confirmed on the laptop in acceptance A-3 (2026-12-01): empty tray and ink out both ended in an automatic "Foto ist da" with two resp. one hang. The
  simulator's `empty-tray-laptop-hangs` scenario (real time, `hang_on_layer_change`) reproduces it; the test stack
  stops a query earlier than the laptop (`T_query_hang`), so there the booth logs the stop, not the libusb line.
- **A USB cable pulled mid-print** (event laptop, 2026-12-01, acceptance A-3 print 18): CUPS shows the job message
  `Failure to receive data from printer (libusb error -4: (12/12 from 0x82))` (`LIBUSB_ERROR_NO_DEVICE`; the
  query's hang is -7, a timeout) and does NOT stop the queue (retry-job); the SELPHY finished the photo by itself
  without the cable. Up to v0.47 the booth logged it as *unknown* and stalled 13 s later (F-A3-1). v0.48 (FR-9.16):
  `-4` is the printer error *not connected* ("Drucker nicht verbunden"), the booth stops the queue itself so
  CUPS's retry cannot resend the job after the cable is back, and auto-resume never decides it (FR-6.15 (c)) —
  rule (b) "unreachable, then Idle, no printing → Foto fehlt" would print the photo twice. The simulator's
  `unplug` emits the same line.
- **Laptop logs use two clocks**: booth-printd's `print.log` is UTC, Apache's `access.log` local time (CET =
  UTC+1). Compare them with the offset (F-A1-3 looked like "no request" until the hour was shifted).
- **Upstream's gallery loads full-size photos** with `gallery.use_thumb = false` (upstream default): ~11 MB each,
  2.5 GB for 425 photos. The browser's few connections per server were all busy, so a gallery print press and the
  state polls waited 1.5 min in the browser, and the print ran after the busy print had ended (F-A1-3). Setup turns
  on previews (photobooth-setup `setup-printer.sh` / `apply-config.php`, checked by `install-booth.sh --check`).
- **GNOME grabs the camera for the logged-in desktop user**: its `gvfs-gphoto2-volume-monitor` mounts the EOS and
  holds its USB interface, so Photobooth's gphoto2 (as www-data) fails with `Could not claim the USB device` — no
  photo, no live view. The Photobooth installer masked it only for the account that ran it; photobooth-setup's
  `install-kiosk.sh` masks it for the kiosk user (2026-11-30, first login of `photobooth_user`).
- **Photobooth's `npm run build` runs `prettier --write` on `assets/js`**: a booth JS file not in Prettier format
  shows up as a local change in the laptop's checkout after the install, and the next `install-booth.sh` stops
  (FORCE=1 needed). Keep booth JS Prettier-formatted (`booth-printer.js` fixed in 16f005bf; `booth-power.js` hit the
  same trap on the laptop 2026-12-21, fixed in 7482474f). Check a new or changed booth JS file with Prettier
  3.9.10 (the version in `package-lock.json`) before pushing; CI's `eslint` does not catch it. Upstream's
  `admin/generator.js`, `remotebuzzer-server.js` and `sync-to-drive.js` also fail `prettier --check`, but the laptop
  build left them unchanged.

## Guest print screen behaviour

- When the print screen closes, `booth-print.js` returns to the start screen with a page reload
  (`?refresh=1`, FR-7.22). A booth page loaded while "Fertig" still shows learns of the screen only at its first
  state poll (≤ 500 ms): a photo started in that gap is cut off by the reload. A guest cannot hit this while the
  screen is open (it blocks input, FR-7.14); `openBooth()` (lib/booth.ts) therefore waits until booth-printd
  reports no open print screen before it opens the booth, so every test helper that prints is covered
  (seen as T-14-a and T-12b-f failing with the result screen never coming, or "No resource with given identifier").
- Upstream reloads the page by itself `picture.time_to_live` seconds after a result is shown (`core.js`
  `resetTimeOut` → `photoboothTools.reloadPage()`); on the laptop 60 s, shorter than a print (~67 s), so the start
  screen flashed up in the last layer and the print screen came back after the reload (acceptance A-1, F-A1-1).
  `booth-print.js` replaces `photoboothTools.reloadPage` and holds any reload while the screen is open or a request
  is on its way (FR-7.23); closing after a finished request goes to the start screen anyway, a refused request
  runs the held reload. Tests use the default 90 s and short simulated prints, so only T-7-w (12 s) covers it.
- Upstream reads the settings once per page load (the admin panel's save does not reach open pages). Since
  v0.46 `state.php` sends a settings version and `booth-print.js` reloads the booth page on the idle start
  screen when it changes (FR-7.24; acceptance A-1, F-A1-5). Only `index.php` has a start stage, so the gallery
  and chroma pages never reload by themselves.
- The `Paper Feed (02)` text ("Papier leer" / "Papiereinzug gestört", FR-8.6) comes from the paper count kept
  with the copy when it entered ERROR (`at_error`), not the current count: the operator enters the refill
  during the error (F-A1-4).
- Since v0.60 the print screen can close without a page load (back to the photo view, FR-7.30): it is hidden
  with the `hidden` attribute, which needs its own rule `#booth-print-screen[hidden] { display: none }` because
  the screen's `display: flex` beats the browser's `[hidden]` style (e2e 49516454603, T-7-ag).
- Upstream's mail dialog (`photoboothTools.modal`) is a `div.modal`, not a `<dialog>`: checks for an open dialog
  must look for `.modal` too (FR-7.24, v0.60). `booth-mail.js` replaces `photoBooth.showMailForm` (core.js and
  photoswipe.js call it through that object), as `booth-print.js` replaces `printImage` and `reloadPage`; both
  wrap `photoboothTools.reloadPage` and `photoBooth.thrill`, `booth-mail.js` last (loaded after `booth-print.js`
  on `index.php`, `gallery/` and `chroma/`).
- `lib/boot.php` starts the PHP session (a file lock) on every request: a request that waits on something slow
  (upstream's `sendPic.php` on SMTP) blocks every other request of that browser until it ends or calls
  `session_write_close()` (FR-8e.6). Upstream's mail limit lives in that session: 10 sends per fixed 60 s window,
  and the kiosk is one browser, so it is a limit for the whole booth.
- PHPMailer's `Timeout` limits only the connect; each SMTP reply is waited for up to `SMTP::Timelimit` (default
  300 s, doubled for the end of DATA). A bound on the mail server's waits needs both
  (`$mail->getSMTPInstance()->Timelimit`, `sendPic.php`, FR-8e.6).
- The staff label "Für das Personal:" is CSS generated content (`.bp-hint::before`, `.bp-notice::before`), not
  element text: text walks (T-7-q) check it in the page's style rules.

## Laptop bench 2026-12-19 (fork f975a1f9, setup 79c3da2: FSD v0.88, OD15)

Owner's checks after the install (recorded in the test plan 2026-12-19: T-8h-m; the OD15 contracts themselves are
integration/e2e and passed in CI). Webspace with a download script `photo.php?f=<path/name>`.

- WebDAV section: only enable, Server-URL, Benutzername, Passwort, Verbindung testen, Ordner, QR switch, Webseite,
  Löschen; the approved German help texts; "Verbindung testen" succeeds: pass.
- Ordner `2026/Test Ordner`: kept after save; QR loading circle, then the real QR; file at `2026/test-ordner/<f>`;
  the QR scanned with a phone opens `…/photo.php?f=2026/test-ordner/<f>`: pass.
- Ordner empty: file in the root folder, QR `…/photo.php?f=<f>`: pass.
- Print with QR: printed QR = screen QR: pass. Delete on: photo gone from the webspace: pass.
- Regression: print, photo mail, gallery: pass.
- Seen and explained, no defect: photos that looked "uploaded again under a new name" after the gallery QR button were
  separate photos taken in a booth tab on the same PC (Apache access log: every `capture.php` from `/`, the gallery
  page `/gallery/` only fetched the upload state and the QR; not reproducible on the test stack, retest by the owner
  ok). The loading circle that shows briefly in the gallery's QR window until the upload state is known is
  accepted by the owner.

## Laptop bench 2026-12-18 (fork d936d83d, setup 90313f1 → e751e21)

Owner's checks right after the install; recorded in the test plan 2026-12-19 where an entry matches (T-13-g, T-8h-m, T-16b-h failing; notes on T-15-j, T-16b-a).

- `install-booth.sh --check`: every line `ok`.
- Photos and uploads: random 32-hex names, upload without `images/` and without a thumbnail, QR = Webseite + name, loading circle: pass. With WebDAV "Basisordner", "Ordner" and "Titel" set the photo lands at `<origin>/<Basisordner>/<Ordner>/<Titel>/<name>.jpg` (correct) but the QR still points at origin + name: open decision OD15 (FSD §4.4), decided 2026-12-19 in FSD v0.88 (one folder field, QR = Webseite + folder + name). `tcpdump` (T-15-s) not run.
- `booth-mode event`: everything switched, self-check all `ok` except **`FEHLER Nicht gesetzt: Loglevel`**, with every loglevel set in the admin panel (0, 1, 2) — a defect: `booth-mode` line 339 greps `app status` (`sudo -u www-data php bin/booth-mode-app status`) for `"loglevel":1`; cause (found 2026-12-19): `status` read the raw config file, which holds only values that differ from the defaults, so loglevel 1 (the default) was missing and `status` said 0. Fixed in abf5d5db (T-16b-k); on the laptop (fork e1347d0a, setup de47d32) the event self-check of 2026-12-19 says `ok Alle Event-Einstellungen gesetzt` (only `FEHLER Drucker nicht per USB verbunden`, printer not plugged in), dev mode ok.
- `booth-mode` writes `dbus-daemon[…] Activating service name='ca.desrt.dconf'` lines between its own (gsettings for the kiosk user without a session bus): harmless, to be silenced.
- Bluetooth off in event mode, the phone does not find the laptop: pass. `rfkill` is not installed on the laptop (`rfkill: command not found`), so T-15-j's `rfkill list bluetooth` cannot run as written: read `/sys/class/rfkill/*/soft` instead, or install `rfkill`.
- `booth-mode status` without sudo: `command not found` — `/usr/local/sbin` is not in a normal user's PATH. `sudo booth-mode status` works. Docs say `booth-mode status` without sudo: fix the docs or also install a link in `/usr/local/bin`.
- After a reboot: mode still `event`, data saver still on, `install-booth.sh` refuses with the event-mode message: pass. (The refusal, FR-16b.6, was dropped in FSD v0.87, owner 2026-12-19.)
- Dev mode: touch works; it says "Energieprofil und Ruhezustand wie vor dem Event-Modus" — the owner wants defined values instead (OD16).
- Not tested: desktop icons (T-16b-c), `end-event` (T-16b-i), settings privacy (T-15-m), phone requests of T-15-i, T-15-b.
- Every `install-booth.sh` run opened the welcome page: upstream's `npm run build` ends with `clean:skipwelcome` (deletes `welcome/.skip_welcome`). Fixed in setup e751e21 (touch after the build, `--check` line); not yet on the laptop (one-off: `sudo -u "$(stat -c %U /var/www/html)" touch /var/www/html/welcome/.skip_welcome`).
- Laptop paths (for commands given to the owner): fork checkout `/var/www/html`, setup checkout `~photobooth_admin/photobooth-setup`; there is no `~/photobooth`.

## Laptop bench 2026-12-19 (fork 135fa622, setup 7aad555)

Recorded in the test plan (T-16b-e, T-15-j passing; T-16b-h (a), T-16b-q partly).

- Dev and event mode with the v0.90 fixed values: pass. A blanked screen wakes on a key, not on a touch (the Acer's Elan touchscreen sends nothing GNOME counts as activity while blanked): accepted by the owner, FR-16b.9 wording changed in v0.92.
- Bluetooth: every `bluetooth` entry of `/sys/class/rfkill` soft-blocked (`1`), Wi-Fi `0`, phone does not find the laptop: pass (booth-mode writes sysfs since the laptop has no `rfkill` command).
- Power cut 3 min: red after 2 min, normal again after plugging in: pass, but with `T_power_poll` 30 s the red message stayed up to 30 s after plugging in, which staff found unintuitive → 10 s in v0.92 (`PowerCut::T_STALE` 30 s = 3 readings). Still to run: 1 min cut, the 15 min shutdown, 19 % battery, self-check (b).
- `/sys/class/power_supply` on the Acer: `ADP1` (Mains), `BAT0` (Battery) and the touchscreen pen `hid-0018:04F3:24FE.0001-battery` (type Battery, `scope` Device, capacity always 1): a power watch must skip `scope` Device, or it shuts the laptop down at once on battery.

## Laptop bench 2026-12-21 (fork 6720f0f5, setup 86e8724)

Recorded in the test plan (T-16b-h passing; T-16b-q all but the 19 % battery case).

- Update: `install-booth.sh` stopped on "local changes: `assets/js/booth-power.js`" (the Prettier trap above); FORCE=1
  as LAPTOP.md says, then fine. Its `--check` also reported a config backup in the web folder (`config/*.bak-*`):
  written by a stale copy of `dummy_setup.sh` in the admin's home folder (from before the scripts wrote backups to
  `/var/backups/photobooth-config`), not by any repo script; the FORCE install moved it, both stale copies deleted,
  LAPTOP.md now runs `dummy_setup.sh` from the setup clone only.
- Power watch at 10 s: a 171 s cut turned the kiosk red, gone ~5 s after plugging in; a 60 s cut showed nothing; the
  15 min shutdown worked the day before (30 s poll: 15 min 3 s after the cut, from `/var/log/booth-mode.log`).
- Self-check (b): printer off + `BOOTH_MODE_DF_GB=9` → FEHLER for the USB printer and "Nur 9 GB frei", the other six
  items ok, mode still event.
- Upstream's admin reset ("Zurücksetzen" section): the switches only choose; "Speichern" deletes nothing, only the
  **Zurücksetzen** button does (after a confirm dialog). It deletes `*.jpg`, `*.mp4`, `*.gif` in `images`, `thumbs`,
  `print`, `tmp` (incl. `tmp/deleted`), `test`, `keying`, `qrcodes`, plus `db.txt`, the gallery metadata cache and
  Photobooth's logs (then logs each deleted file name into the fresh `main.log`); with its switches also
  `printed.csv`/`print.count` and the mail address file. It never touches the booth's own folders
  (`data/booth-print/mail-copy`, `print-image`, `print.log`, `data/booth-upload/state`) nor the kiosk Chromium's cache,
  which held ~480 entries for photo, thumbnail and print URLs. The manual removal of those is in setup LAPTOP.md
  ("After the event: photo copies the admin reset leaves"); doing it in `booth-mode end-event` would be an FSD change.
