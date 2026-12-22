# Phase 4 acceptance on the event laptop — test log

Results of the acceptance runs on the real booth (FSD §3 Phase 4, §17.4).
Times are local (CET). Raw evidence stays on the dev VM under
`test-results/acceptance-<date>/` (ignored by git): the booth's `print.log`,
`state.json` and `settings.json` copied from the laptop's
`data/booth-print/`.

## Run A-1 — 2026-11-29

**Install.** Laptop at photobooth-setup `32944c4`: `setup-printer.sh`, then
`install-booth.sh` (fork `70637313`, FSD v0.45), sudoers drop-in installed by
hand. `booth-printd` started 20:29:28, startup check `FAST_RETURN` ok,
auto-resume on. Print stack CUPS 2.4.2-3+deb12u9, Gutenprint 5.3.4.
Laptop config: `picture.time_to_live` = 60 s.

### Print 1 — normal print (request `193126-00ee0c`, CUPS job 130)

| Time | Event | s after CUPS accepted |
|---|---|---|
| 20:31:26.4 | print request, image prepared in 2.6 s | — |
| 20:31:29.3 | CUPS accepted | 0 |
| 20:31:31.2 | Feeding Paper | 1.9 |
| 20:31:46.5 | Printing YELLOW | 17.2 |
| 20:31:58.7 | Printing MAGENTA | 29.4 |
| 20:32:09.9 | Printing CYAN | 40.6 |
| 20:32:21.2 | Printing LAMINATE | 51.9 |
| 20:32:33.5 | job completed → DONE, request finished | 64.2 |

- **Pass:** every stage shown on the booth screen in order; print is fine and
  crisp (owner).
- **Fail — F-A1-1, print screen flickers to the start screen.** During the last
  stage ("Schutzschicht") the booth showed the start screen for a split second,
  then the print screen again with the same stage. The log shows no stage
  change or state gap at that moment.
  **Cause:** upstream's result-page auto-reload (`picture.time_to_live`, 60 s on
  the laptop) is not stopped while the print screen is open. It fires 60 s
  after the photo is shown (`core.js` `resetTimeOut` → `reloadPage()`), which
  for a ~67 s print lands in the last layer. After the reload the start page
  polls the booth state and opens the print screen again. In the tests
  `time_to_live` was the default 90 s and the simulated prints are short, so
  the reload never fell into a print.
  **Fix to make:** while the print screen is open, upstream's auto-reload must
  not run (defer it until the screen closes; the close already goes to the
  start screen, FR-7.15). Add an integration test with `time_to_live` shorter
  than the print. FSD: §7 print screen must stay open, uninterrupted, until the
  request is finished — check whether an existing FR covers it, else add one.

### Print 2 — empty paper tray (request `193735-680626`, CUPS job 131)

| Time | Event |
|---|---|
| 20:37:35.8 | print request |
| 20:37:38.8 | CUPS accepted |
| 20:37:40.8 | Feeding Paper |
| 20:37:53.1 | CUPS printer error `Paper Feed (02)` → ERROR, queue stopped |
| 20:37:54–20:38:54 | printer query every ~1.1 s: *error* `Paper Feed` (54×) |
| 20:38:55 | query: *no answer* `STATE: -connecting-to-device` — from here on |
| 20:39:01 | operator sets *paper left* = 2 on the phone |
| 20:39:24, 20:39:46 | query: *no answer* `libusb error -7` (21 s apart, like the layer-change hangs of R14) |
| 20:39:47–20:43:41 | query: *no answer* `STATE: -connecting-to-device` (≈210×) |
| 20:43:44 | operator "Foto ist da" → job 131 cancelled, queue enabled, DONE; paper 2 → 1 |

- **Pass:** the error was recognised and shown correctly (owner); the queue
  stopped, the job stayed pending, the query ran only while the queue was
  stopped (FR-9.11); the operator decision was applied and the queue
  re-enabled.
- **Pass (to confirm by owner):** the printer printed the held photo by itself
  after the full cassette was put back (A4), and exactly one photo came out.
- **Fail — F-A1-2, the resumed print is not recognised automatically.** With
  auto-resume on, FR-6.15 (a) expects "Foto ist da" by itself once the query
  sees *printing*, then *Idle*. The query never saw either: from about one
  minute after the error until the operator's decision (≈4 min 50 s), every
  query ended after ~0.1 s with only `STATE: -connecting-to-device` (classified
  *no answer*), also long after the photo must have been out. So the booth
  correctly fell back to FR-6.15 (c), "the operator decides". In P-1 and B-1
  the same query showed *printing → Idle* for the held photo (§17.3.2), so this
  is new on the installed laptop.
  Owner: exactly one photo came out; times of tray out / in not noted.
  **Cause (found 2026-11-29 21:00).** One manual query on the idle printer
  afterwards answered correctly but ended with **exit 1**:

  ```
  INFO: Printer state: Idle
  INFO: Media type: None
  STATE: -connecting-to-device
  exit 1
  ```

  The booth (`QueryResult::classify`) uses a `Printer state:` line only when
  the exit code is 0; otherwise the result is *no answer* with the last line
  as text — exactly the `STATE: -connecting-to-device` logged ≈260 times. So
  the printer most likely answered *printing* and then *Idle* all along, and
  the booth threw it away. In the B-1 query log (laptop
  `~/b1-p3-empty-tray-20261127-190127/printer-status.log`) the media type was
  always `P`; exit codes were not recorded there, so "an answer exits 0" was
  never checked on the real printer. The simulator (`selphy_sim.py`) always
  exits 0 with an answer and reports `Media type: None` only with the ink
  cassette missing. Not yet known: why the printer reports media `None` now
  (ink cassette and paper were in), and whether the exit code is 1 only with
  media `None`.
  Kernel log 20:36–20:45: no entries (no USB re-connect). CUPS `error_log`:
  20:37:52 `[Job 131] Printer error: Paper Feed (02)`, 20:37:53 `Backend
  returned status 4 (stop printer)` — as in B-1.
  **Fix to make (FSD change from this finding, FR-9.8/FR-9.9):** classify by
  the `Printer state:` / `Printer error:` lines whatever the exit code; *no
  answer* only when no state line came (hang, `libusb` failure, printer not
  found). Log every query's full output and exit code (FR-14.1). Simulator:
  answer with `Media type: None` and exit 1 as the real printer does; an
  integration test for FR-6.15 (a) with that answer.
  **Next on the laptop:** after the fix, repeat the empty-tray case
  (§17.4 item 3/8) and check that auto-resume decides "Foto ist da" by itself.
### Print 3 — ink cassette missing (request `195109-a164e3`, CUPS job 132)

Auto-resume switched off and on again by the owner at 20:43:58/59 (on for this print).

| Time | Event |
|---|---|
| 20:51:09.4 | print request; image prepared in 2.7 s |
| 20:51:12.3 | CUPS accepted |
| 20:51:14.5 | Feeding Paper |
| 20:51:16.6 | CUPS printer error `No Ink (07)` → ERROR, queue stopped |
| 20:51:17–20:51:43 | query: *error* `No Ink` (24×) |
| 20:51:44 | query: *no answer* `STATE: -connecting-to-device` from here on (cassette back in, printer printing) |
| 20:52:17 | query: *no answer* `libusb error -7` (layer-change hang, R14) |
| 20:52:48 | operator "Foto ist da" → job 132 cancelled, queue enabled, DONE, start screen |

- **Pass:** error recognised and shown; the printer printed the held photo by
  itself once the cassette was back (A4); after "Foto ist da" the booth went
  to the start screen (FR-7.15); exactly one photo (owner).
- **Pass:** cancel + `cupsenable` after a decision work on the real queue:
  after print 2 the queue was enabled at 20:43:44 and print 3 was accepted
  and sent normally; after print 3 the queue is enabled and empty again.
- **Fail — same as F-A1-2:** no automatic decision; the query pattern is the
  same (error lines, then only `STATE: -connecting-to-device`), so the same
  cause (exit code ≠ 0 discards the state line).

- **Note:** *paper left* is now 0 after print 3 (was 1) (set to 2 at 20:39 and lowered by the DONE).
  If the cassette is full, set 18 on the phone before the next prints.

### Prints 4 and 5 — gallery page open while a print runs (§17.4 item 4; requests `200647-c134f1`, `200834-693a56`, jobs 133, 134)

Owner: paper left set to 5 (20:02:56); `picture.time_to_live` set to 90 (the admin panel's maximum) until
the FR-7.23 fix is installed. Context `[user]`: guests never open the gallery; only the operator does, e.g.
to reprint a photo.

| Time | Event |
|---|---|
| 20:06:47.4 | print 4 from the booth (new photo); image prepared in 3.0 s |
| ~20:06:48 | operator presses print on an older photo in the gallery on the phone (during the image preparation, owner) — the phone shows "Druckauftrag gesendet" |
| 20:06:50.4–20:07:47.7 | print 4: every stage, DONE; the phone stays on "Druckauftrag gesendet" the whole time, while the booth shows its own stages |
| 20:07:47.7 | print 4 finished, booth start screen |
| 20:08:34.6 | print 5 request (the gallery photo) reaches booth-printd — 47 s after print 4 finished; booth and phone show the print screen; prints normally to DONE 20:09:34.8 |

- **Pass:** both prints clean; one photo each; paper 5 → 3.
- **Fail — F-A1-3, a gallery print pressed during a running print is not refused but carried out
  later.** FR-6.8 expects the busy notice and no print. booth-printd logged no busy answer for the
  press: the phone's request reached the print service only at 20:08:34, about 1.5 min after the press,
  and was then accepted because the booth was free. Meanwhile the phone's print screen did not follow
  the booth's stages (its state polls did not update it).
- **Cause (laptop Apache access log, analysed 2026-11-30; Apache logs local time, CET = UTC+1):** the
  request was held back **in the browser**, not on the server. The gallery device (a PC on the home network,
  user agent Chrome on "Windows NT 10.0", i.e. a PC or a phone in desktop mode) opened `/gallery/` at
  20:05:56 UTC; with upstream's default `gallery.use_thumb = false` the gallery loads every photo at full
  size: 425 requests, 2.53 GB, 20:05:56–20:09:38. From 20:06:44 to 20:08:33 the log has **no** other
  request from that device — no `state.php` poll, no `print.php`: the browser's few connections per
  server were all busy with images. At 20:08:33 the queued calls arrived at once (`print.php`, ~15
  `gallery.php?status`, `state.php`), and booth-printd, then idle, accepted the print — correct server
  behaviour for a request that arrives while the booth is free. The PHP session lock is ruled out.
  **Remedy (owner 2026-11-30):** `gallery.use_thumb = true` (upstream option; thumbnails already exist,
  1260 px), set by the setup; no new requirement for late requests.

### Print 6 and request 7 — three copies (§17.4 item 2; requests `201743-59a2f4`, `202043-eb6550`, jobs 135–138)

- 20:17:43 print 6, single copy, clean (paper 3 → 2).
- **Fail — F-A1-5, admin changes reach an open booth page only after a reload.** The owner set
  `print.max_multi` to 3 in the admin panel; the booth page kept offering no copies choice until it was
  reloaded. Upstream behaviour (the page gets the configuration once, at load). At the 2026-11-19 event the
  opposite happened: copies turned off in the admin panel, the booth still offered them, and printing
  failed. With the fork, `api/print.php` clamps the copies to the current `max_multi` (FR-7.16), so a stale
  page now prints fewer copies than chosen instead of failing — still not what the guest chose.
- 20:20:43 request 7, 3 copies: copy 1 clean (20:21:42 DONE), "Kopie 1 von 3 fertig" then copy 2 started
  by itself 3 s later (20:21:45), copy 2 clean (20:22:42 DONE), copy 3 started 3 s later (FR-7.19 **pass**).
- Copy 3: the tray was empty — 20:22:59 `Paper Feed (02)` → ERROR with *paper left* 0, so "Papier leer"
  (FR-8.6 **pass**). 20:23:43 the operator refilled and entered 2 on the phone; the printer printed the held
  photo by itself; the query saw only *no answer* again (F-A1-2, fixed); 20:24:33 operator "Foto ist da"
  → DONE, start screen. Three photos, no duplicate.
- **Fail — F-A1-4, the error text changes after the refill.** After the operator entered the new count
  (2), the booth screen switched from "Papier leer" to "Papiereinzug gestört" while the printer was printing
  the held photo. Cause: `ScreenText::forState` chooses the `Paper Feed (02)` text from the *current* paper
  count, not the count when the error happened. Fix to make: keep the count at the error with the copy and
  use that (FR-8.6 to say so); unit test.

### Other checks

- §17.4 item 10: the printer page opened on the phone from the address on the booth label shows the login
  page — **pass** (owner).
- Camera live view works as before the install — **pass** (owner).

## Run A-2 — 2026-11-30 (fork 70637313, FSD v0.45, plus `gallery.use_thumb = true` set by the owner)

Laptop not yet on the v0.46 fix round; only items the fix round does not touch.

### Print 8 — gallery open while a print runs, again (§17.4 item 4, F-A1-3 retest; request `173150-ff7183`, job 139)

- Gallery reloaded with previews: loads quickly (owner).
- 17:31:50 UTC print from the booth; the gallery showed the print status as soon as the booth print started, so
  no print could be started from it (FR-6.9); booth-printd logged one request only, every stage, DONE
  17:32:58. **Pass** — F-A1-3 closed by the gallery previews.
- Paper count now 0 (refill warning on the phone expected).

### Install of the v0.46 fix round (2026-11-30 ~19:05 local)

- photobooth-setup 93827f4, `sudo FORCE=1 ./native/install-booth.sh` (the first run refused: the build's
  `prettier --write` had rewrapped one line of `booth-printer.js` at the A-1 install; formatted in the fork,
  16f005bf). Checkout on fork 0ed447d7; booth-printd, Apache, CUPS, go2rtc active; FAST_RETURN check ok.
- Web server (NFR-15.8), checked over ssh: `/.git/HEAD`, `/src/…`, `/config/my.config.inc.php`, `/data/`,
  `/data/booth-print/state.json`, `/bin/booth-printd` → 403; booth, gallery, photos, thumbnails, assets,
  backgrounds, `vendor/Seriously` → 200; `/printer/` → login. **Pass.**
- `picture.time_to_live` 60 (owner).

### Print 9 — normal print, A-1 print 1 repeated (request `180814-64d62b`, job 141; times UTC)

- 18:08:14 request; every stage; DONE 18:09:14. No flicker back to the start screen (owner). **Pass** —
  F-A1-1 closed (FR-7.23).

### Print 10 — empty tray, A-1 print 2 repeated (request `181000-44f3d9`, job 142; times UTC)

| Time | Event |
|---|---|
| 18:10:17.6 | `Paper Feed (02)` → ERROR (paper count 0) |
| 18:10:18.7 | query: *error* `Paper Feed` (exit 1 — now read, FR-9.8) |
| 18:10:50.4 | query: *printing* (tray refilled, printer prints the held photo) |
| 18:11:07.5 | operator enters paper 1 on the phone |
| 18:11:15 / 18:11:41 / 18:12:01 | query: *no answer* — `libusb error -7` after ~17 s each, alternating with *printing* at 18:11:16, 18:11:42 |
| 18:12:03.1 | query: *idle* |
| 18:12:33.2 | operator "Foto ist da" → DONE; one photo |

- **Pass:** the query is read correctly now (F-A1-2's exit-code part fixed): error → printing → idle; the
  phone showed the printer state correctly (owner).
- **Fail — F-A2-1, auto-resume still does not decide.** FR-6.15 (a) needs *printing* then *Idle* "with no
  *no answer* period in between". On the real SELPHY the query hangs ~17 s (`libusb error -7`) at layer
  changes while it prints — known since P-1 (R14: twice per print) — so the evidence always has a gap and (a)
  can never fire. All three gaps here were hangs (*why: hang*), none *unreachable* (the printer was never
  off). **Fix (owner approved 2026-11-30, FSD v0.47):** FR-6.15 (a) allows query hangs while the printer
  prints; only the printer being *unreachable* after *printing* sends the decision to the operator. Tests
  T-6-n (reworded), T-6-s, T-6-t (simulated laptop query hanging at layer changes).
- F-A1-4 (text after the refill): not observed in this print — see print 11.

### Settings change on the open booth page (A-1 F-A1-5 repeated, ~18:15–18:22 UTC)

- With the booth idle on the start screen, the owner changed the copies setting in the admin panel: the
  booth page reloaded by itself and the copies choice changed accordingly (FR-7.24). **Pass** — F-A1-5
  closed.

### Print 11 — empty tray again, still on 0ed447d7 (request `182304-913e53`, job 143; times UTC)

- 18:23:21 `Paper Feed (02)` → ERROR, "Papier leer"; query *error* `Paper Feed` until 18:24:28; *printing*
  from 18:24:29 (tray refilled); 18:24:44 operator enters paper 2 — **the booth kept "Papier leer"**
  (owner). **Pass** — F-A1-4 closed (FR-8.6 count at the error).
- Query while the held photo printed: *printing*, hang (`libusb error -7`, 18:24:55), *printing*, hang
  (18:25:19), *printing*, *idle* from 18:25:25; operator "Foto ist da" 18:25:31; one photo. Auto-resume
  did not decide — expected on 0ed447d7 (F-A2-1); the same evidence gives "Foto ist da" under v0.47
  (two hangs, never unreachable). Matches R14 (two hangs per print).

### Owner notes for later (not part of this fix round)

- The printer page (phone) should look clean and fit the Photobooth pages; it must not look AI-generated.
  The owner will specify this later; it is a new feature request, so not before the current version is
  deployed and accepted.

### Fixes from A-1 (FSD v0.46, owner approved 2026-11-29)

- F-A1-1 → FR-7.23: `booth-print.js` holds upstream page reloads while the print screen is open. Test T-7-w.
- F-A1-2 → FR-9.8, FR-14.1: state lines count whatever the exit code; each query logged with its lines and exit
  code; simulator scenarios `empty-tray-laptop-query`, `no-ink-laptop-query`. Tests T-9-r (unit), T-6-r.
- Security finding (laptop web server served config backups, `.git`, source, `data/` listing) → NFR-15.8:
  photobooth-setup `native/booth-apache.conf` installed by `install-booth.sh`, config backups to
  `/var/backups/photobooth-config/` (root only), old `config/*.bak*` moved there, `--check` line. `vendor/` is
  blocked too (PHP libraries; upstream's own `.htaccess` denies it), except `vendor/Seriously` for the chroma page. Tests T-15-h
  (integration), T-15-i (bench). Owner to change the FTP and admin passwords.
- F-A1-4 → FR-8.6: the copy keeps the counts of the moment it entered ERROR (`at_error`); the `Paper Feed
  (02)` text uses them. Test T-8-u (unit).
- F-A1-5 → FR-7.24 (owner approved 2026-11-29): `state.php` reports a settings version (mtime + size of
  `config/my.config.inc.php`); `booth-print.js` reloads the page once it is on the idle start screen (no
  photo, result view, dialog or print screen). Test T-7-x.
- F-A1-3 (gallery press carried out later): cause found 2026-11-30 — browser connections saturated by the
  full-size gallery images (see print 4/5 above). Owner 2026-11-30: option 1, gallery previews
  (`gallery.use_thumb = true`); turned on on the laptop by the owner, set by photobooth-setup
  `setup-printer.sh` / `apply-config.php`, checked by `install-booth.sh --check`. No new requirement for
  late print requests.
- Test helper: `openBooth()` retries a navigation interrupted by the page's own return to the start screen
  (T-5-r failed on it once in the v0.46 run).
- To repeat on the laptop after installing the fix: print 2 and print 3 (auto-resume decides by itself), print 1
  with `time_to_live` 60 s (no flicker), `install-booth.sh --check` (web server and gallery preview lines `ok`),
  print 4/5 again: a gallery print pressed during a booth print gets the busy notice.


## Run A-3 — 2026-12-01 (fork a4f01a21, FSD v0.47; photobooth-setup 3ec426a + kiosk 9e392c2)

Raw logs: `test-results/acceptance-20261201/` (booth-printd `print.log` lines of prints 12–13; the kiosk's
touch states sampled once a second). Times UTC.

### Install of v0.47 and the kiosk (owner, ~15:30–16:40 local)

- `install-booth.sh` (FORCE=1 — the only local changes were the build's Prettier rewrap of
  `booth-printer.js`, identical to 16f005bf, and the RemoteStorageService patch): checkout a4f01a21, all
  checks `ok`; afterwards the only local change is the RemoteStorageService patch, so the next install needs
  no FORCE. booth-printd started with FAST_RETURN check `ok`, auto-resume on; config, `.git`, `data/` → 403.
- photobooth-setup kiosk (`install-kiosk-system.sh`, `booth-touch.sudoers` by hand, `install-kiosk.sh`): all
  7 checks `ok`. Reboot: auto-login as `photobooth_user`, kiosk starts by itself, touch dead until the booth
  page shows. First version kept touch on in GNOME's overview and with a second Chromium window (it only
  checked that some kiosk window showed the booth) → fixed the same day (front window + overview closed);
  retest: overview, Ctrl+T new tab, another Chromium window, Alt+F4 → locked within 1 s; booth page in front →
  unlocked; side volume-up → unlocked exactly 180 s, then locked. **Pass.** A normal Chromium in the kiosk
  account asks for the login keyring (auto-login does not unlock it); owner: leave it (the kiosk itself uses
  no keyring).

### Print 12 — empty tray, A-2 print 10 repeated (request `160948-9fee58`, job 145)

| Time | Event |
|---|---|
| 16:10:06.2 | `Paper Feed (02)` → ERROR (paper count 0) |
| 16:10:07–16:11:59 | query: *error* `Paper Feed` (101×) |
| 16:11:59.3 | operator sets *paper left* = 2 on the phone |
| 16:12:01.5 | query: *printing* (tray refilled, the held photo prints) |
| 16:12:12–29, 16:12:36–53 | query: *no answer* — `libusb error -7`, ~17 s each (hangs), *printing* in between |
| 16:12:56.9 | query: *idle* → automatic decision "Foto ist da" (*Drucker hat gedruckt*) → DONE, queue re-enabled; paper 1 |

- **Pass** — one photo (owner), no operator decision. F-A2-1 closed for the empty tray (FR-6.15 (a), v0.47).

### Print 13 — ink cassette out, A-1 print 3 repeated (request `161413-baef69`, job 146)

| Time | Event |
|---|---|
| 16:14:20.7 | `No Ink (07)` → ERROR |
| 16:14:21–16:14:45 | query: *error* `No Ink` (22×) |
| 16:14:46.6 | query: *printing* (cassette back in, the held photo prints) |
| 16:15:13–30 | query: *no answer* — `libusb error -7`, ~17 s (hang) |
| 16:15:42.0 | query: *idle* → automatic decision "Foto ist da" → DONE; paper 0 |

- **Pass** — one photo (owner), no operator decision. F-A2-1 closed for the ink error.
- Note: the paper counter is now 0 (set to 2 before print 12, two prints since); set the real count on the
  phone before the next prints.

### §17.4 item 12 (partly) and a local security finding

- Event LTE router: Wi-Fi security set to WPA2 only (owner) — meets NFR-15.1 by the router setting. The scan
  half (WPA-FLAGS none, RSN ccmp/psk) is still to do when the event router is in range of the laptop.
- NFR-15.5, config side: no Wi-Fi password anywhere in the Photobooth config; only the network name
  (`webserver.ssid`, shown under the QR code by upstream). Labels and a decoded result-screen QR still to
  check by the owner.
- Finding: `config/` and `my.config.inc.php` were mode 755 — readable locally by every account, including
  the auto-login kiosk account (FTP/mail passwords, login hash; the web server already refused them, 403).
  Owner set 750 / 640 by hand; photobooth-setup `install-booth.sh` now sets and checks it.

### §17.4 item 6 — network down (owner switched the Wi-Fi off; times UTC)

- **6a, print 14 (request `170047-9aed96`, job 147), Wi-Fi off during the print (NFR-13.3):** SENT 17:00:50.9 →
  FEEDING 17:00:52.7 → YELLOW 17:01:00.9 → MAGENTA 17:01:13.1 → CYAN 17:01:25.3 → LAMINATE 17:01:35.6 → DONE
  (`job completed`) 17:01:47.8; every stage on the booth, photo out (owner). **Pass.**
- **6b, print 15 (request `170239-0126a7`, job 148), Wi-Fi still off (FR-12b.20):** `Paper Feed (02)` 17:02:56;
  on the laptop's own printer page (admin login → menu → "Drucker", browser `::1`, the kiosk) the owner
  switched auto-resume off (17:04:28), refilled, the held photo printed (one hang), idle 17:05:31; "Foto ist
  da" + confirm on the laptop 17:05:44.9 → DONE, queue re-enabled; one photo. Laptop page buttons work
  (owner). **Pass.**
- After the test auto-resume is still **off** and the paper counter at 0 — owner to switch auto-resume on and
  set the real count.

### §17.4 item 7 — two devices decide the same error (print 16, request `171133-7bd85e`, job 149; times UTC)

- Auto-resume off. `Paper Feed (02)` 17:11:50; refilled, held photo printed (two hangs), idle 17:13:45. Both an
  iPhone and a Windows PC (Chrome, on the home network) had the printer page open and "Foto ist da" at its
  confirmation step; the PC confirmed first at 17:13:54.5 → one decision, DONE, one photo.
- The moment the first confirmation went through, the confirmation step on the other device went away by
  itself (the page follows the state), so the second device could not send a decision — the log has a single
  `decision` line and no refused one. **Pass** (FR-12b.18: only the first decision applied, no duplicate).
  The server-side "first wins" refusal of a second decision that does arrive is covered by T-12b-o
  (integration, passing); on the real booth the page made it unreachable.

### §17.4 item 9 — FAST_RETURN line removed (print 17, request `171752-a73899`, job 150; times UTC)

- Owner commented out `SetEnv FAST_RETURN 0` in `/etc/cups/cups-files.conf` (copy in
  `/root/cups-files.conf.before-item9`) and restarted CUPS and booth-printd: startup check 17:16:16.5
  `fast-return-check: missing` (warning); the printer page showed "Druckstatus unzuverlässig – FAST_RETURN nicht
  gesetzt" (NFR-13.4, FR-12b.19). **Pass.**
- Print: FEEDING 17:17:57.8; CUPS reported `job completed` at 17:18:06.0 while the printer was still feeding —
  fast return active — → `complete-early`, `AWAIT_OPERATOR` ("status unclear"), no "Fertig" (FR-5.4). After the
  photo was out the owner confirmed "Foto ist da" from the PC 17:18:54.2 → DONE, "bitte Foto entnehmen", one
  photo. **Pass.** (Before the print the owner set paper 2 and switched auto-resume back on.)

### §17.4 items 1 and 11 — consecutive single prints, backend attached until the end

- Item 1 **accepted by the owner** (2026-12-01): the prints of A-1 to A-3 all showed every stage in step with the
  printer. Not done as 10 prints in one go. Evidence from booth-printd's log on the laptop (29.11.–01.12., 21
  jobs): 11 clean single prints with every stage FEEDING → LAYER_1…4 → DONE, DONE always after LAYER_4; no DONE
  before LAYER_4 anywhere; the only early completion is job 150 (item 9, FAST_RETURN removed on purpose).
- Item 11 (NFR-13.2): same evidence — with `FAST_RETURN 0` CUPS never reported a job complete before the last
  layer. **Pass.**

### §17.4 item 2 — one request with 3 copies

- **Pass, accepted by the owner (2026-12-01)** on A-1 request 7 (2026-11-29, jobs 136–138): each next copy started
  by itself ~3 s after "Kopie k von 3 fertig – bitte Foto entnehmen" (FR-7.19); copy 3 hit the empty tray
  ("Papier leer", FR-8.6), refill, held photo printed, operator "Foto ist da"; three photos, no duplicate. The
  text fault seen there (F-A1-4) was fixed in v0.46 and confirmed in A-2 print 11.

### §17.4 item 5 — USB cable pulled mid-print (print 18, request `172643-6e505c`, job 151; times UTC)

| Time | Event |
|---|---|
| 17:26:48 | FEEDING, then YELLOW, MAGENTA |
| 17:27:15.8 | cable pulled: CUPS job message `Failure to receive data from printer (libusb error -4: (12/12 from 0x82))` — logged only as *message-unknown*; no printer error |
| 17:27:28.7 | stall detection: `LAYER_2 → AWAIT_OPERATOR`; booth showed the stall text (owner), not "Drucker nicht verbunden" |
| 17:27:49.4 | owner "Foto ist da" from the PC → DONE; the SELPHY had finished the photo without the cable; one photo |

- Outcome **pass** (no automatic decision, the operator decided, exactly one photo); text **fail — F-A3-1**: the
  "printer not connected" trigger in Appendix B was only *assumed*; the real sign is libusb error -4
  (`LIBUSB_ERROR_NO_DEVICE`, unlike the query hangs' -7 = timeout). Fix approved by the owner 2026-12-01: a CUPS
  message with `libusb error -4` puts the copy into ERROR "Drucker nicht verbunden" (hint "USB-Kabel und Strom
  prüfen."), and auto-resume never decides for it — the SELPHY can finish the photo without the cable, so FR-6.15
  (b) "unreachable, no printing seen → Foto fehlt" would print it twice. Repeat item 5 after the fix.

### §17.4 item 8 — paper counter

- **Accepted by the owner (2026-12-01)**: counter used throughout A-1 to A-3 (entries, low/zero warnings, "Papier
  leer" at count 0 — prints 10–12, A-1 request 7). Final check, print 19 (request `174241-8f1994`, job 152, 17:42
  UTC): counter 1, tray really empty → `Paper Feed (02)` → **"Papiereinzug gestört"**, as expected for a wrong count
  (FR-8.6). Owner ended it with "Foto ist da" (counter 0 afterwards). Not run as one scripted 3-sheet sequence.

### §17.4 item 3a — paper cassette removed before the print (print 20, request `174506-c1fc9f`, job 153; times UTC)

- 17:45:10.0, 0.6 s after the job was sent: the printer reported `Paper Feed (02)`, not `No Paper (03)` → with the
  count at 2 (entered 0.1 s before) the booth showed **"Papiereinzug gestört"** instead of "Papierkassette fehlt".
  The text comes from the printer's code, not the booth; owner: acceptable → Appendix B note (v0.48).
- Cassette back in: the held photo printed (one query hang), idle 17:46:52.9 → automatic "Foto ist da", one photo
  (owner). **Pass** with the note above.

### §17.4 item 3b — paper and ink cassette both removed (print 21, request `174853-f288cf`, job 154; times UTC)

- 17:49:00.3 `No Paper and Ink (09)` → ERROR, **"Papier- oder Farbkassette fehlt"** on booth and phone (owner).
  After the ink cassette went back in the query reported `No Paper` (the first real `03` seen); the booth kept the
  09 text, as the copy keeps the error it entered with. Both back in: the held photo printed (two query hangs),
  idle → automatic "Foto ist da" 17:50:50.2, one photo. **Pass.**
- Note (owner): the printer's own display only said "make sure that the paper cassette contains paper and is
  inserted correctly" — the booth's text is more precise; no FSD change.
- Item 3 summary: 02 (empty tray, count 0 and > 0), 03 (as 02, see 3a), 07, 09 provoked on the real printer and
  passed. Not provoked: 06 (no empty cassette), 05/08/0a (no other sizes), 0b paper jam and 0c torn ink sheet
  (would risk the printer) — covered by the simulator tests (T-5-o/p, T-6-m, T-7-q walk).
- Item 3 **done** (owner 2026-12-01: no empty cassette or other sizes available).
- 06 happened for real in A-4 (print 24) and 0b (real paper jam) in A-7 (2026-12-14): both passed; A-7 found
  F-A7-2 (automatic resend after the power cycle blocks clearing the jam).

### Bench rows checked on the laptop (2026-12-01)

- T-15-g (NFR-15.7): from the dev VM on the home LAN, `http://<laptop>:631/` — no connection. **Pass.**
- T-15-i (NFR-15.8): from the same LAN, `/config/`, `/config/my.config.inc.php`, `/.git/HEAD`, `/src/`, `/data/`,
  `/data/booth-print/state.json`, `/vendor/` → 403; `/printer/` → 302 (login); `/` → 200. **Pass.**
- T-15-f (NFR-15.4): `sudo -l -U www-data` (owner) — the five print-stack lines from `booth-print`, fixed, no
  wildcards; plus upstream's `shutdown -h/-r now` and `systemctl start|stop go2rtc.service` (live preview in use,
  go2rtc active). Owner: keep them → NFR-15.4 amended (v0.48). **Pass** against v0.48.
- T-6-j (operator decides while a query runs): not hit on the real printer (no decision fell into a running
  query in 14 decisions); covered by integration T-6-i. Owner accepted it as covered (2026-12-01).
- T-13-e (CI queue set up by photobooth-setup's script): later, non-blocking (owner).
- Recorded as passing from this run: T-13-b (item 11), T-13-c (item 6a), T-5-s (prints 12, 13, 20, 21),
  T-13-g and T-15-c (`install-booth.sh --check`).

## Run A-4 — 2026-12-02 (fork 8ee408c4, FSD v0.48, then 94e86117, FSD v0.49; photobooth-setup 0030ff6, then b2de5a8)

Owner at the booth, ~16:30–17:20 local; I read `print.log` / `state.json` over ssh after each step. Times UTC.

### Install of v0.48

- `git pull && sudo ./native/install-booth.sh` (owner): no `FORCE` needed. `/var/www/html` at 8ee408c4, only local
  change the known RemoteStorageService patch; booth-printd started 15:34:01, FAST_RETURN check ok, auto-resume
  on; `config/my.config.inc.php` → 403, `/` → 200. Paper counter was 0 → owner set 2.

### §17.4 item 5 repeated — USB cable pulled mid-print (print 22, request `153708-a11074`, job 155)

| Time | Event |
|---|---|
| 15:37:11 | job 155 accepted; FEEDING 15:37:13, YELLOW 15:37:33, MAGENTA 15:37:45 |
| 15:37:49 | cable pulled: CUPS `Failure to receive data from printer (libusb error -4: (12/12 from 0x82))` → `printer-error`, **ERROR "Drucker nicht verbunden"** on the booth at once (owner); booth disabled the queue (`queue-disabled`, reason `not-connected`) |
| 15:37:52 → | query: *printer not found* (unreachable); auto-resume on, **no automatic decision** |
| 15:38:54 | cable back; the SELPHY had finished the photo; owner "Foto ist da" → job 155 cancelled in CUPS, queue re-enabled, DONE, counter 2 → 1 |

- **Pass** — F-A3-1 closed: right text, queue held, no automatic decision (FR-6.15 (c), FR-9.16), exactly one photo.

### T-5-u — held photo lost by a power cycle (print 23, request `154104-96b1cf`, job 156)

Torn ink sheet not provoked (R15); the same path provoked with an empty tray plus a power cycle (auto-resume on).

| Time | Event |
|---|---|
| 15:41:21 | FEEDING → `Paper Feed (02)` → ERROR, queue held |
| 15:41:40 | SELPHY switched off → query *printer not found* (unreachable) |
| 15:42:28 | paper in, SELPHY on → query *Idle*, no printing seen → **automatic "Foto fehlt"** (source printer query, "Drucker meldet keinen Druck"); job kept, queue re-enabled |
| 15:42:29–15:43:30 | job 156 printed again: FEEDING, YELLOW … LAMINATE, `job completed` → DONE |

- **Pass**: exactly one photo (owner) — the power cycle cleared the job the printer held (R18), FR-6.15 (b) decided.
- Observation (owner): at switch-off the SELPHY's display said *"one sheet worth of ink may be consumed"*; owner
  pressed OK. The booth counts no ink panel for this copy (only FEEDING reached, A7). Whether the cassette really
  lost a panel is open (B-Q4/A7): count the panels left in that cassette.

### Install of v0.49 (fork 94e86117, setup b2de5a8)

- First run failed at `git fetch` of the fork commit (`RPC failed; curl 56 … Connection reset by peer`): the
  laptop's Wi-Fi to the home router was poor (33 % packet loss, 230–350 ms to github.com). **Finding F-A4-1:**
  install-booth.sh stops booth-printd and resets the checkout *before* the fetch, so a failed download leaves the
  booth unable to print (and the RemoteStorageService patch reverted) until a rerun succeeds. Proposal: fetch
  first, then stop and check out. Owner 2026-12-02: yes → photobooth-setup 3f645c5 (fetch first, 3 tries; a failed
  fetch changes nothing). Submodule update and `npm install` after the checkout still need the network.
- Rerun (owner): passed. After the owner's reboot: `/var/www/html` at 94e86117 + the patch, booth-printd active,
  FAST_RETURN ok, queue running.

### Print 24 — ink cassette ran empty between copies (request `160831-60c5b1`, 2 copies, jobs 157/158)

Owner had no empty cassette for §17.4 item 3 (06 left non-blocking); it happened for real here.

| Time | Event |
|---|---|
| 16:08:37 | copy 1 (job 157) FEEDING |
| 16:08:46 | `Ink Cassette Empty (06)` → ERROR "Farbkassette leer", queue held |
| 16:09:45 | new cassette in: query *printing* — the printer printed the held photo **by itself** (no button) |
| 16:10:16–16:10:58 | two query hangs (`libusb error -7`, R14), then *Idle* 16:10:58 → **automatic "Foto ist da"** (FR-6.15 (a)), job 157 cancelled, counter 2 → 1 |
| 16:11:01–16:11:58 | copy 2 (job 158): every stage shown on the booth (owner), DONE, counter 0 |

- **Pass**: two copies, two photos, no duplicate. Closes the 06 gap of item 3 and Appendix B's "to be checked"
  for 06 (printer prints by itself after the swap).
- Note (owner): the booth showed "Fertig" for copy 1 about 15 s after the photo was out. Cause: the second query
  hang (~19 s) covered the moment the printer went Idle; *Idle* was only seen when that query ended. Expected
  with R14 (hangs allowed, FR-6.15 (a)); no change.

### v0.49 guest print screen (owner, prints 24 ff.)

- Background, guest-only texts, spinner, "Foto wird gedruckt" stages: as expected (owner).
- **Finding F-A4-2:** the drawn check mark on the final "Fertig" (FR-7.29) did not show as an animation — "seems
  like the page loads too late" (owner). Possible load from packagekitd/fwupd on that boot (see below); owner
  rebooted. Open — to analyse.
- F-A4-2 after the fix 6412e78c (installed 2026-12-02 ~21:20 local, owner): the check mark is now drawn, but it
  seems to be drawn right when the page reloads; quite fast, more like a hang than a smooth draw. **Parked by the
  owner until after event 1.** Also installed then: data saver with packagekit/fwupd masked and GNOME Software not
  autostarted for `photobooth_user` (setup 9343b30, "Re-apply"; verified over ssh: both masked and inactive,
  autostart override in place, all saved Wi-Fi networks metered, timers disabled, Chromium policy present).

### Laptop slow (owner)

- Laptop felt slow. Snapshot: load ~0.9, 2.3 GB RAM free, no swap, eMMC disk; busiest processes packagekitd and
  fwupd (D-Bus activated) although data saver was ON. Owner masked both for that boot
  (`systemctl mask --runtime`); setup da8554e notes the gap in `toggle-datasaver-mode.sh`. After the reboot fwupd
  ran again.

## A-5 — mail alerts §8c (2026-12-03)

Fork f688c4d7 (FSD v0.54) installed by the owner with setup 9ee9a54 (`install-booth.sh`, ~18:28 local); booth-printd
active. Admin panel → E-Mail filled in by the owner (port and security left at the defaults). Evidence: laptop
`data/booth-print/print.log`, read over ssh.

- §17.4 item 14, first half: three printer errors during prints (subject "Photobooth: Papier- oder Farbkassette
  fehlt", 18:41, 18:51, 18:53 local) → each `mail-queued` and `mail-sent` on the first attempt within 2–3 s;
  "emails work" (owner). **Pass.**
- Failure path seen on the real laptop: the owner then removed the SMTP password. The next error (18:55) failed
  with "SMTP Error: Could not authenticate.", was tried again every ~31 s (24 attempts, FR-8c.11), and was dropped
  with cause `resolved` once the error was over (19:07, FR-8c.20); printing went on meanwhile.
- §17.4 item 14, second half (router off during an error, mail after the router is back): **not run.** The
  retry path itself is covered by the failure above; the router case stays for the event router.
- **Open for event 1:** the SMTP password is empty again (owner, for safety), so no mail is sent until it is
  entered again in the admin panel → E-Mail.

## A-6 — mail alert recipient, install of 06753aaa (2026-12-05)

Fork 06753aaa (FSD v0.56, PR #1 "separate recipient") installed by the owner with setup bee326b
(`install-booth.sh`, ~17:45 local); booth-printd active, `service-start` logs `mail_to` (16:45 UTC). Evidence: laptop
`data/booth-print/print.log`, read over ssh.

- Printer page "Empfänger ändern": one save with an empty entry logged as `mail-to` (to and old empty) with the
  browser (FR-8c.23). A recipient other than the sender and an alert to it were **not run** on the laptop (covered in
  CI: T-8c-y, T-8c-aa); no printer error since the install.
- SMTP password entered again by the owner (17:51 local); login checked from the laptop (port 587, STARTTLS): ok.
- Upstream photo mail: sent to the sender's own mailbox, arrives (owner, after port 587 was set again; 465 with tls
  had failed). HTML mail with `<br>` set by the owner for line breaks.
- **Open:** the current mail account (die-fotobox@e-mail.de, IONOS) has **no DKIM** configured: Gmail refuses its
  photo mails (`550 5.7.30 DKIM … did not pass`), while the booth shows "email sent". Mails to IONOS mailboxes
  arrive. To be solved on the mail account side before guests with Gmail addresses are expected.
- Also seen: remote storage (FTP) "Unable to login/authenticate with FTP" at 16:46 UTC — FTP credentials to check.

## A-7 — real paper jam on the laptop (2026-12-14)

Fork 06753aaa (FSD v0.56), setup bee326b, unchanged since A-6. The owner reprinted two gallery photos on
already printed sheets with a used, rewound ink cassette. The coated sheets gave too much resistance, the ink
sheet tore and the printer reported a **real paper jam** — the `0b` case §17.4 item 3 had left unprovoked (R15).
Evidence: laptop `data/booth-print/print.log`, read over ssh; owner's report. Times local.

### Print A7-1 — used sheet, paper/ink errors (request `164740-435a1f`, job 281)

| Time | Event |
|---|---|
| 17:47:49 | `No Paper (03)` in FEEDING → ERROR, mail "Papierkassette fehlt" sent |
| 17:48:39 | query *Idle*, nothing printed → automatic "Foto fehlt" (FR-6.15), job resent |
| 17:48:44 | `No Paper and Ink (09)` → ERROR, mail "Papier- oder Farbkassette fehlt" sent |
| 17:51:25 | query *printing* → *Idle* → automatic "Foto ist da", job cancelled, counters lowered once |

### Print A7-2 — paper jam `0b` (request `165735-fc1084`, job 282)

| Time | Event |
|---|---|
| 17:57:56 | Printing YELLOW (LAYER_1) |
| 17:58:08 | `Paper jam (0b)` → ERROR "Papierstau"; mail "Photobooth: Papierstau" sent 17:58:09 |
| 17:58:19–18:01:43 | printer off (query: printer not found); owner power-cycles as the printer display asks |
| 18:01:44 | printer on, query *Idle*, nothing printed → **automatic "Foto fehlt"**, job resent at once |
| 18:01:48 | `No Ink (07)` — owner had pulled the cassette to free the jam |
| 18:02–18:07 | owner switches the printer off/unplugs it several times; each time it comes on it starts printing again (query *printing* 18:02:01, 18:03:44, 18:05:38) before the jammed cassette can be released; errors in between `No Ink`, `Ink Cassette Empty`, `No Paper and Ink`, `No Paper` |
| 18:07:33–18:08:28 | printing → *Idle* → automatic "Foto ist da", job cancelled, counters lowered once |

- **Pass:** jam recognised with the right text, the alert mail arrived (owner), and in the end **exactly one good
  photo** (owner) — no duplicate. Confirms A4 for a real jam: the power cycle drops the held photo and a resend is
  correct.
- **Finding F-A7-2 (fail for the operator):** after a jam the printer must be switched on with the ink cassette still
  jammed so that it can release it. Because the booth resends automatically as soon as the query sees *Idle*
  after the power cycle (FR-6.15), the printer started printing immediately and the owner could not free the
  cassette; it took several unplug cycles. With upstream alone (no automatic resend) the printer stayed idle after
  power-on and the jam could be cleared. Proposal (owner decides, FSD change): no automatic resend after `0b`
  (and `0c`, torn ink sheet); the copy waits for the operator's "Foto fehlt" on the phone after the printer has
  been cleared. Also check the Appendix B staff hint for `0b` (still marked "to be checked").
  **Decided by the owner 2026-12-22, built in FSD v0.102** (FR-6.15 (b), R21); not yet seen on the real printer.
- Note: printing on already printed sheets / a rewound cassette is not a supported use; it caused the jam.

## E-1 — event observation (FSD §17.6), first event

Fork 06753aaa (FSD v0.56), setup bee326b (tag `known-good-1`), auto-resume on, mail alerts on. Evidence: the
laptop's `print.log`, CUPS `error_log`, Apache access log and journal (copied by the owner, analysed 2026-12-14).
Event date and times are not recorded here.

- **Volume:** 149 photos; 98 print requests (91 × 1, 7 × 2 copies) = 105 copies, every one ended `DONE`; no request
  lost. The last ~20 photos were not printed (ink and paper used up).
- **Printer errors (10) and one stall:** `Paper Feed (02)` 7× (mostly the tray running empty at a count of 0–1),
  `No Paper (03)` 2×, `Ink Cassette Empty (06)` 2× — counted per error event, one copy had two. The counts were
  often one sheet off when the tray really ran empty.
- **E-Q1 (auto-resume):** decisions: printer query "Drucker hat gedruckt" 9×, printer query "Drucker meldet keinen
  Druck" (resend) 1×, operator "Foto fehlt" 3×, operator "Foto da" 2×. Query results: 681 error, 284 printing, 10 idle,
  25 no answer (13 × `libusb error -7` hangs of ~17 s, 12 × printer not found while switched off). The owner reported no
  missing or duplicate photo from an automatic decision; per-error outcomes were not noted, so E-Q1 is answered only
  in part — **repeat at the next event** with the outcome noted per error. Default of auto-resume stays on.
- **F-E1-1 — double print through a CUPS restart:** the daily log rotation restarted CUPS during a print (booth.md
  → CUPS behaviour); CUPS ran the job again, the printer printed a second sheet, and the booth showed "Drucker
  reagiert nicht" (stall) while it was still printing. The guest thought nothing was printed; two operator "Foto
  fehlt" on the finished job each ended in "Druckstatus unklar", then "Foto da". Fix planned (CUPS log rotation
  without restart; stages of a restarted job count as progress).
- **F-E1-2 — mail send limit:** guest photo mails: 21 sent; then every send failed with an SMTP error about the mail
  limit (owner) until the booth was shut down; 22 more refused sends were most likely empty or mistyped addresses,
  several tapped 7–9 times within seconds (no feedback while sending). The account had sent ~58 mails that day,
  booth alerts included (33). Plans: photobooth-setup `event-1-findings.md` §1 (failover accounts); spinner while
  sending (owner wish). Spinner built 2026-12-15 on branch `claude/wonderful-ritchie-8s7wht` (FSD v0.60 §8e),
  with event-1 findings §4 and §5 (v0.59); both approved by the owner 2026-12-15 (FSD v0.62); see [handover.md](handover.md).
- **F-E1-3 — no internet for the first minutes:** the router came up after the laptop; the first alert failed on DNS
  and was dropped once its error was over (FR-8c.20). Switch the router on first.
- Alerts: 32 sent, 1 dropped (F-E1-3); the operator switched alerts off for ~10 minutes once.
