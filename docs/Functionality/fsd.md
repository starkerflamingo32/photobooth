# Photobooth Booth — Functional Specification Document (FSD)

**Scope of this FSD:** a custom print stack for the booth: every photo printed exactly once, one print at a time, and a truthful print screen (SELPHY CP1300 via CUPS, print status taken from CUPS and from the printer itself by the booth laptop, and an operator web UI on a phone on the booth's own network). **No ESP32 unit** since v0.16 `[user]`; the version with the ESP32 unit (IR barriers, operator panel) is frozen as [`fsd-esp32-v0.15.md`](fsd-esp32-v0.15.md).
**Fork:** starkerflamingo32/photobooth, branch `booth` (upstream `dev` 49b09a94 merged in 1d49f007 on 2026-11-17; code otherwise unchanged).
**Status:** DRAFT — requirements only. Implementation and code architecture are deliberately not decided yet (§2.3), except the decisions listed there.

| Lifecycle | |
|---|---|
| Created | 2026-11-23 |
| Last updated | 2026-12-28 |
| Load defined | **Yes** (v0.36, 2026-11-27) — every Must/Should has a verification contract, every phase can be entered from the ones before it, the three planes exist and are committed, no `(assumed)` on anything architecture-critical. Gate run by hand (no `testing/gates/` checker yet). Known exception, deferred by the owner: dated P-1/B-1 results in §17.3.1–17.3.2 stay in the FSD until evidence moves to `test-results/` (Method → test infrastructure). Approval (Appendix D `approval_status`) is the owner's sign-off. |

Full lifecycle metadata: Appendix D.

**Provenance tags:** `[user]` decided by the booth owner (interviews 2026-11-23/24/27 or earlier notes) · `[code]` observed in code, logs or on the real printer · `[derived]` follows from a `[user]`/`[code]` item · `(assumed)` inferred, must be confirmed.
**Status values:** `approved` (user decided) · `proposed` (written by the assistant, awaiting acceptance) · `superseded` (listed in Appendix D only).

---

## 1. System Overview

### 1.1 Purpose / problem

Today the booth reports a print as successful as soon as CUPS has **received** the job `[code]`:

- `api/print.php` returns `{"status":"ok"}` once the job is queued, not when paper comes out.
- CUPS marks the SELPHY job *completed* ~10–17 s in (10.4 s in P-1, §17.3.1, photo out at ~58 s), long before the printer is finished. Cause: the Gutenprint backend (`gutenprint53+usb`, Gutenprint 5.3.4) runs in *fast return* mode by default under CUPS and exits as soon as the printer starts printing. After that, CUPS sees no error of that print at all. `[code]` (§9, R2)
- On paper/ink errors the backend **stops the queue** and leaves the job pending; the guest still saw "success". At the 2026-11-22 event the queue stopped 4× (`Paper Feed (02)` ×5, `Ink Cassette Empty (06)`, `Unknown Error (08)`), see photobooth-setup `event-2026-11-22-findings.md`.
- Re-enabling a stopped queue sends the pending job again; if the printer had already printed it, the guest gets a duplicate. (R3)
- Print buttons on pages loaded earlier (result screen, gallery) can still send print requests while the printer is busy. `[user]`

The goal: each photo is printed exactly once, only one print runs at a time, and the print screen says what is really happening, using (a) CUPS printer and job status, including the printer state the Gutenprint backend reports while it stays attached (`FAST_RETURN=0`), and (b) the printer's own status, queried by the booth laptop while the queue is stopped. `[user]` (P-1, §17.3.1, showed both are available; the ESP32 unit is no longer needed for status.)

### 1.2 Users

| Who | Where | Needs |
|---|---|---|
| Guest | In front of the booth screen | Knows whether their photo is printing, how far along it is, and when to take it. German only. `[user]` |
| Operator (staff) | Inside the booth, with the back opened to check or fix the printer. Uses the operator web UI on a phone (§12b); when the phone is not available, the same page on the booth laptop (FR-12b.20). `[user]` | Sees what is wrong, fixes the printer, tells the booth the problem is fixed and whether the photo came out. |

### 1.3 Goals

- G0 **Every requested copy is printed exactly once**, whatever happens (printer error, jam, delay, booth restart). `[user]`
- G1 Only one print request runs at a time, on every page that can print (result screen, gallery), including pages loaded before the print started. `[user]`
- G2 The print screen shows the real stage, from "Druckauftrag gesendet" to "Fertig – bitte Foto entnehmen". `[user]`
- G3 Printer errors come from CUPS and are shown with a specific cause or the raw CUPS message. `[user]`
- G4 After the operator confirms a fix on the phone web UI, printing continues without staff action on the booth screen. `[user]`
- G5 Paper and ink counters warn before supplies run out and tell an empty tray from a misfeed (§8); there is no fixed print limit. `[user]`

### 1.4 Non-goals

- Choosing code structure beyond the decisions in §2.3 (it is in the Method). `[user]`
- Sensors on the paper path (ESP32 unit, IR barriers) and a hardware operator panel: removed in v0.16. `[user]`
- Languages other than German. `[user]`
- Supporting printers other than the SELPHY CP1300. `[user]` (A2)
- Changing how photos are taken, uploaded or shared, except the photo mail's attachments (§8d, v0.57) and the guest mail dialog's waiting state, answers and the view after sending (§8e, v0.60), the WebDAV upload (§8f, v0.68), the QR button and login (§8g, v0.77) the background upload with the QR placeholder (§8g.4, v0.78) and the photo file names (§8h, v0.82). `[user]` 2026-12-14; §8e `[user]` 2026-12-15; §8g `[user]` 2026-12-16
- A fixed print limit ("N prints, then stop"): not used and not built; the booth is not rented out. Upstream's limit stays off (FR-8.8). `[user]`
- Chroma keying, video and filters: not used at the booth and off at events (FR-8h.11). `[user]` 2026-12-18
- Auto-print (`print.auto`, `print.auto_delay`): out of scope until characterised (§17.5). `[user]`

### 1.5 High-level flow

```text
Guest presses "Drucken" (N copies)
  → booth busy?  yes → "Drucker beschäftigt" (no job created)
  → copy k sent to CUPS          → "Druckauftrag gesendet (Kopie k von N)"
  → backend reports Feeding Paper  → "Papier wird eingezogen"
  → backend reports Printing YELLOW / MAGENTA / CYAN / LAMINATE
                                 → Gelb / Magenta / Cyan / Schutzschicht (1/4…4/4)
  → backend reports "Print complete", CUPS job completed → copy k done
      k < N: "Kopie k von N fertig – bitte Foto entnehmen" for T_take_hint, then copy k+1 (a photo left on the tray does no harm)
      k = N: "Fertig – bitte Foto entnehmen" for T_take_hint, then start screen (or the photo view again, FR-7.30)
CUPS printer error at any point  → error screen + phone UI; queue stopped by the backend
  → booth queries the printer itself while the queue is stopped (printing → idle = photo printed)
  → operator fixes the printer; the printer usually prints the held photo by itself (P-1)
  → auto-resume on: booth decides from clean printer query evidence (printed → "Foto ist da"; lost → "Foto fehlt")
  → otherwise (switch off, or evidence not clean): operator confirms on the phone: "Foto ist da" / "Foto fehlt"
  → booth reconciles the CUPS job (no duplicate), re-enables the queue, continues with copy k+1
```

---

## 2. System Architecture

### 2.1 Logical architecture

```text
 ┌──────────────── Booth (Photobooth web app on the event laptop) ─────────────────┐
 │  Print screen + print buttons (UI) ◄── Print Status Tracker ──► Busy Gate        │
 │                                          ▲                     ▲                 │
 │                               CUPS status interface (§9)   Operator web UI      │
 │                               incl. printer status query                         │
 └──────────────────────────────────────────┼─────────────────────┼─────────────────┘
                                            │                     │ Wi-Fi (booth router, inside the booth)
                     CUPS + Gutenprint backend ─┐                 └── operator phone (browser)
                     (FAST_RETURN=0)            │ USB
                     printer status query ──────┤ (only while the queue is disabled)
                                                ▼
                                         SELPHY CP1300
```

The phone is the operator's main interface; the same page on the booth laptop is the fallback (FR-12b.20). Printing never depends on Wi-Fi (NFR-13.3).

### 2.2 Hardware / platform

| Item | Fact | Source |
|---|---|---|
| Printer | Canon SELPHY CP1300, USB `04a9:32db`, dye-sublimation, 4 passes per print (Y, M, C, overcoat); paper leaves the **back** of the printer between passes and exits the **front** when finished | `[code]` / `[derived]` |
| Driver | CUPS queue `selphy`, device `gutenprint53+usb://canon-cp1300/…`, `gutenprint.5.3://canon-cp1300`, `PageSize=Postcard`, `StpBorderless=True` | `[code]` photobooth-setup, laptop |
| Backend | Gutenprint 5.3.4 (Debian 12) `backend_canonselphyneo`: under CUPS *fast return* is on unless `FAST_RETURN` is set; on most printer errors it stops the queue and leaves the job pending (`CUPS_BACKEND_STOP`), on status `0x0A` ("Incorrect media for job", job and loaded media do not match) it cancels the job (`CUPS_BACKEND_CANCEL`) and the queue keeps running. With `FAST_RETURN=0` it reports the printer state about once a second (§9.1). Run standalone (`BACKEND=canonselphyneo gutenprint53+usb -s`, as root) it queries the printer's status | `[code]` Gutenprint source (master; same switch in the installed binary); P-1 |
| Booth host | Acer Switch 3, Debian 12, native Photobooth install | `[code]` |
| Paper path | During each pass the sheet comes out at the back, then at the front, and goes fully back inside at both sides; the finished print is ejected at the front onto the output tray | `[user]` |
| Shared USB hub | Printer and camera share one USB hub on the laptop | `[code]` |
| Booth router | Router inside the booth, always on during an event; its Wi-Fi is joined only by the booth laptop and the operator's phone, never by guests. It is the same LTE router that carries the photo uploads | `[user]` |
| Operator phone | Any current smartphone browser; no app installed | `[user]` / (assumed) |

### 2.3 Software architecture

This FSD fixes the observable behaviour and the information each interface must deliver; the code structure is in the Method (`project/booth.md` → Source layout).

Decided:

- The Print Status Tracker, Busy Gate state, Supply Counters and the CUPS Status Interface run in one long-running PHP command-line service of this fork on the booth host (systemd on the laptop; a second process in the Photobooth container of the Docker stack). It owns the print state and writes it to a state file; the web side (print entry points, print screen, operator web UI) reads that state and hands requests and decisions to the service. `[user]` 2026-11-28
- The print screen and the operator web UI get updates by polling a state endpoint of the booth, not by a push channel. `[user]` 2026-11-28

- No ESP32 unit, no IR barriers, no hardware operator panel. Print status comes from CUPS (job state and the backend's printer-state messages) and, while the queue is stopped, from the booth laptop querying the printer itself. `[user]` 2026-11-27
- Each copy of a photo is its own CUPS job; copies are sent one after another. `[user]`
- The guest chooses the number of copies in upstream's existing copies dialog (FR-7.16); only its UI is reused, the backend path is open. `[user]`
- The Gutenprint backend runs with fast return **off** (`FAST_RETURN=0`), so it stays attached for the whole print, reports each stage, and printer errors during a print reach CUPS (NFR-13.2). `[derived]` R2 — first print confirmed in P-1 (§17.3.1); B-1 (§17.3.2) added three more clean prints; 4 of the 5 R7 asks for, the rest covered by acceptance (§17.4 item 1) `[user]`. Without it the booth has no stages and no reliable "done" at all.
- The print stack is custom; upstream print-limit functions may be reused once tested (§1.4). `[user]`
- The operator interface is a web UI on a phone on the booth network (§12b), served by the booth laptop. The fallback is the same page opened on the booth laptop through the admin login and its menu; no hidden gesture. `[user]` (OD12)
- A finished photo left on the output tray does not disturb the next print, so copies are not held back for it: the booth shows the take-photo message for a fixed time and moves on. `[user]` (OD11)
- No fixed print limit; paper and ink counters are part of the custom print stack and count at `DONE` (§8). `[user]`

### 2.4 Component layering

```text
L2 Application  │ Print Status Tracker (§5) │ Busy Gate (§6) │ Print Screen (§7) │ Supply Counters (§8) │ Print Image (§8b) │ Mail Alerts (§8c) │ Photo Mail Attachments (§8d) │ Photo Mail Dialog (§8e) │ QR Code (§8g) │ Photo File Names (§8h)
────────────────┼──────────────────────────────────────────────────────────────────────────────
L1 Interfaces   │ CUPS Status Interface incl. printer status query (§9) │ Operator Web UI (§12b)
────────────────┼──────────────────────────────────────────────────────────────────────────────
L0 Foundation   │ CUPS + Gutenprint (§13) │ USB host link (§13)
```

Dependencies point downward only. §10–§12 (unit interface, ESP32 sensor unit, operator panel) were removed in v0.16; their numbers are not reused.

---

## 3. Implementation Phases

| Phase | Scope | Exit criteria | Depends on |
|---|---|---|---|
| **1 — Virtual test setup** | §17.1: simulated SELPHY backend that emits the backend's stage messages, can inject SELPHY errors and pending/stopped-queue states, and answers printer status queries; browser test setup (§17.1.1); workflows (§17.2). **Done** (2026-11-28): setup built; its own checks (T-17.1-*), the integration and the e2e suites pass in GitHub Actions (`e2e.yml`, run 46136823690); §17.5 run against upstream 49b09a94 and `76d76e36^` and against `booth` (§17.5.1) | Every unit, integration and e2e test in this FSD can be run without hardware, in GitHub Actions; §17.5 run against upstream | — |
| **2 — Booth logic + operator web UI + supply counters** | §5, §6, §7, §8, §8b, §9, §12b against the virtual test setup. **Done** (2026-11-29): increments 1–5 and the leftovers built; integration 92/92, e2e 21/21, unit 90 + 6 pass locally (923b4f1b, 2319bb8e). §8c mail alerts (v0.50, approved v0.51) on branch `mail-alerts`: unit, integration and e2e pass in CI (3b02881f, runs 47097283571, 47097288284); FR-8c.20–8c.21 approved v0.54; separate recipient (FR-8c.22–8c.23, approved v0.56) on branch `mail-recipient`: integration and e2e pass in CI (7164d075, run 47451907146), unit (df47d52b, run 47542193785) | All unit and integration tests pass; exactly-once contracts (§5.4) pass in simulation, with decisions made on the web UI | Phase 1 |
| **3 — Bench session** | Bench session B-1 (§17.3) on the real SELPHY; **done 2026-11-27**, ahead of Phase 1 (§17.3.2) `[user]` | B-1 run; B-Q1…B-Q5 answered (B-Q6 if seen); Appendix A filled | — (B-1 needed only the real printer and the bench scripts; it was run before Phase 1 `[user]`. Its results feed Phase 2 as fixtures and limits.) |
| **4 — Acceptance** | Booth stack from branch `booth` installed on the event laptop through photobooth-setup's native install; §17.4 on the real booth | Acceptance list passes, including the bench-tier contracts (§17.4 items 10–13) | Phases 2, 3 |
| **5 — First event** | Event observation E-1 (§17.6): printer query logged next to every operator decision | E-Q1 answered; auto-resume default confirmed or changed | Phase 4 |

---

## 4. Risks, Assumptions & Dependencies

### 4.1 Risks

| ID | Risk | Mitigation |
|---|---|---|
| R1 | `Paper Feed (02)` is reported both for an empty tray and a misfeed `[code]` (P-1: empty tray inserted → `Paper Feed (02)`; tray removed → `No Paper (03)`, §17.3.1) — the message cannot be more specific than "Papier leer oder Papiereinzug gestört". With a known paper count the booth tells them apart (FR-8.6); otherwise the text covers both (Appendix B). |
| R2 | With fast return on, CUPS marks the job *completed* ~10–17 s in and never sees an error during the rest of the print `[code]`. P-1: the backend exits at "Printing YELLOW", 48 s before the eject `[code]`. With `FAST_RETURN=0` an error during printing (ink sheet, `Unknown Error (0c)`, 35 s in) reached CUPS within ~1 s (P-1 job 123). | `FAST_RETURN=0` (NFR-13.2); *completed* without a reported `LAMINATE` stage never shown as "Fertig" (FR-5.4); startup check of the setting (NFR-13.4); status read failures are not errors (FR-9.4). |
| R3 | After an error the backend leaves the job pending in a stopped queue. The printer prints the held photo (by itself after paper/ink fixes, P-1); re-enabling the queue then sends the job again → duplicate. `[code]`/`[user]` P-1: duplicate confirmed (job 120 resent by `cupsenable`, §17.3.1). | Reconcile before re-enabling (FR-6.4, FR-5.14); only the booth re-enables the queue (FR-6.11). Behaviour verified in B-1 (job 126, §17.3.2). |
| R5 | Stage timing differs per printer/temperature; wrong limits cause false stalls or late detection. | Limits from B-1 with margin (Appendix A): 20 s per stage, plus 20 s before the first layer for the printer's paper-feed retries. `[user]` |
| R7 | With `FAST_RETURN=0` the backend polls the printer for the whole print; this might confuse the printer. | Five prints with the backend attached throughout, without printer misbehaviour, before the setting is kept (B-Q1). 4 clean so far (P-1 job 119; B-1 jobs 125, 128, 129, §17.3.2); the owner accepted this, the 10 prints of acceptance item 1 (§17.4) complete it. `[user]` |
| R8 | A page loaded before a print started (result screen, gallery) still shows an active print button. `[user]` | Server-side gate on every print entry point (FR-6.8). |
| R9 | Backend status `0x0A` cancels the job instead of stopping the queue. It means "Incorrect media for job" (Debian 12 text; upstream: "Incorrect paper tray and ink for job", protocol note "Media/Job mismatch"): the job's print size does not match the loaded paper tray and ink cassette, e.g. a wrong-size cassette after a swap; the booth always prints postcard size. It is only reported while the backend waits for the printer, before printing starts, so nothing should be printed (inferred from the code, not yet observed). `[code]` Gutenprint `backend_canonselphyneo.c`, Debian 12 source package `5.3.4.20220624T01008808d602-1` (backend 0.22) and upstream master (0.24) | Treated as a printer error and the copy resent after the fix (FR-5.18); confirm "nothing printed" when first seen (B-Q6). |
| R10 | Phone not at hand, battery empty, or booth Wi-Fi down when an error needs a decision. Since v0.16 there is no hardware panel as fallback. | The printer status page on the booth laptop (FR-12b.20); printing itself never depends on Wi-Fi (NFR-13.3). |
| R11 | The operator web UI adds network exposure: anyone on the booth Wi-Fi could make operator decisions. | WPA2 Wi-Fi joined only by laptop and operator phone; upstream admin login on the web UI (FR-12b.2); §15. |
| R12 | Two browsers (two staff phones, or two tabs) give conflicting decisions. | First confirmed decision wins; later ones are ignored and every operator page shows the decision made (FR-12b.18). |
| R13 | The fork is public and photobooth-setup is private: the fork's CI needs a token to build the stack, and test artifacts are visible to others. | Read-only fine-grained token on photobooth-setup only, as an Actions secret; synthetic test data only (§17.1.1, §17.2). |
| R14 | While the queue is stopped, only a standalone status query (`gutenprint53+usb -s`) can see the printer print the held photo `[code]` P-1. It reconnects to the printer each time and twice per print hung ~17 s (`libusb error -7`) at a layer change; layer names around a hang were wrong. A query on the USB device while a CUPS backend prints could disturb the print. It needs root. | Use only *printing → Idle* from it, never layer names (FR-9.8); query only while the queue is disabled, never while a backend is attached or during `cupsenable` (FR-9.11); a hang is not an error (FR-9.9); root limited to this one command (NFR-15.4). It also shows a lost photo: after the ink-sheet error and a power cycle the printer went straight to *Idle* without printing (P-1 job 123). Decides on its own only on clean evidence and with the switch on (FR-6.15). |
| R15 | Provoking a jam by hand does not give a clean jam: holding the sheet made the gears slip and **tore the ink sheet** (P-1 job 123), costing a cassette. `[code]` | No provoked jam of any kind in B-1 (no hand-held sheet, no spent cassette); a real jam is recorded if one happens during any print (§17.3). `[user]` approved. A real `Paper jam (0b)` happened in acceptance A-7 (2026-12-14, §17.4 item 3) and is recorded there `[code]`. |
| R18 | **A job the printer already holds cannot be cancelled from CUPS.** `cancel` removes the job only from CUPS; the printer keeps it and prints it as soon as the cause is fixed. B-1 job 126: resent by `cupsenable` into a missing tray (`No Paper (03)`), cancelled in CUPS, tray back in → the printer printed it a second time. Only a power cycle clears a held job (A4, P-1 job 123, owner report on jams). `[code]` | Never resend a copy while the printer may still hold it (FR-6.4). A manual "Foto fehlt" while the printer query does not show *Idle* without an error is at risk: the printer may still print the held photo after the fix, and the resend duplicates it. Before a manual "Foto fehlt" is applied while the printer is not *Idle* without an error, the operator is asked to switch the printer off and on first (FR-12b.22). While it is *Idle* but has not printed since the error, it may still be about to print the held photo by itself: the operator is asked to wait {{T_selfprint_wait}} first, or to send anyway (FR-12b.40, FR-12b.41). `[user]` approved; wait prompt 2026-11-28 |
| R17 | Stages and "done" now rest on the backend's message texts (`Printing YELLOW`, `Print complete`, …); a Gutenprint update could change them. `[derived]` | Gutenprint version pinned on the booth (§4.3); texts recorded in P-1/B-1 are test fixtures (§17.1); unknown messages are logged and never move a copy to `DONE` (FR-5.4). |
| R19 | The print stack of NFR-13.5 and the Photobooth commit stay pinned and get no security fixes. `[derived]` 2026-12-18 | CUPS reachable only from the laptop (NFR-15.7) and `cups-browsed` off, so a hole in it only helps someone already running code on the laptop; Photobooth reachable only from the booth Wi-Fi (staff) and the kiosk; Bluetooth off (NFR-15.9). The rest of the laptop is not required to be updated before events `[user]` 2026-12-18. Upstream's security fixes are read when the Photobooth commit is moved. |
| R20 | Debian 12 gets security fixes only from Debian LTS, which ends 2028-06-30. `[derived]` 2026-12-18 | Move the laptop to a newer Debian before then; NFR-13.5 then needs new pinned versions and the backend texts re-checked (R17). |
| R21 | After a paper jam (`0b`) or a torn ink sheet (`0c`) the printer has to be switched on with the jammed ink cassette still in, so that it can release it. Auto-resume (FR-6.15) sees *Idle* without printing right after power-on and resends at once: the printer started printing before the cassette could be freed, and it took several unplug cycles (acceptance A-7, finding F-A7-2, 2026-12-14). Upstream alone (no resend) left the printer idle. `[code]` | **Decided `[user]` 2026-12-22, built in v0.102:** no automatic resend after `0b` and `0c`; the copy waits for the operator's *Foto fehlt* on the phone once the printer is cleared; the Appendix B hints for `0b` and `0c` revised with it. On a version before v0.102: switch auto-resume off on the printer page before the power cycle (FR-12b.21) `[user]` 2026-12-21. |

R4 (IR misreads) and R6 (ESP32 on the shared USB hub) were removed with the ESP32 unit in v0.16; R16 (photo left on the tray) in v0.17, since it does no harm (A8).

### 4.2 Assumptions

- A1 For each print the backend reports exactly 4 layer stages, in the order `Printing YELLOW`, `MAGENTA`, `CYAN`, `LAMINATE`, then `Print complete`. `[code]` P-1 job 119 and B-1 jobs 125, 128, 129: 4 of 4 (§17.3.2)
- A2 Only one printer (`selphy`, a SELPHY CP1300) is used. `[user]`
- A3 The booth host's clock is the time reference for all timeouts. `[user]`
- A4 After a printer error the printer has already received the job. **P-1 (§17.3.1) `[code]`:** for an empty paper tray and a missing ink cassette the printer printed the held photo **by itself** as soon as the cause was fixed (it senses the tray and the cassette); no button press, 4 times. **Ink-sheet error** (`Unknown Error (0c)`, ink sheet torn): the printer needs a power cycle, after which it is *Idle* and **the held photo is lost**, so resending is correct. So a printer can be cleared without printing (power cycle). FR-7.7 and the Appendix B staff hints were revised accordingly in v0.20. **Real paper jam** `[user]`: the printer's display asks for a power cycle to clear it, and the printer cancels the held job during the restart, so the photo is lost and resending is correct (as for the ink-sheet error; FR-6.15 case (b)). Not logged on the bench; seen for real in acceptance A-7 (2026-12-14, job 282, used sheets and a rewound cassette) `[code]`: `Paper jam (0b)` 12 s after `Printing YELLOW`, after the power cycle the printer was *Idle* without printing, the resent copy gave exactly one photo. A-7 also showed the problem of R21. B-1 (§17.3.2) confirmed the paper and ink cases again: printed by itself after the fix, no button. Other errors (`Ink Cassette Empty (06)`): B-Q4.
- A5 Only one job is ever inside the printer at a time, because the booth sends the next copy only after the previous one is `DONE` (FR-5.11). `[derived]`
- A6 The fast-return behaviour read in the Gutenprint master source matches the installed 5.3.4. `[code]` confirmed in P-1 (§17.3.1): fast return on → backend exits when printing starts; `FAST_RETURN=0` → backend stays until "Print complete".
- A7 Once `Printing YELLOW` has been reported for a copy, its ink panel set is used up even if the sheet is then lost; before it, no ink is used. (assumed — B-Q4) (P-1: the first rear pass comes ~3 s before `Printing YELLOW`.) Acceptance A-7's jam (§17.4) cannot answer it: the cassette was a used, rewound one. For a paper jam the owner settled it without a measurement: a jam uses one ink panel set `[user]` 2026-12-21 (as FR-8.15 counts it).
- A8 The sheet comes out at the back and at the front during each pass and fully retracts at both sides in between; only the final eject leaves it lying on the output tray. A finished photo left on the tray does not disturb the next print. `[user]`
- A9 "Print complete" / CUPS *completed* with `FAST_RETURN=0` comes shortly after the photo is out of the printer. `[code]` P-1 and B-1: 1.2–1.3 s after the eject mark in 3 of 3 B-1 prints (§17.3.2)

### 4.3 Dependencies

- photobooth-setup `native/setup-printer.sh` (queue options) and the CUPS `SetEnv FAST_RETURN 0` setting (NFR-13.2) in `/etc/cups/cups-files.conf`. CUPS 2.4 ignores `SetEnv` in `cupsd.conf` (only an info line "Please move … to cups-files.conf" in `error_log`), although the installed `cupsd.conf(5)` still lists it. `[code]` P-1
- Gutenprint 5.3.4 as installed (Debian 12); an upgrade needs the backend messages re-checked (R17).
- Root rights without a password for the few fixed commands that need them: the printer status query, `cupsenable selphy` and `cupsdisable selphy` (NFR-15.4); set up by photobooth-setup. In the Docker stack, where CUPS runs in its own container, its policy lets the stack network stop and re-enable the queue instead. `[user]` 2026-11-28
- `selphy-autoresume` must stay disabled: it re-enables the queue without reconciliation and would cause duplicates (FR-6.11).

### 4.4 Open decisions

None.

Decided and removed decisions, for traceability:

Decided in v0.90: OD16 — each mode sets fixed values, nothing is recorded or restored (FR-16b.1). Dev mode: power profile `balanced`, suspend after 15 min on battery and never on mains, for the kiosk user and the login screen (FR-16b.8; v0.90 owner change: event mode also suspends after 15 min on battery); screen blanks after 1 min (FR-16b.9); data saver off to fixed values, the LTE router's connections always metered (FR-16b.4); mail alert switch off, event mode sets it on (FR-16b.13); Bluetooth off in both modes (FR-16b.16). `[user]` 2026-12-19 (OD16). Was: Dev mode shall set specified values for power profile and suspend (and the mail alert switch) instead of restoring "the values before event mode" (FR-16b.8, FR-16b.12 as built: "Energieprofil und Ruhezustand wie vor dem Event-Modus", "Mail-Alarme wie vor dem Dev-Modus"): the recorded earlier values are not trustworthy and may not have been as expected. Which values is to be decided. `[user]` 2026-12-18

Decided in v0.88: OD15 — the WebDAV section has one folder field, "Ordner" (`webdav.path`, several levels, each as a slug; empty = the server URL itself), instead of Basisordner, Ordner and Titel, and the QR encodes the Webseite (the public address of the server URL's folder, e.g. `https://example.de/photo.php?f=`) followed by that folder and the file name (FR-8f.7). The WebDAV gallery page, its URL template and the thumbnail are gone: downloads and any gallery are the web server's job (FR-8f.10). The FTP upload stays as it was (FR-8f.13). Old values of the removed settings are dropped, not carried over. `[user]` 2026-12-19 (OD15). Was: With the WebDAV settings "Basisordner", "Ordner" and "Titel" set, the photo is uploaded correctly to `<origin>/<Basisordner>/<Ordner>/<Titel>/<name>.jpg` (no `images/`, no thumbnail, as FR-8f), but the QR code still points at the WebDAV origin + name. The rules for composing the QR address from Webseite, Basisordner, Ordner and Titel are to be defined and the logic reworked. `[user]` 2026-12-18

Decided in v0.53: OD14 — no mail when a problem the booth mailed about is over (printing again, queue released, count refilled); the mail alerts of §8c only call the operator to the booth, and a waiting alert about it is dropped (FR-8c.20). `[user]` 2026-12-03

Decided in v0.29: R18 mitigation — power cycle before a manual "Foto fehlt" unless the printer is *Idle* without an error (FR-12b.22). `[user]`

OD1 (ESP32 unit offline), OD2 (IR events without a job) and OD8 (panel while the booth is unreachable) were removed with the ESP32 unit in v0.16.

Decided in v0.26: OD13 — auto-resume (the former "middle option") is in force now: on clean printer query evidence the booth decides by itself, otherwise the operator decides; a switch on the printer page turns it off (manual resume) (FR-6.15, FR-12b.21). E-1 (§17.6) checks it at the first event. `[user]`

Decided in v0.25: OD6 — a backend cancel with `0x0A` is a printer error, not a finished cancel; after the operator's fix the copy is resent as a new job (FR-5.18), so the print screen stays up and the cancelled-print question is moot. `[user]`

Decided in v0.21: OD3 (defaults 18 sheets / 56 prints, FR-8.3), OD4 (print screen restored after a reload, FR-7.12), OD5 (busy notice, FR-6.10). `[user]`

Decided in v0.17: OD11 (a photo left on the tray does no harm; take-photo message for {{T_take_hint}}, FR-7.19) and OD12 (fallback is the printer status page on the booth laptop, FR-12b.20). `[user]` Since v0.99 standalone mode (§12d) is a second way without the phone. `[user]` 2026-12-22

---

# Part A — Application Logic (L2)

## 5. Print Status Tracker

### 5.1 Purpose

Determines, for every print request (one photo, N copies) and each copy's CUPS job, the stage shown to the guest and the operator, from CUPS job/printer status and the backend's printer-state messages (§9), the printer status query while the queue is stopped (§9), and operator decisions (from the web UI, §12b).

### 5.2 Job state model

States of the copy currently being printed. The request additionally carries "copy k of N".

| State | Shown as (Appendix B) | Entered on |
|---|---|---|
| `SENT` | Druckauftrag gesendet | CUPS accepted the copy's job (covers *Waiting for printer idle / acknowledgement*) |
| `FEEDING` | Papier wird eingezogen | backend reports `Feeding Paper` |
| `LAYER_1`…`LAYER_4` | Gelb / Magenta / Cyan / Schutzschicht | backend reports `Printing YELLOW` / `MAGENTA` / `CYAN` / `LAMINATE` |
| `DONE` | last copy: Fertig – bitte Foto entnehmen (for {{T_take_hint}}) | `Print complete` or job *completed* after `LAYER_4`, or operator "Foto ist da" |
| `ERROR` | CUPS error text | CUPS printer error / queue stopped while this job is active; CUPS refused the job |
| `AWAIT_OPERATOR` | Druck wird geprüft – bitte Personal rufen | stall (FR-5.5); job *completed* before `LAYER_4` (FR-5.4); booth restart with an unfinished job (FR-5.13) |
| `CANCELLED` | Druck abgebrochen | job cancelled or aborted in CUPS, except a backend cancel with `0x0A` (→ `ERROR`, FR-5.18) |

Events: **E1** CUPS accepted · **E2** CUPS refused · **E3** backend stage message (`Feeding Paper`, `Printing YELLOW/MAGENTA/CYAN/LAMINATE`) · **E4** backend `Print complete` or CUPS job *completed* (whichever first) · **E5** CUPS printer error / queue stopped · **E7** CUPS job cancelled/aborted · **E9** stage limit exceeded (stall) · **E10** operator "Foto ist da" · **E11** operator "Foto fehlt" · **E12** booth restart · **E15** operator "Behoben – nochmal drucken" (FR-5.18) · **E14** printer status query result (only while the queue is stopped: *printed* = printing seen, then Idle; *idle, nothing printed*; *error*; *no answer*).

Transitions (normative). "log" = logged only. "evidence" = recorded and shown on the operator web UI (FR-5.14). E10/E11 come from the operator web UI or from auto-resume (FR-6.15); E15 only from the operator web UI. Only the first confirmed decision counts (FR-12b.18). "—" = cannot occur: no stage limit runs in this state. For a copy in `ERROR` after a `0x0A` cancel only E15 is offered and E10/E11 are ignored; for every other copy E15 is ignored (not offered).

| State \ Event | E3 layer message | E4 complete | E5 CUPS error | E7 cancelled | E9 stall | E14 printer query | E10 Foto ist da | E11 Foto fehlt | E15 Behoben |
|---|---|---|---|---|---|---|---|---|---|
| `SENT` | → `FEEDING` or `LAYER_m` for the stage named | → `AWAIT_OPERATOR` (FR-5.4) | → `ERROR` | → `CANCELLED` | → `AWAIT_OPERATOR` | log | ignored (not offered) | ignored (not offered) | ignored |
| `FEEDING`, `LAYER_n` (n<4) | later stage → that stage; same or earlier → log | → `AWAIT_OPERATOR` (FR-5.4) | → `ERROR` | → `CANCELLED` | → `AWAIT_OPERATOR` | log | ignored | ignored | ignored |
| `LAYER_4` | log | → `DONE` | → `ERROR` | → `CANCELLED` | → `AWAIT_OPERATOR` | log | ignored | ignored | ignored |
| `ERROR` | evidence | evidence | log | → `CANCELLED` | — | evidence | → `DONE` (reconcile, FR-6.4) | → `SENT` (reconcile, FR-6.4) | → `SENT` as a new job (`0x0A` only, FR-5.20) |
| `AWAIT_OPERATOR` | evidence | evidence | → `ERROR` | → `CANCELLED` | — | evidence | → `DONE` (reconcile) | → `SENT` (reconcile) | ignored |
| `DONE` | log | log | (next copy or gate) | log | — | log | ignored | ignored | ignored |
| `CANCELLED` | log | log | (gate) | log | — | log | ignored | ignored | ignored |

Entry events: E1 creates a copy in `SENT`; E2 creates it in `ERROR`; E12 puts every unfinished copy found in CUPS into `AWAIT_OPERATOR` (FR-5.13). E7 with the job's last message `Printer error: Incorrect media for job (0a)` is not a cancel: the copy goes to `ERROR` (FR-5.18), as for E5. Copy k+1 of a request is sent {{T_take_hint}} after `DONE` of copy k < N, whether or not the photo has been taken (FR-7.19). In `DONE`/`CANCELLED` an E5 belongs to no job and only affects the Busy Gate (§6).

Stage order: `SENT` < `FEEDING` < `LAYER_1` … `LAYER_4`. A skipped stage (e.g. `Feeding Paper` or `MAGENTA` never seen because a poll missed it) is logged; the stage shown jumps to the stage reported. E4 is the only event that moves a copy to `DONE` on its own, and only from `LAYER_4`.

### 5.3 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-5.1 | Must | The tracker shall assign `SENT` only after CUPS has accepted the copy's job. `[user]` | approved |
| FR-5.9 | Must | A job CUPS refuses shall go to `ERROR` with the CUPS reason. `[user]` | approved |
| FR-5.2 | Must | The backend messages for the current copy's job shall set the stage: `Feeding Paper` → `FEEDING`, `Printing YELLOW`, `MAGENTA`, `CYAN`, `LAMINATE` → `LAYER_1`…`LAYER_4`. `[user]` (v0.16: from the backend, not from a rear sensor; `FEEDING` added v0.19) | approved |
| FR-5.19 | Must | A backend message naming the current stage or an earlier one shall be logged and shall not change the stage. `[user]` (split from FR-5.2 v0.36) | approved |
| FR-5.3 | Must | `Print complete` or CUPS job *completed* (whichever comes first) after `LAYER_4` shall set `DONE`. `[user]` A9 | approved |
| FR-5.4 | Must | CUPS job *completed* or `Print complete` before `LAYER_4` was reported shall not set `DONE`; the copy goes to `AWAIT_OPERATOR` with cause *status unclear* (e.g. fast return active again, R2). `[derived]` R2, R17 | approved |
| FR-5.6 | Must | The text "Fertig" shall only be shown for a copy in `DONE`. `[derived]` R2 | approved |
| FR-5.5 | Must | If a stage lasts longer than its limit in Appendix A, the tracker shall set `AWAIT_OPERATOR` with cause *stall*. `[user]` (stall is not a CUPS error, G3) | approved |
| FR-5.11 | Must | Each copy shall be sent as its own CUPS job, and copy k+1 only after copy k is `DONE`. `[user]` | approved |
| FR-5.12 | Must | After an error on copy k is resolved, the remaining copies shall be sent without staff or guest action. `[user]` | approved |
| FR-5.13 | Must | After a booth restart, an unfinished job found in CUPS shall be held, set to `AWAIT_OPERATOR`, and not sent to the printer until the operator decides on the phone. `[user]` | approved |
| FR-5.14 | Must | Backend messages and printer status query results (E14) received in `ERROR` or `AWAIT_OPERATOR` shall be recorded as evidence with timestamps (shown on the operator web UI per FR-12b.28), e.g. "Drucker hat gedruckt (14:32:05)" or "Drucker meldet keinen Druck – Foto vermutlich verloren". `[derived]` A4 | approved |
| FR-5.15 | Must | Every copy shall reach the printer's output exactly once: no requested copy missing, no copy printed twice. `[user]` G0 | approved |
| FR-5.18 | Must | When the backend cancels a copy's job with `0x0A` (`Incorrect media for job`), the copy shall go to `ERROR` (not `CANCELLED`) with the Appendix B text. The operator web UI offers only "Behoben – nochmal drucken" for it (FR-12b.4). `[user]` OD6, R9 | approved |
| FR-5.20 | Must | On a confirmed "Behoben – nochmal drucken" (FR-5.18), the booth shall send the copy again as one new CUPS job. No reconciliation is needed, since CUPS has already removed the job. `[user]` OD6 (split from FR-5.18 v0.36) | approved |
| FR-5.21 | Must | The stall limit for `SENT` (Appendix A `T_sent_to_layer1`) shall start when CUPS accepts the job; the image preparation before it (§8b) is not a tracker state and no stall limit runs during it. `[user]` (split from FR-7.21 v0.36) | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-5.1 | Simulated CUPS accepts · guest presses Drucken | `SENT` after acceptance | `SENT` before acceptance | unit |
| FR-5.9 | Queue rejecting (`cupsreject`) · guest presses Drucken | `ERROR` with CUPS reason | "Druckauftrag gesendet" | integration |
| FR-5.2 | `SENT` · inject Feeding Paper, YELLOW, MAGENTA, CYAN, LAMINATE | `FEEDING`, `LAYER_1`…`LAYER_4` in order | stage skipped or repeated | unit |
| FR-5.19 | `LAYER_3` · inject `Printing MAGENTA` (as in a query hang, R14) | stays `LAYER_3`, message logged | `LAYER_2` | unit |
| FR-5.3 | `LAYER_4` · inject `Print complete` | `DONE` | `DONE` before `LAYER_4` | unit |
| FR-5.4 | `LAYER_1` · CUPS completed (simulated fast return on) | `AWAIT_OPERATOR`, cause *status unclear* | `DONE`; "Fertig" | unit |
| FR-5.6 | any state but `DONE` · CUPS completed | no "Fertig" text | "Fertig" | unit |
| FR-5.5 | `SENT` · no layer message for > limit | `AWAIT_OPERATOR`/stall within limit +2 s | stall before the limit; `ERROR` | unit |
| FR-5.11 | 3 copies · run copy 1 | only one CUPS job exists until copy 1 `DONE` | two jobs in CUPS at once | integration |
| FR-5.12 | 3 copies, `ERROR` on copy 2 · operator "Foto ist da" | copy 3 sent without staff action | copy 3 lost or waits for staff | integration |
| FR-5.13 | Job pending in simulated CUPS · restart booth | `AWAIT_OPERATOR`, queue stays disabled | job sent to printer | integration |
| FR-5.14 | `ERROR` · simulated query reports printing → Idle | evidence "printed" recorded with the times of *printing* and *Idle* | evidence missing; no timestamp | unit |
| FR-5.15 | see §5.4 | | | integration + bench |
| FR-5.18 | Simulated backend cancels with `Incorrect media for job (0a)` | `ERROR` with "Falsche Papier- oder Farbkassette" | `CANCELLED`; print screen closes | integration |
| FR-5.20 | `ERROR` after `0x0A` · operator "Behoben – nochmal drucken", confirmed | one new CUPS job, copy printed once | copy lost; two new jobs | integration |
| FR-5.21 | Image preparation delayed 9 s in simulation · no backend message after `SENT` | `AWAIT_OPERATOR` (stall) T_sent_to_layer1 after CUPS accepted the job | stall raised before `SENT`; limit measured from the press of Drucken | integration |

### 5.4 Exactly-once contracts (full form)

```yaml
id: FR-5.15/FR-6.4 held photo printed by the printer after the fix
verification:
  preconditions:
    - FAST_RETURN=0. One copy requested.
  stimulus:
    - The copy hits a CUPS printer error (e.g. "Paper Feed (02)", empty tray); the backend stops the queue, the job stays pending.
    - Operator refills the paper; the printer prints the held photo by itself (P-1) — or after its print button, if it does not.
    - The printer status query reports printing, then Idle.
    - Operator selects and confirms "Foto ist da" on the phone web UI.
  expected_observations:
    - The job goes SENT → ERROR → DONE.
    - The web UI showed "Drucker hat gedruckt" before the decision.
    - The booth cancels the pending CUPS job before it re-enables the queue.
    - The queue is enabled again afterwards; the next print request is accepted.
    - Exactly one photo comes out in total.
  timing: queue enabled within {{T_resume}} of the operator's confirmation
  prohibited_outcomes:
    - A second (duplicate) photo is printed.
    - The queue is re-enabled while the printed job is still pending.
    - A printer status query runs while the queue is enabled.
    - Staff must act on the booth screen.
  tier: integration (simulated CUPS + simulated printer query) + bench (B-1)
  evidence: CUPS job log, tracker log, printer query log, operator decision log, photo of the output tray
  cleanup: cancel remaining jobs, refill paper
```

```yaml
id: FR-5.15/FR-6.4 held photo lost by a power cycle
verification:
  preconditions:
    - FAST_RETURN=0. One copy requested.
  stimulus:
    - The copy hits an ink-sheet error ("Unknown Error (0c)") during printing; the queue stops, the job stays pending.
    - Operator switches the printer off and on, fixes or replaces the cassette.
    - The printer status query reports Idle without printing.
    - Operator confirms "Foto fehlt" on the phone.
  expected_observations:
    - The web UI showed "Drucker meldet keinen Druck – Foto vermutlich verloren" before the decision.
    - The pending job is kept and the queue re-enabled; the copy is printed once.
    - Exactly one good photo comes out in total.
  prohibited_outcomes:
    - No photo (copy lost).
    - The copy printed twice.
  tier: integration (simulated) + bench (B-1 print 5 if an ink-sheet error happens)
  evidence: CUPS job log, tracker log, printer query log
  cleanup: cancel remaining jobs
```

```yaml
id: FR-5.12/FR-5.15 three copies with an error on copy 2
verification:
  preconditions:
    - Three copies requested.
  stimulus:
    - Copy 1 prints normally. Copy 2 hits a CUPS printer error.
    - Operator fixes the printer (copy 2 comes out), confirms "Foto ist da" on the phone.
  expected_observations:
    - Copy 2 → DONE without being resent; copy 3 is sent and prints.
    - The screen shows "Kopie 3 von 3" and finally "Fertig".
    - Exactly three photos come out.
  prohibited_outcomes:
    - Four photos, or two.
    - Copy 3 waits for staff action.
  tier: integration (simulated CUPS)
  evidence: CUPS job log, tracker log
  cleanup: cancel remaining jobs
```

## 6. Busy Gate

### 6.1 Purpose

Decides whether the booth accepts a new print request. There is no print queue: one request at a time. `[user]`

### 6.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-6.1 | Must | While a print request is unfinished (its last copy not `DONE` or `CANCELLED`), the booth shall reject new print requests. `[user]` | approved |
| FR-6.12 | Must | While a CUPS printer error or `AWAIT_OPERATOR` is active, the booth shall reject new print requests. A supply count of 0 does not reject (FR-8.13). `[user]` | approved |
| FR-6.8 | Must | The rejection shall be enforced on the server for every print entry point (result screen, gallery, any API call), regardless of when the page was loaded. `[user]` | approved |
| FR-6.9 | Must | Print buttons on pages already open (result screen, gallery) shall show as disabled within {{T_ui}} of the booth becoming busy. `[user]` | approved |
| FR-6.16 | Must | Print buttons disabled by FR-6.9 shall show as enabled again within {{T_ui}} of the booth becoming free. `[user]` (split from FR-6.9 v0.36) | approved |
| FR-6.10 | Must | A rejected request shall create no CUPS job. `[user]` OD5 | approved |
| FR-6.17 | Must | A rejected request shall show the guest the busy notice "Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist" (Appendix B) within {{T_ui}} of the press, for {{T_busy_notice}}. `[user]` OD5 (split from FR-6.10 v0.36); duration v0.36 | approved |
| FR-6.2 | Must | While printing is blocked by a CUPS printer error and no print request is unfinished, taking photos, showing the result and the QR code shall keep working. `[user]` (While a request is unfinished the print screen stays up, FR-7.14.) | approved |
| FR-6.4 | Must | On an operator decision for a job in `ERROR` or `AWAIT_OPERATOR`, the booth shall first stop any printer status query, then make CUPS match the decision ("Foto ist da": cancel the job if still pending; "Foto fehlt": keep it), then re-enable the queue. `[user]` The same applies to an automatic decision (FR-6.15). | approved |
| FR-6.11 | Must | Only the booth's reconciliation (FR-6.4) and the operator's queue release (FR-6.18) shall re-enable the CUPS queue; no other automatic `cupsenable` shall run. `[derived]` R3; release added v0.44 `[user]` | approved |
| FR-6.18 | Must | **Queue release.** While the queue is stopped and no copy waits for a decision (no request unfinished, e.g. after a booth crash or a stop by another program), the operator shall be able to release the queue from the printer status page (FR-12b.43): the booth stops any printer status query, cancels every job still in the queue (none of them belongs to a request, so none may print later, R3), re-enables the queue and logs the release with the cancelled job IDs (FR-14.1). While a copy waits for a decision, a release shall be refused (FR-6.4 applies). `[user]` 2026-11-28 | approved |
| FR-6.15 | Must | **Auto-resume.** While the auto-resume switch is on (FR-12b.21) and a copy is in `ERROR` after a CUPS printer error, the booth shall decide by itself from the printer status query, only on clean evidence: (a) *printing* seen, then *Idle*, and the printer never *unreachable* in between → "Foto ist da"; a query hang while the printer prints (`libusb error -7`, R14) does not count against it; (b) the printer unreachable (power cycle), then *Idle*, *printing* never seen and no *no answer* period since the error → "Foto fehlt", except after `Paper jam (0b)` and `Unknown Error (0c)` (v0.102, R21); (c) anything else — such a jam in (b), the printer unreachable after *printing*, a hang or *no answer* in (b)'s window, an error still active, *printing* without *Idle*, an unknown state, `AWAIT_OPERATOR` (stall, status unclear, booth restart), `0x0A` (FR-5.18), the printer not connected (FR-9.16: the SELPHY can finish the photo without the cable, so (b) would print it twice) — the operator decides. An automatic decision goes through FR-6.4, counts as the first decision (FR-12b.18; an operator decision made earlier wins), is logged with source *printer query* (FR-14.1), and is shown on the phone with its reason. With the switch off (manual resume) the query is evidence only and the operator always decides. `[user]` OD13; hangs allowed in (a) `[user]` v0.47 (acceptance A-2, F-A2-1: the real SELPHY's query hangs at layer changes while it prints, so (a) never fired); not connected in (c) `[user]` v0.48 (acceptance A-3, F-A3-1) | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-6.1 | Print running · 2nd print request via API | rejected | 2nd CUPS job | integration |
| FR-6.12 | Simulated `Ink Cassette Empty` · print request | rejected | CUPS job created | integration |
| FR-6.8 | Gallery page loaded before the print started · press its print button while busy | rejected, notice shown | CUPS job created | integration |
| FR-6.9 | Gallery open · start a print elsewhere | gallery print buttons disabled within T_ui | button stays active | integration |
| FR-6.16 | Gallery open, buttons disabled · the print finishes (`DONE`, print screen closed) | buttons enabled within T_ui | buttons stay disabled | integration |
| FR-6.10 | Busy · press print | no new job in CUPS or in the simulated SELPHY log | CUPS job created | integration |
| FR-6.17 | Busy · press print | busy notice within T_ui of the press, gone T_busy_notice after it appeared (± T_ui) | no notice; notice stays; notice shorter than T_busy_notice | e2e |
| FR-6.2 | Printer error, no request unfinished · guest takes a photo | photo + QR shown | photo flow blocked | integration |
| FR-6.4 | see §5.4; query running · operator decides | query stopped before `cupsenable` | query and backend on the USB device at once | integration + bench |
| FR-6.11 | Queue stopped by simulated backend · wait 5 min | queue stays stopped until operator decision | queue re-enabled by anything else | integration |
| FR-6.18 | Queue stopped, no request, one job left pending in CUPS · operator releases the queue | job cancelled, queue enabled, guests can print again; release logged with the job ID | the left job printed; queue stays stopped | integration |
| FR-6.18 | `ERROR` `Paper Feed (02)`, copy waits · POST a queue release | refused, logged; queue stays stopped | queue enabled; job cancelled | integration |
| FR-6.15 | Auto-resume on, `Paper Feed (02)` · simulated query: printing, Idle, no hang | "Foto ist da" applied automatically, job cancelled, queue re-enabled; phone shows "Automatisch entschieden: Foto ist da – Drucker hat gedruckt" | job resent; operator asked | integration |
| FR-6.15 | Auto-resume on, `Unknown Error (0c)` and `Paper jam (0b)` · query: no answer (power cycle), then Idle, no printing; then the operator's "Foto fehlt" | no automatic decision, nothing sent to the printer; after "Foto fehlt" one photo | sent before the operator's decision; copy lost; printed twice | integration |
| FR-6.15 | Auto-resume on, `Paper Feed (02)` · printer off and on, paper refilled (query: no answer, then Idle, no printing) | "Foto fehlt" applied automatically, copy printed once | operator asked; copy lost; printed twice | integration |
| FR-6.15 | Auto-resume on, `Paper Feed (02)` and `No Ink (07)` · simulated query answering as on the event laptop (`Media type: None`, exit 1): printing, Idle | "Foto ist da" applied automatically, one photo; each query logged with its lines and exit code | operator asked; job resent | integration |
| FR-6.15 | Auto-resume on · query: printing, 17 s hang, printing, Idle | "Foto ist da" applied automatically | operator asked | unit |
| FR-6.15 | Auto-resume on · query: printing, printer unreachable, Idle | operator asked | automatic decision | unit |
| FR-6.15 | Auto-resume on, `Paper Feed (02)` · simulated query as on the event laptop (exit 1, `Media type: None`) hanging 17 s at layer changes while the held photo prints | "Foto ist da" applied automatically after at least one hang, one photo | operator asked; job resent | integration |
| FR-6.15 | Auto-resume on · cable pulled while printing (FR-9.16), query: unreachable, then Idle, no printing | operator asked; no automatic decision; one photo after the operator's "Foto ist da" | automatic "Foto fehlt"; printed twice | integration |
| FR-6.15 | Auto-resume off · query: printing, Idle | evidence shown, operator asked | automatic decision | unit |

## 7. Print Screen

### 7.1 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-7.1 | Must | After the guest presses Drucken, the print screen shall show the current stage of that request until the last copy is `DONE` or `CANCELLED`. `[user]` | approved |
| FR-7.14 | Must | While a print request is unfinished, the print screen shall offer no way to leave it, including during `ERROR` and `AWAIT_OPERATOR`; no photo can be started until it closes. `[user]` (Staff opening the admin login on the laptop, FR-12b.20, is not a guest way out.) | approved |
| FR-7.15 | Must | When the print screen closes after the last copy is `DONE`, the booth shall show the guest start screen within {{T_ui}}, unless FR-7.30 brings back the photo view. `[user]`; exception FR-7.30 `[user]` 2026-12-15 | approved |
| FR-7.22 | Must | After the print screen closes, the result view of that photo, with its print button, shall not be shown again, except once by FR-7.30, and then with its print button only while FR-7.31 is off; browser back and a reload never bring it back. `[user]` (split from FR-7.15 v0.36); exception FR-7.30/7.31 `[user]` 2026-12-15 | approved |
| FR-7.24 | Must | Settings saved in the admin panel shall reach an open booth page by itself: the page reloads within {{T_ui}} once it is on the idle start screen, never during a photo, the result view, a dialog or the print screen. A press for a new photo or collage on the result view loads them too and starts it by itself (FR-12c.10); settings changed on the operator panel follow FR-12c.9 (v0.98). `[user]` 2026-11-29 (acceptance A-1, F-A1-5: `print.max_multi` raised to 3, the booth offered no copies until reloaded; at the 2026-11-19 event the opposite — copies turned off, still offered, printing failed) | approved |
| FR-7.23 | Must | While the print screen is open, upstream's automatic return to the start screen (result view timeout `picture.time_to_live`) and other upstream page reloads shall not reload the page; a reload held back this way happens only if the screen closes without a finished request (refused request). `[derived]` FR-7.14 v0.46 (acceptance A-1, F-A1-1: with `time_to_live` 60 s the start screen flashed up during the last layer of a ~67 s print) | approved |
| FR-7.18 | Must | After the last copy of a request is `DONE` (single or multi-copy), the print screen shall show "Fertig – bitte Foto entnehmen" for {{T_take_hint}} and then close. `[user]` | approved |
| FR-7.19 | Must | Between copies of a multi-copy request, the print screen shall show "Kopie k von N fertig – bitte Foto entnehmen" for {{T_take_hint}} and then send copy k+1, whether or not the photo has been taken. `[user]` A8 | approved |
| FR-7.16 | Must | With `print.max_multi` > 1, the guest shall choose the number of copies in upstream's existing copies dialog (minus/plus, 1…`print.max_multi`, "Drucken" / "Abbrechen"; `assets/js/tools.js` `askCopies`). The chosen number goes with the print request to `api/print.php` (limited to 1…`print.max_multi` there) and booth-printd sends the copies one after another (FR-5.11). `print.max_multi` stays an admin-panel setting, unchanged. `[user]` | approved |
| FR-7.17 | Must | Printing a photo again from the gallery shall stay possible, subject to the Busy Gate (§6); staff use it for reprints and can hide the gallery button in the admin panel. `[user]` | approved |
| FR-7.21 | Must | From the press of Drucken (or the start of copy k+1, FR-7.19) until the copy's job is accepted by CUPS (`SENT`), the print screen shall show the `SENT` text "Druckauftrag gesendet (Kopie k von N)". `[user]` (stall limit before `SENT`: FR-5.21) | approved |
| FR-7.2 | Must | Stage changes shall appear on screen within {{T_ui}} of the event reaching the booth. `[derived]` FR-7.1, T_ui | approved |
| FR-7.3 | Must | All texts shall be German. `[user]` | approved |
| FR-7.4 | Must | Layer stages shall be named yellow, magenta, cyan and **Schutzschicht** (clear coat; backend `LAMINATE`); the 4th stage shall never be called black/"Schwarz"/"K". `[user]` | approved |
| FR-7.5 | Must | For a known CUPS error (Appendix B) the screen shall show its German cause. `[user]` | approved |
| FR-7.13 | Must | For a known CUPS error the staff hint from Appendix B shall be shown on the printer status page (FR-12b.26), not on the print screen (FR-7.26). `[user]`; print screen part removed `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.6 | Must | For an unrecognised CUPS error the screen shall show "Druckerproblem – bitte Personal rufen"; the exact CUPS message is shown on the printer status page (FR-12b.26), not on the print screen. `[user]`; raw line moved `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.7 | Must | Each printer error in Appendix B shall have its own staff hint, telling the operator how to fix that error and to confirm on the phone whether the photo came out; for errors after which the printer prints the held photo by itself (A4), the hint says so and names the print button only as a fallback. `[user]` A4 (v0.19, replaces the single "press the print button" rule) | approved |
| FR-7.10 | Must | With N > 1 copies the screen shall show "Kopie k von N". `[derived]` FR-5.11 | approved |
| FR-7.12 | Should | After a page reload or browser restart during a print, the booth shall show the print screen again with the request's current stage, rebuilt from the tracker's state. `[user]` OD4 | approved |
| FR-7.9 | Should | The print screen texts shall match Appendix B word for word. `[user]` (approved in review v0.23) | approved |
| FR-7.25 | Must | The print screen shall keep the same see-through dark background in every state, the one of upstream's full-screen overlay (`--overlay-background: rgba(0, 0, 0, 0.8)`, no blur; `assets/sass/components/_overlay.scss`); errors and "Fertig" get no colour of their own (no red, no green). `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.26 | Must | The print screen is for the guest: it shall show only the stage or error text of Appendix B (and "Kopie k von N", FR-7.10) and the indicator of FR-7.28/FR-7.29 — no staff hint, no raw CUPS message and no counter notice ("Für das Personal: …"). Those are on the printer status page (FR-12b.26, FR-12b.11). `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.27 | Must | While a copy is in `ERROR` and the printer status query (FR-9.7) reports *printing*, the print screen shall show "Foto wird gedruckt" instead of the error text, within {{T_ui}} of that query result. A query hang after *printing* (`libusb error -7`, R14) keeps it; *Idle*, a printer error, *unreachable* or not connected bring the error text back. Only the print screen changes: the tracker stays in `ERROR` and the phone and printer status page keep the error and the decision until it is decided (FR-6.15 or the operator). Not in `AWAIT_OPERATOR` (no query runs while the backend may hold the printer or the queue runs; left out `[user]` 2026-12-01). `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.28 | Must | A loading circle shall turn below the text while the copy is printing: `SENT`, `FEEDING`, `LAYER_1`…`LAYER_4` and "Foto wird gedruckt" (FR-7.27). None in `ERROR`, `AWAIT_OPERATOR`, `CANCELLED`, the "fertig" texts and the busy rejection. `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.29 | Must | With "Fertig – bitte Foto entnehmen" (last copy, FR-7.18) a check mark shall be drawn by an animation (about 0.6 s) in the text colour, in the place of the loading circle, and stay until the screen closes. Not with "Kopie k von N fertig" (FR-7.19). `[user]` v0.49 2026-12-01 (owner, after acceptance A-3: the booth showed staff details and kept the error after the printer was printing again) | approved |
| FR-7.30 | Must | The admin panel's print section shall have a switch `print.back_to_photo`, labelled "Nach dem Druck zur Fotoansicht zurückkehren" (German UI), off by default. While it is on and the print screen closes after "Fertig – bitte Foto entnehmen" (FR-7.18) of a request started from the photo view (upstream's result view after taking the photo) on this page, the booth shall show that photo view again within {{T_ui}} instead of the start screen, and upstream's automatic return to the start screen (`picture.time_to_live`) shall start again from then. A request started from the gallery, a print screen rebuilt after a reload (FR-7.12) and a request that ends `CANCELLED` go to the start screen (FR-7.15). `[user]` 2026-12-15 | approved |
| FR-7.31 | Must | The admin panel's print section shall have a switch `print.hide_button_after`, labelled "Drucken-Knopf nach dem Druck ausblenden" (German UI), on by default. While it is on, the photo view shown again by FR-7.30 shall have no print button, and the print key (`print.key`) shall not print from it, until that photo view closes (start screen, a new photo); the next photo has its print button again, and printing from the gallery stays possible (FR-7.17). `[user]` 2026-12-15 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-7.1 | Full print | every stage shown, closes after "Fertig" | screen closes before `DONE` | integration |
| FR-7.21 | Press Drucken, image preparation delayed 3 s in simulation | "Druckauftrag gesendet" within {{T_ui}} of the press, unchanged until `SENT` | empty or start screen during preparation | integration |
| FR-7.14 | `ERROR` on copy 1 · tap everywhere on the screen, swipe, press keys | print screen stays; no photo starts | screen closes; start screen or photo countdown reachable | integration |
| FR-7.15 | Full print · "Fertig" screen closes | start screen shown within T_ui | another screen shown first; start screen later than T_ui | integration |
| FR-7.22 | Full print · "Fertig" screen closes, then browser back and a reload | start screen | result view of that photo shown; its print button pressable | integration |
| FR-7.24 | Booth on the start screen · save `print.max_multi` 3 in the admin panel / booth on the result view · save a setting | start screen reloaded within T_ui + one poll, the copies choice offered / no reload while on the result view, reload after it returned to the start screen | no reload; reload during the result view | integration |
| FR-7.24 | Booth on the start screen, gallery open, the mail dialog open on a photo · save a setting in the admin panel | no reload while the gallery or the dialog is open; reload within T_ui + one poll after both closed on the start screen | reload under the open dialog or gallery | integration |
| FR-7.23 | `picture.time_to_live` 12 s · photo, print, `ERROR` holds the screen open past the timeout | no page load; print screen stays; the reload is held | page reloads; start screen shown under or instead of the print screen | integration |
| FR-7.18 | Single print | "Fertig – bitte Foto entnehmen" for T_take_hint, then start screen | screen stays; closes early | e2e |
| FR-7.19 | 2 copies · copy 1 `DONE`, photo not taken | "Kopie 1 von 2 fertig – bitte Foto entnehmen" for T_take_hint, then copy 2 sent | screen closes after copy 1; copy 2 waits for the photo to be taken | e2e |
| FR-7.16 | `print.max_multi` = 3 · press Drucken, choose 2, confirm | 2 copies printed in sequence | more than 3 selectable; dialog skipped | integration |
| FR-7.16 | Copies dialog open · press Abbrechen | no print request | CUPS job created | integration |
| FR-7.17 | Photo printed before, booth idle · print it from the gallery | printed once more | print refused because printed before | integration |
| FR-7.4 | `LAYER_4` | "Schutzschicht" | "Schwarz", "K", "Laminate" | unit |
| FR-7.5 | CUPS reason `Ink Cassette Empty (06)` | "Farbkassette leer" | raw message only | unit |
| FR-7.6 | CUPS reason `Unknown Error (0d)` (a code not in Appendix B) | generic text on the screen; "Unknown Error (0d)" in the data for the printer status page only | blank or only "Fehler"; raw line on the booth | unit |
| FR-7.7 | Each Appendix B printer error | its own hint as in Appendix B, ending with confirming on the phone | the same generic hint for every error; "Drucktaste" as the first step for paper/ink errors | unit |
| FR-7.10 | 3 copies, copy 2 printing | "Kopie 2 von 3" | missing or wrong count | unit |
| FR-7.2 | Print screen open, `LAYER_1` · simulated backend emits `Printing MAGENTA` | "Magenta wird gedruckt (2/4)" within T_ui of the message reaching the tracker, without a reload | previous stage still shown after T_ui; a stage skipped | integration |
| FR-7.3 | Walk every print screen state (each Appendix B stage, error, information text and the busy rejection) · collect all visible text | every string is German (Appendix B) | English or untranslated upstream text anywhere else | e2e |
| FR-7.9 | Each Appendix B row · render its state (k, N, n filled in) | text equals the Appendix B text character for character | changed, shortened or merged wording | unit |
| FR-7.12 | 2 copies, copy 1 in `LAYER_3` · reload the page; separately, close and restart the browser | print screen back within T_ui of the page loading, showing "Cyan wird gedruckt (3/4)" and "Kopie 1 von 2" | start screen or result view shown; stage reset to `SENT`; copy sent again | e2e |
| FR-7.12 | `ERROR` `No Paper (03)` · reload the page | guest text shown again; still no way out (FR-7.14) | error lost; start screen reachable | e2e |
| FR-7.13 | Each known error in Appendix B · build its screen data | its own staff hint from Appendix B in the data for the printer status page | no hint; another error's hint | unit |
| FR-7.25 | Print screen in `LAYER_2`, then `ERROR` `Paper Feed (02)`, then "Fertig" | the screen's background colour is the same in all three | red or green background | integration |
| FR-7.26 | `ERROR` `Paper Feed (02)` with paper count 2 (low notice) · `ERROR` `Unknown Error (0d)` · read all text on the booth | only "Papiereinzug gestört" / "Druckerproblem – bitte Personal rufen"; hint, raw line and notice on the printer status page | "Für das Personal", the hint, "Unknown Error (0d)" or a counter notice on the booth | integration |
| FR-7.27 | Auto-resume off · `ERROR` `Paper Feed (02)` · simulated printer prints the held copy (query *printing*, one hang), then *Idle* | booth "Foto wird gedruckt" within T_printer_poll + T_ui of *printing*, kept through the hang; error text back after *Idle*; phone shows the error and the decision throughout | error text while *printing*; "Fertig" without a decision; phone shows printing | integration |
| FR-7.27 | Query results for the held copy: none, hang, *printing*, hang, *Idle*, *printing*, *unreachable*, *printing*, error | printing now only after *printing* and after the hang that follows it | printing after *Idle*, *unreachable* or an error; printing from a hang alone | unit |
| FR-7.28 | Screen data for `SENT`, before `SENT`, `FEEDING`, `LAYER_1`, `LAYER_4`, `ERROR` (query printing / not), `AWAIT_OPERATOR`, "Fertig", "Kopie 1 von 2 fertig", `CANCELLED` | circle for the printing stages and "Foto wird gedruckt"; check mark only for "Fertig"; none otherwise; printer-page text and hint unchanged | circle in an error; check mark between copies; error text lost for the printer page | unit |
| FR-7.28 | Print in `LAYER_2` · then `ERROR` · then `AWAIT_OPERATOR` · then "Fertig" | loading circle visible in `LAYER_2` only | circle during an error, `AWAIT_OPERATOR` or "Fertig" | integration |
| FR-7.29 | 2 copies · "Kopie 1 von 2 fertig", then "Fertig" | no check mark after copy 1; check mark with a draw animation after the last copy, no loading circle | check mark between copies; static check mark; circle and check mark together | integration |
| FR-7.30 | `print.back_to_photo` on · photo, Drucken from the photo view, the print ends `DONE`, "Fertig" closes; `picture.time_to_live` 12 s | the photo view of that photo within T_ui of the close; the start screen 12 s (± 2 s) after the return | start screen right after the close; another photo shown; the start screen earlier, measured from the photo, not from the return | integration |
| FR-7.30 | `print.back_to_photo` on · print the photo from the gallery; separately, reload the page during the print | start screen within T_ui of the close, both times | photo view after a gallery print or after a reload | integration |
| FR-7.30 | Fresh config · open the admin panel's print section | switch "Nach dem Druck zur Fotoansicht zurückkehren" shown and off; with it off a finished print goes to the start screen (FR-7.15) | switch missing or on by default | integration |
| FR-7.31 | `print.back_to_photo` on, `print.hide_button_after` default · print, back on the photo view · press the print key (`print.key`); then take a new photo | no print button on the photo view and no print request from the key; the new photo's view has its print button | a print button or a print request after the return; the new photo without its print button | integration |
| FR-7.31 | `print.back_to_photo` on, `print.hide_button_after` off · print, back on the photo view · press its print button | the print button shown; a second print request accepted by the Busy Gate | no print button; the photo view left | integration |
| FR-7.22 | `print.back_to_photo` on · the print ends, the photo view comes back · reload the page; separately, browser back | start screen both times | the photo view or its print button after the reload or back | integration |

## 8. Supply Counters (Phase 2)

### 8.1 Purpose

Tracks how much paper is left in the tray and how many prints are left on the ink cassette, so the operator refills before a guest's print fails, and so `Paper Feed (02)` can be told apart as empty tray or misfeed (R1). Part of the custom print stack; replaces upstream's print limit for this booth. `[user]`

**No fixed print limit.** The booth is not rented out and has no print budget per event, so there is no "N prints, then stop" cap: upstream's print limit stays off and none is built. `[user]` Reasons: upstream counts at CUPS acceptance, not at paper out; its lock/unlock does not match refilling paper; and it left the booth locked at the 2026-11-22 event (`Print locked`, then `Unable to print 1 copies` after unlocking; likely the threshold bug fixed upstream in #1667, to be confirmed by §17.5). Earlier sketch: photobooth-setup `paper-ink-counter.md`; defaults 18 sheets / 56 prints (FR-8.3).

### 8.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8.1 | Must | The booth shall keep two counts, *paper left* and *prints left on the ink cassette*, and lower both by one when a copy reaches `DONE` (`Print complete` or "Foto ist da"). Apart from FR-8.10 and operator corrections (FR-8.3), no other event shall lower them. `[user]` | approved |
| FR-8.2 | Must | When either count reaches {{LOW_THRESHOLD}}, the operator web UI shall show a warning (not the print screen, FR-7.26) ("Papier fast leer – noch n Blatt" / "Farbkassette fast leer – noch n Drucke"). `[user]` | approved |
| FR-8.3 | Must | On the operator web UI the operator shall be able to set *paper left* at any time by entering the number of sheets now in the tray, with 18 (one full paper tray) offered as the default. `[user]` OD3 (defaults from photobooth-setup `paper-ink-counter.md`) | approved |
| FR-8.11 | Must | On the operator web UI the operator shall be able to set *prints left* at any time by entering a number, with 56 (one full ink cassette) offered as the default. `[user]` OD3 (split from FR-8.3 v0.36) | approved |
| FR-8.12 | Must | Every change of a count by the operator shall be logged (FR-14.1). `[user]` (split from FR-8.3 v0.36) | approved |
| FR-8.4 | Must | When *paper left* or *prints left* reaches 0, the operator web UI shall show a refill warning ("Papier laut Zähler leer" / "Farbkassette laut Zähler leer"), not the print screen (FR-7.26). `[user]` | approved |
| FR-8.13 | Must | A count of 0 shall not block printing: if the tray or cassette is really empty, the printer's own error stops the print (Appendix B). `[user]` (split from FR-8.4 v0.36) | approved |
| FR-8.14 | Must | Counts shall not go below 0. `[user]` (split from FR-8.4 v0.36) | approved |
| FR-8.5 | Must | The counts shall survive a booth restart and a page reload unchanged. `[derived]` | approved |
| FR-8.6 | Must | On `Paper Feed (02)`, the booth shall show "Papier leer" when *paper left* is 0 and "Papiereinzug gestört" when it is greater than 0 (Appendix B); with an unknown count, the combined text. The count is the one when the error happened; a count entered during the error (refill) does not change the text. `[derived]` R1; count at the error `[derived]` v0.46 (acceptance A-1, F-A1-4: after the refill was entered, "Papier leer" turned into "Papiereinzug gestört" while the printer printed the held photo) | approved |
| FR-8.7 | Must | While a count is unknown (never set since installation), it shall be shown as "unbekannt", with no warning and no block. `[derived]` | approved |
| FR-8.8 | Must | Upstream's print limit shall be off (`print.limit` = 0) on the booth; photobooth-setup shall set it so. `[user]` | approved |
| FR-8.9 | Should | The operator web UI shall show both counts at all times, also while idle. `[user]` (approved in review v0.23) | approved |
| FR-8.10 | Must | After an operator decision "Foto fehlt", the operator web UI shall ask "Blatt verbraucht?" with "Ja" / "Nein"; the question is dropped when the request finishes. `[user]` | approved |
| FR-8.15 | Must | "Ja" shall lower *paper left* by one, and *prints left* by one if `LAYER_1` (`Printing YELLOW`) was reported for that copy (the ink panels are then assumed used, A7). `[user]` (split from FR-8.10 v0.36) | approved |
| FR-8.16 | Must | "Nein", or no answer before the request finishes, shall leave both counts unchanged. `[user]` (split from FR-8.10 v0.36) | approved |
| FR-8.17 | Must | The resend of the copy (FR-5.12) shall not wait for the answer to "Blatt verbraucht?". `[user]` (split from FR-8.10 v0.36) | approved |
| FR-8.18 | Must | On the printer status page and in Quick Settings (FR-12b.44) the operator shall be able to set {{LOW_THRESHOLD}}, one whole number for both *paper left* and *prints left*, from 2 to 60; until it is set, it is 3 (Appendix A). `[user]` 2026-12-15 (event 1, photobooth-setup `event-1-findings.md` §5); upper bound 60 `[user]` 2026-12-15 | approved |
| FR-8.19 | Must | An entry that is not a whole number from 2 to 60 shall be refused with "Ungültiger Wert – bitte 2 bis 60 eingeben" (Appendix C) and the threshold left unchanged. `[derived]` FR-8.18 | approved |
| FR-8.20 | Must | The threshold shall survive a booth restart; each change shall be logged with the old and new value and the browser, each refused entry with the browser (FR-14.1). `[derived]` as FR-8.12, FR-8c.23 | approved |
| FR-8.21 | Must | Every open printer status page shall show the warnings of FR-8.2 by a changed threshold, and the threshold itself, within {{T_ui}} of the change, without a reload. `[derived]` as FR-12b.39 | approved |
| FR-8.22 | Must | A change of the threshold shall queue no mail alert (as FR-8c.6); a waiting low alert whose count is no longer in the low level is dropped by FR-8c.20. `[derived]` FR-8c.6, FR-8c.20 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8.1 | Paper 10 · one print reaches `DONE` | paper 9, prints 9 | count lowered at `SENT` or on CUPS completed before `LAYER_4` | integration |
| FR-8.1 | Paper 10 · print stops with `Paper Feed (02)`, operator "Foto fehlt", resent, `DONE` | paper 9 | paper 8 | integration |
| FR-8.2 | LOW_THRESHOLD 3, paper 4 · one print | warning on phone; none on the print screen | no warning; guest-style error; notice on the booth | e2e |
| FR-8.3 | Phone · "Papier nachgefüllt", accept the default; then enter 12 during a print | paper 18, then 12 | count unchanged; entry refused during a print | e2e |
| FR-8.11 | Phone · "Farbkassette gewechselt", accept the default; then enter 30 | prints 56, then 30 | count unchanged | e2e |
| FR-8.12 | Phone · set paper 18, then prints 30 | two log entries with time, new value and source operator | change not logged | integration |
| FR-8.4 | Paper 1 · one print reaches `DONE` | refill warning on the phone; none on the print screen | no warning; guest-style error; notice on the booth | e2e |
| FR-8.13 | Paper 0 · guest presses Drucken | print sent and printed | print refused | e2e |
| FR-8.13 | Paper 1, 2 copies requested, 3 sheets really in the tray | both copies printed | copy 2 held back | integration |
| FR-8.14 | Paper 1, 2 copies printed | paper 0 after copy 1, stays 0 after copy 2 | count negative | unit |
| FR-8.5 | Paper 7 · restart booth | paper 7 | reset to 0 or unknown | integration |
| FR-8.6 | Paper 0 / paper 5 · `Paper Feed (02)` | "Papier leer" / "Papiereinzug gestört" | combined text with a known count | unit |
| FR-8.6 | Paper 0 / 5 / unknown at the error · `Paper Feed (02)`, then the operator enters another count | the text of the count at the error stays | text follows the new count | unit |
| FR-8.7 | Fresh install · print | prints; counts "unbekannt" | blocked | integration |
| FR-8.8 | Booth after photobooth-setup run | `print.limit` = 0 | any other value | integration |
| FR-8.10 | `ERROR` · operator "Foto fehlt", confirmed; then the request finishes unanswered | "Blatt verbraucht?" with Ja / Nein shown; gone when the request finishes | no question; question stays after the request | e2e |
| FR-8.15 | Paper 10, prints 10, `Paper jam (0b)` in `LAYER_2` · "Foto fehlt" → Ja | paper 9, prints 9 before the resent copy; 8/8 after it | counts unchanged; lowered twice | e2e |
| FR-8.15 | Paper 10, `Paper Feed (02)` in `SENT` (no layer reported) · "Foto fehlt" → Ja | paper 9, prints 10 | prints lowered | unit |
| FR-8.16 | "Foto fehlt" → Nein, or no answer until the request is done | counts unchanged | counts lowered | e2e |
| FR-8.17 | "Foto fehlt" confirmed, question left open | copy resent within T_resume of the confirmation | resend waits for the answer | integration |
| FR-8.9 | Paper 12, prints 40 · open the printer status page while idle, then during a print and in `ERROR` | both counts visible in every state without opening a menu, tab or dialog | counts hidden while idle; shown only after a print | integration |
| FR-8.18 | Fresh install · read the threshold; set 5, 2, 60 | 3; then 5, 2, 60 each used for the levels (paper 5 low at 5, ok at 6) | another default; low only at 3 | unit |
| FR-8.18 | Printer page, settings section open · "Ändern", enter 5, save; paper 6 · one print reaches `DONE` | "Warnung „fast leer“ ab 5" shown; "Papier fast leer – noch 5 Blatt" on the page | value not shown; warning only at 3 | e2e |
| FR-8.19 | Enter 1, 0, 100, 2.5, "x", -3 · then 2 | each refused, threshold unchanged, `low-threshold-refused` logged; then 2 used | invalid value stored; refused entry not logged | unit |
| FR-8.19 | Printer page, settings open · enter 1, save | "Ungültiger Wert – bitte 2 bis 60 eingeben", the shown value unchanged | value 1 shown or used | e2e |
| FR-8.20 | Threshold set to 5 · restart booth-printd | still 5; log entry `low-threshold` with old 3, new 5 and the browser | back to 3; change not logged | unit |
| FR-8.21 | Paper 4, two printer pages open · set the threshold to 5 on one | both pages show "Warnung „fast leer“ ab 5" and "Papier fast leer – noch 4 Blatt" within T_ui | the other page stale; warning only after a reload | e2e |
| FR-8.22 | Mail on, paper 4 · set the threshold to 5, then 3; then paper 3 low alert waiting (server refusing) · set the threshold to 2 | no alert queued by the changes; the waiting alert dropped with cause `resolved` | a mail queued by a threshold change; the stale low alert sent | unit |

## 8b. Print Image

### 8b.1 Purpose

Prepares the image of each copy for the printer, so that CUPS does not scale it. Given a camera JPEG (e.g. 4509 × 3052) with `fit-to-page`, CUPS' `imagetoraster` shrinks it ~2.4× with plain interpolation and no anti-alias filter, which aliases fine detail; a photo prepared as below prints visibly better (B-1, §17.3.2). `[user]` The job options that make CUPS place the image 1:1 (`ppi=300`, no `fit-to-page` or `landscape`) are the means, not the requirement; FR-8b.1 states the observable result.

Target from the `selphy` PPD `[code]`: Postcard 299.52 × 449.28 pt, 300 dpi, borderless → 1248 × 1872 px; `imagetoraster` rounds the page to 449 pt and builds a **1248 × 1871** raster, and passes an image of exactly that size at `ppi=300` through bit for bit (1872 rows are resampled again). Borderless: the paper (100 × 148 mm ≈ 1181 × 1748 px) is smaller than the raster, so ~30 px per edge are printed past the paper edge and not seen.

Reference implementation: `testing/bench/prescale-for-selphy.py` (B-1). Preparing a photo takes ~2.6 s on the booth laptop; it happens before the copy is sent (`SENT`), so it is outside the stall limits.

### 8b.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8b.1 | Must | The CUPS raster of each copy shall be pixel-identical to its prepared image (1248 × 1871 px at 300 dpi, FR-8b.3), i.e. CUPS shall not scale or resample it. `[user]` | approved |
| FR-8b.2 | Must | The prepared image shall fill the whole raster with the photo, centred, with no letterbox bars and no change of the photo's aspect ratio. `[user]` | approved |
| FR-8b.4 | Must | When preparing a copy's image fails, or takes longer than {{T_prepare}}, the booth shall send that copy as upstream does (its print image with `fit-to-page` and `landscape`); FR-8b.1 does not apply to that copy. `[user]` | approved |
| FR-8b.5 | Must | Each fallback of FR-8b.4 shall be logged as a warning with its cause (FR-14.1). `[user]` (split from FR-8b.4 v0.36) | approved |
| FR-8b.3 | Must | The prepared image shall be made from the image upstream's print path would send to CUPS (the photo with any print frame, text or QR code already applied) with this algorithm, as tested in B-1: (1) apply the EXIF orientation; (2) if an ICC profile is embedded, convert to sRGB; (3) rotate landscape to portrait (90°); (4) centre crop to 1248 : 1871 in source pixels; (5) resample to 1248 × 1871 with Lanczos (Pillow `LANCZOS`, kernel widened by the reduction factor); (6) unsharp mask radius 0.8 px, amount 60 %, threshold 2; (7) save as PNG, 300 dpi. `[user]` | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8b.1 | 4509 × 3052 booth JPEG · prepare, then `cupsfilter` with the `selphy` PPD and the booth's `lp` options | raster 1248 × 1871, maximum pixel difference to the image 0 | any raster pixel differs; raster of another size | integration |
| FR-8b.2 | Landscape 3:2, landscape 4:3 and portrait photos · prepare | 1248 × 1871, no uniform border row or column, aspect of the crop box within 0.1 % of 1248 : 1871 `[user]` | white or black bars; stretched image | unit |
| FR-8b.4 | Unreadable print image, and separately a preparation stopped after {{T_prepare}} · print | copy sent once by the upstream path, printed | copy not printed; printed twice | integration |
| FR-8b.5 | Same two cases | one warning each, naming the cause (unreadable / timeout) | silent fallback; cause missing | integration |
| FR-8b.3 | Fixed reference photo set incl. EXIF orientation 6 and an embedded Adobe RGB profile · prepare | output equals the reference implementation's output (same Pillow version), maximum difference ≤ 1 per channel `[user]` | other resampling filter; orientation or colour profile ignored | unit |

## 8c. Mail Alerts

### 8c.1 Purpose

Tells the operator by e-mail when the printer needs someone: a printer error, a copy waiting for a decision, and paper or ink running low or out by the counters (§8). The phone page (§12b) stays where the operator decides; the mail only calls them to it. The booth sends the mail itself, through the SMTP settings the admin panel already holds for upstream's photo mail, from the booth's mail address to the same address. `[user]` 2026-12-03

The SELPHY reports no supply levels: *low* and *empty* come from the counters (§8) and are only as right as the entered counts; a tray or cassette that is really empty shows as a printer error (FR-8c.1). `[code]` R1

For the alerts a known count is in one of four levels: *ok* (above {{LOW_THRESHOLD}}), *low* (2 to {{LOW_THRESHOLD}}), *last* (1) and *empty* (0); FR-8c.4, FR-8c.24 and FR-8c.5 queue one alert when the booth lowers a count into the low, last and empty level. `[user]` 2026-12-15 (event 1, photobooth-setup `event-1-findings.md` §4)

### 8c.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8c.1 | Must | When a copy enters `ERROR` (a CUPS printer error, §5.2), the booth shall queue one mail alert whose subject is the error's Appendix B guest text and whose body has the staff hint, the raw CUPS message, the photo, copy k of N, the time and both counts (Appendix C). `[user]` 2026-12-03 | approved |
| FR-8c.2 | Must | When a copy enters `AWAIT_OPERATOR` (stall, status unclear, booth restart), the booth shall queue one mail alert whose subject is that state's Appendix B text. `[user]` 2026-12-03 | approved |
| FR-8c.3 | Must | When a printer error stops the queue while no request is unfinished, the booth shall queue one mail alert for that stop. `[derived]` FR-6.18 (the stopped queue rejects every print until released) | approved |
| FR-8c.4 | Must | When the booth lowers *paper left* or *prints left* (FR-8.1, FR-8.15) from above {{LOW_THRESHOLD}} to a value from 2 to {{LOW_THRESHOLD}}, it shall queue one low alert for that count, worded as FR-8.2. `[user]` 2026-12-03; lower end 2 (1 is the last level, FR-8c.24) `[user]` 2026-12-15 (event 1, photobooth-setup `event-1-findings.md` §4) | approved |
| FR-8c.5 | Must | When the booth lowers a count to 0, it shall queue one empty alert for that count, worded as FR-8.4. `[user]` 2026-12-03 | approved |
| FR-8c.6 | Must | A count entered by the operator (FR-8.3, FR-8.11) shall queue no alert. `[derived]` (the operator just looked at the printer) | approved |
| FR-8c.7 | Must | A state that lasts shall queue no further alert: none while the same copy stays in `ERROR` or `AWAIT_OPERATOR`, none while the same stop of FR-8c.3 lasts, none while a count stays in the level it entered. `[derived]` (the booth polls about once a second) | approved |
| FR-8c.8 | Must | The booth shall send each alert by e-mail through the admin panel's SMTP settings (`mail.host`, `mail.port`, `mail.secure`, `mail.username`, `mail.password`), from the sender address `mail.fromAddress`, to the recipient of FR-8c.35. `[user]` 2026-12-03; recipient `[user]` 2026-12-04 (v0.55) (recipient amended v0.71, derived FR-8c.35) | approved |
| FR-8c.9 | Must | Sending shall not delay printing: while a send attempt runs or hangs, CUPS events still reach the tracker within {{T_cups_poll}} and the print screen and the printer status page still change within {{T_ui}}. `[derived]` G0, G2 | approved |
| FR-8c.10 | Must | A send attempt that has not ended after {{T_mail_send}} shall be stopped and count as failed. `[derived]` (the booth router may be off or without signal, §17.4 item 6) | approved |
| FR-8c.11 | Must | After a failed attempt the same alert shall be tried again {{T_mail_retry}} later; alerts are sent in the order they were queued. `[derived]` | approved |
| FR-8c.12 | Must | An alert not sent within {{T_mail_keep}} of being queued shall be dropped. `[derived]` (an old alert no longer describes the booth) | approved |
| FR-8c.13 | Must | At most {{MAIL_OUTBOX_MAX}} alerts shall wait; queuing one more drops the oldest waiting alert. `[derived]` | approved |
| FR-8c.14 | Must | Waiting alerts shall survive a booth restart. `[derived]` | approved |
| FR-8c.15 | Must | Every queued, sent, failed and dropped alert, and every alert not queued because of FR-8c.16 or FR-8c.18, shall be logged (FR-14.1) with its kind and cause; failed and dropped ones as warnings. `[derived]` FR-14.1 | approved |
| FR-8c.16 | Must | The printer status page shall have a switch "E-Mail bei Druckerproblemen" on / off, on by default; while it is off, no alert is queued. `[user]` 2026-12-03 | approved |
| FR-8c.17 | Must | The switch setting shall survive a booth restart, and each change shall be logged with time and browser. `[derived]` as FR-12b.36, FR-12b.38 | approved |
| FR-8c.18 | Must | While `mail.host` or `mail.fromAddress` is empty, not valid, or upstream's example value (`smtp.example.com`, `photobooth@example.com`), no alert shall be queued and the printer status page shall show "E-Mail nicht eingerichtet" (Appendix C). `[derived]` | approved |
| FR-8c.19 | Should | The printer status page shall show the recipient address, the time of the last sent alert and, while alerts wait, their number, the time of the next attempt and the last error (Appendix C). `[derived]` | approved |
| FR-8c.20 | Must | An alert waiting to be sent shall be dropped as soon as its problem is over: the copy left `ERROR` / `AWAIT_OPERATOR`, the queue stop of FR-8c.3 ended, or the count left the level it entered (refilled, or lowered into the next level, which queues its own alert). An attempt already running is not stopped. The drop is logged with cause `resolved`, not as a warning (an exception to FR-8c.15). `[user]` 2026-12-03 ("only current mails") | approved |
| FR-8c.21 | Should | An alert sent more than 60 s after it was queued shall start its body with "Gesendet verspätet um hh:mm:ss" (Appendix C). `[derived]` from FR-8c.20 (the operator sees that a mail is late) | approved |
| FR-8c.22 | Must | The printer status page shall show where admin mails go (the recipient of FR-8c.35, FR-8c.19) without a way to change it there; "Empfänger ändern" is gone. `[user]` 2026-12-15 (v0.71; replaces the entry on the printer page) | approved |
| FR-8c.23 | Must | A recipient changed in the admin panel shall apply from the next send attempt, also to alerts already waiting, without a booth restart. `[derived]` FR-8c.35 (v0.71; replaces the printer page's storage and log) | approved |
| FR-8c.24 | Must | When the booth lowers *paper left* or *prints left* (FR-8.1, FR-8.15) from 2 or more to 1, it shall queue one last alert for that count ("Papier – nur noch 1 Blatt" / "Farbkassette – nur noch 1 Druck", Appendix C). `[user]` 2026-12-15 (event 1, photobooth-setup `event-1-findings.md` §4) | approved |
| FR-8c.25 | Must | The printer status page and Quick Settings (FR-12b.44) shall each have a switch "E-Mail bei fast leer" on / off, on by default; while it is off, no low alert (FR-8c.4) is queued, and each one not queued is logged as `mail-skipped` with cause `low-off`. The warnings on the printer status page (FR-8.2, FR-8.4) and the last and empty alerts (FR-8c.24, FR-8c.5) do not depend on it. `[user]` 2026-12-15 (event 1, photobooth-setup `event-1-findings.md` §5) | approved |
| FR-8c.26 | Must | The settings section shall have a switch "E-Mail bei letztem Blatt / Druck" on / off, on by default; while it is off, no last alert (FR-8c.24) is queued, and each one not queued is logged as `mail-skipped` with cause `last-off`. `[user]` 2026-12-15 (the last alert switchable too) | approved |
| FR-8c.27 | Must | The switches of FR-8c.25 and FR-8c.26 shall survive a booth restart and apply from the next alert; each change shall be logged with time and browser, and every open printer status page shall show the current setting within {{T_ui}}. `[derived]` as FR-8c.17, FR-12b.39 | approved |
| FR-8c.28 | Must | The admin panel's mail section shall have a block "Konto für Admin-Mails" (German UI) with a switch `mail.admin_account` "Separates Mailkonto für Admin-Mails verwenden", off by default, and the account's settings `mail.admin_host`, `mail.admin_port` (default 587), `mail.admin_secure` (default `tls`, choices as `mail.secure`), `mail.admin_username`, `mail.admin_password` and `mail.admin_fromAddress`, text fields empty by default; shown in the same admin views as upstream's SMTP settings. Admin mails are the alerts of §8c and the test mail of `booth-mode event` (FR-16b.14). `[user]` 2026-12-15 (spread the sending over two accounts so one account's count rises less) | approved |
| FR-8c.29 | Must | While `mail.admin_account` is on and the admin account is complete (`mail.admin_host` and `mail.admin_fromAddress` valid and not upstream's example values), the first attempt of every admin mail shall go through the admin account: host, port, encryption and login of FR-8c.28, from `mail.admin_fromAddress`, to the recipient of FR-8c.35. Guest photo mails (§8d, §8e) keep upstream's SMTP settings. `[user]` 2026-12-15 | approved |
| FR-8c.30 | Must | While `mail.admin_account` is off, admin mails shall be sent as FR-8c.8 (upstream's SMTP settings, the guest account). `[user]` 2026-12-15 (approved as "while the admin host is empty"; trigger now the switch of FR-8c.28, v0.71) | approved |
| FR-8c.31 | Must | When the first attempt of an admin mail through the admin account fails, it shall be tried again at once through the guest account (as FR-8c.8); when that fails too, each further attempt (FR-8c.11, after {{T_mail_retry}}) shall use the other account than the attempt before: admin, guest, admin, … While the guest account is not set up (FR-8c.18), every attempt uses the admin account. The guest account is the backup of the admin account. `[user]` 2026-12-15 (admin mails are urgent) | approved |
| FR-8c.32 | Must | While `mail.admin_account` is on and the admin account is not complete (FR-8c.29), admin mails shall be queued and sent through the guest account as FR-8c.30, and the printer status page shall show "Admin-Mailkonto unvollständig – Versand über Gast-Konto" (Appendix C). No alert is queued only while neither account can send: the guest account not set up (FR-8c.18) and the admin account off or not complete. `[user]` 2026-12-15 | approved |
| FR-8c.33 | Should | The printer status page's mail status shall name the account that sends: "Versand über Admin-Konto" or "Versand über Gast-Konto" (Appendix C). `[derived]` FR-8c.19 | approved |
| NFR-8c.34 | Must | `mail.admin_username` and `mail.admin_password` shall not reach guest pages (`api/settings.php` carries `secret` for both, as for upstream's mail login) and no password shall be written to a log. `[derived]` §15 | approved |
| FR-8c.35 | Must | The recipient of admin mails shall be set in the admin panel's mail section: `mail.admin_to` "Empfänger der Admin-Mails" (German UI), empty by default, used whatever `mail.admin_account` is; empty means the sender address of the account the attempt goes through. An address that is not valid or upstream's example value shall not be saved and the admin panel shall mark the setting. `[user]` 2026-12-15 | approved |
| FR-8c.36 | Must | While the guest backup account (FR-8e.10) is switched on and complete, it shall be the last account of an admin mail: admin account, guest account, backup account. In the first round each account that can send is tried once, at once after the failure before (extends FR-8c.31); each further attempt follows {{T_mail_retry}} later through the next account in that order, going round. While the guest account pauses (FR-8e.14) it is left out, and when the backup account sends an alert that the guest account could not, that pause starts, for the photo mails too. The printer status page names it "Versand über Ersatzkonto" while it is the first account (FR-8c.33). `[user]` 2026-12-22 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8c.1 | Mail set up, switch on, paper 10 · print, printer reports `No Ink (07)` | one mail, subject "Photobooth: Farbkassette fehlt", body with the hint, `No Ink (07)`, the photo, "Kopie 1 von 1" and both counts | no mail; two mails; the raw line as subject | integration |
| FR-8c.1 | Copy enters `ERROR` with `Paper Feed (02)`, paper 0 · build the alert | subject "Photobooth: Papier leer" (the count at the error, FR-8.6) | "Papiereinzug gestört" | unit |
| FR-8c.2 | Copy stalls (a print layer runs past its limit) → `AWAIT_OPERATOR` | one mail "Photobooth: Drucker reagiert nicht – bitte Personal rufen" | no mail; the ERROR wording | integration |
| FR-8c.3 | No request · the printer error stops the queue (job sent from outside the booth) | one mail naming the error and the queue release | no mail; one mail per CUPS poll | integration |
| FR-8c.4 | Paper 4, prints 10 · one print reaches `DONE` | one mail "Photobooth: Papier fast leer – noch 3 Blatt" | no mail; a mail for the ink | integration |
| FR-8c.4 | Paper 3 (already low) · one print | no low mail at 2 | a mail at 2 | unit |
| FR-8c.5 | Paper 1 · one print reaches `DONE` | one mail "Photobooth: Papier laut Zähler leer – bitte nachfüllen" | no mail; a low mail instead | integration |
| FR-8c.6 | Paper 10 · operator enters 2, then 0 | no mail | any mail | unit |
| FR-8c.7 | Copy in `ERROR` for 20 CUPS polls and 20 printer queries; a stop that lasts 20 polls | one alert each | a second alert | unit |
| FR-8c.8 | Admin panel SMTP set to the test stack's mail server · one alert | mail received from and to `mail.fromAddress`, through the configured host and port with STARTTLS and login | another sender or recipient; no login | integration |
| FR-8c.9 | Mail server accepts the connection and never answers · print one photo | print screen shows every stage, `DONE` within the simulator's print time + {{T_cups_poll}} | a stage late by more than {{T_ui}}; the print waits for the mail | integration |
| FR-8c.10 | Same hanging server | the attempt stopped after {{T_mail_send}} ± 2 s, logged as failed | an attempt longer than {{T_mail_send}} + 2 s | integration |
| FR-8c.11 | Mail server refuses, then accepts · two alerts | first retry {{T_mail_retry}} ± 2 s after the failure; both mails arrive, in queue order | lost alert; order changed; retry at once in a loop | integration |
| FR-8c.12 | Server refusing · alert older than {{T_mail_keep}} | dropped, warning logged, not sent later | sent after {{T_mail_keep}}; dropped silently | unit |
| FR-8c.13 | {{MAIL_OUTBOX_MAX}} alerts waiting · one more | oldest dropped with a warning, newest kept | more than {{MAIL_OUTBOX_MAX}} waiting | unit |
| FR-8c.14 | One alert waiting (server refusing) · restart booth-printd, server accepts | the alert is sent after the restart | alert lost | integration |
| FR-8c.15 | The cases of FR-8c.1, 8c.11, 8c.12, 8c.16, 8c.18 | log entries `mail-queued`, `mail-sent`, `mail-failed` (warning), `mail-dropped` (warning), `mail-skipped` with the cause | an alert with no log entry | integration |
| FR-8c.16 | Fresh install · open the printer status page; switch off · printer error | switch shown, on; with it off no mail, `mail-skipped` (off) | switch missing or off by default; a mail while off | e2e |
| FR-8c.17 | Switch off · restart booth-printd | still off; the change logged with time and browser | back on; change not logged | integration |
| FR-8c.18 | `mail.host` = `smtp.example.com` · printer error | page shows "E-Mail nicht eingerichtet …", no mail, `mail-skipped` (not set up) | a send attempt | e2e |
| FR-8c.19 | Server refusing, one alert waiting | page shows the address, "Nicht gesendet: 1 – neuer Versuch hh:mm:ss" and the error; after the server accepts, "Zuletzt gesendet: hh:mm:ss" | stale count; no error shown | e2e |
| FR-8c.20 | Server refusing, low alert waiting · operator enters a full count; server accepts | alert dropped (`resolved`, no warning), never sent | the alert sent after the refill; warning | integration |
| FR-8c.20 | Alerts for a copy error, a queue stop and a low count · copy decided, queue released, count refilled or lowered to 0, one attempt running | each dropped; the running attempt kept; refs kept across a restart | stale alert sent; running attempt cut | unit |
| FR-8c.21 | Alert sent at once; alert sent after 62 s | no late line; first line "Gesendet verspätet um hh:mm:ss" | late line on a prompt mail; none on a late one | unit |
| FR-8c.8 | Recipient set in the admin panel (`mail.admin_to`, FR-8c.35) · one alert | mail received from `mail.fromAddress` by the recipient only; `mail-sent` names it | sent to the sender address; recipient as sender | integration |
| FR-8c.4 | Threshold 3, paper 3 → 2 → 1 | no low alert at 2 or 1 | a low alert "noch 1 Blatt" | unit |
| FR-8c.24 | Mail set up, switches on, paper 2, prints 10 · one print reaches `DONE` | one mail "Photobooth: Papier – nur noch 1 Blatt" with the time, both counts and the refill line | no mail; a low mail "noch 1 Blatt"; a mail for the ink | integration |
| FR-8c.24 | Paper 2 → 1 → 0; prints 2 → 1 by "Blatt verbraucht?" → Ja after `LAYER_1` (FR-8.15); a last alert waiting when its count reaches 0 | one last alert per count at 1, "Farbkassette – nur noch 1 Druck" for the ink; empty alert at 0; the waiting last alert dropped (`resolved`) | a second last alert; a last alert at 2 or 0 | unit |
| FR-8c.25 | Low switch off, threshold 3 · paper 4 → 3 → 2 → 1 → 0 | no low alert, `mail-skipped` with cause `low-off` at 3; last alert at 1, empty alert at 0 | a low alert while off; last or empty alert skipped | unit |
| FR-8c.25 | Printer page, settings open · switch "E-Mail bei fast leer" off; paper 4 · one print | switch shows "aus"; "Papier fast leer – noch 3 Blatt" on the page; no mail | warning gone from the page; a low mail | e2e |
| FR-8c.26 | Last switch off · paper 2 → 1 → 0; threshold 3, paper 4 → 3 | no last alert, `mail-skipped` with cause `last-off` at 1; empty alert at 0; low alert at 3 | a last alert while off; low or empty alert skipped | unit |
| FR-8c.27 | Both switches off · restart booth-printd | both still off; each change logged (`mail-low`, `mail-last`) with time and browser | back on; change not logged | unit |
| FR-8c.27 | Two printer pages open, settings open on both · switch "E-Mail bei letztem Blatt / Druck" off on one | the other page shows "aus" within T_ui | the other page stale | e2e |
| FR-8c.22 | Recipient set in the admin panel · open the printer status page | "E-Mail an *(address)*" shown; no "Empfänger ändern", no entry | a way to change the recipient on the page | e2e |
| FR-8c.23 | Alert waiting (server refusing) · change `mail.admin_to` in the admin panel · server accepts | the alert goes to the new recipient without a restart | alert to the old address | integration |
| FR-8c.28 | Fresh config, admin browser · open the admin panel's mail section | block "Konto für Admin-Mails" with the switch "Separates Mailkonto für Admin-Mails verwenden" off and the six settings; port 587, encryption `tls`, the rest empty | a setting missing; another default; the switch on | e2e |
| FR-8c.29 | Guest account = test mail server login A, admin account = login B (other login and sender), switch on, recipient R · one alert; one guest photo mail | alert received by R from B's address, logged in as B; photo mail from A's address, logged in as A | the alert through A; the photo mail through B | integration |
| FR-8c.29 | As above · `booth-mode` test mail (`bin/booth-print-mail`) | sent through B, from B's address | sent through A | integration |
| FR-8c.30 | Admin account complete, switch off · one alert | alert through A from `mail.fromAddress` (as FR-8c.8) | an attempt through B | integration |
| FR-8c.31 | Switch on, B refusing (test mail server `fail` for B), A working · one alert | attempt 1 through B fails; attempt 2 through A at once (within 2 s) and sent | waiting T_mail_retry before trying A; a second mail | integration |
| FR-8c.31 | Switch on, A and B refusing · one alert; then B accepting | attempts B, A at once, then after T_mail_retry each B, A, B …; sent through B once it accepts | the same account twice in a row; an attempt sooner than T_mail_retry after the second | integration |
| FR-8c.31 | Switch on, B refusing, guest account not set up (`mail.host` empty) · one alert | every attempt through B, T_mail_retry apart | an attempt through the unset guest account | unit |
| FR-8c.32 | Switch on, admin sender empty; then `photobooth@example.com` · printer error | alert queued and sent through A; page shows "Admin-Mailkonto unvollständig – Versand über Gast-Konto"; with A not set up as well: no alert, "E-Mail nicht eingerichtet" | an attempt through B; no alert while A works | e2e |
| FR-8c.33 | Switch on, account complete; then switch off · open the printer status page | "Versand über Admin-Konto"; then "Versand über Gast-Konto" | no account named; the wrong one | e2e |
| NFR-8c.34 | Admin login set, `dev.loglevel` 2 · load `api/settings.php` as a guest; send an alert with B refusing | both `secret`; B's password in no log file | the real login in the page; the password in a log | integration |
| FR-8c.35 | Admin browser · set "Empfänger der Admin-Mails" to R, save, alert; set "nope", save; clear, save, alert through A | alert to R; "nope" not saved and the setting marked; cleared → alert to A's sender address | mail to another address; invalid address saved | e2e |
| FR-8c.36 | Admin and backup account on and complete, admin and guest account refusing · one alert; then a guest photo mail | alert sent through the backup account within 4 s of the first failure, in the order admin, guest, backup; the photo mail straight through the backup account | the alert waiting T_mail_retry before the backup account; the guest account tried for the photo mail | integration |
| FR-8c.36 | All three accounts refusing · one alert; the guest account paused meanwhile | admin, guest, backup at once, then T_mail_retry apart going round; without the guest account while it pauses | an account skipped or tried twice in a row while others can send; attempts sooner than T_mail_retry after the first round | unit |

## 8d. Photo Mail Attachments

### 8d.1 Purpose

A guest who asks for the photo by e-mail (upstream's mail dialog; upstream sends it at once through `api/sendPic.php`) gets the framed photo and also the **original**: the file upstream keeps in `data/tmp/` under the same name while `picture.keep_original` is on — the camera picture before frame and filters (for a collage, the collage before its frame). `[user]` 2026-12-10, details 2026-12-14

Storing addresses for later (`mail.send_all_later`) is unchanged: it sends no mail at once. The SMTP settings, subject and text are upstream's. `[user]` 2026-12-14

Since v0.65 the mail carries a smaller **mail copy** of each picture (at most 3000 px, JPEG quality 85), made in advance while the guest types the address, not the stored file: on the event laptop the second attachment made a send about three times as long (laptop upload ~350 KB/s, a test mail ~5.3 MB with both files as stored, framed 4650×3149). The stored photos, prints, gallery and QR downloads are not changed. `[user]` 2026-12-15

### 8d.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8d.1 | Must | While `mail.attach_original` is on and the original `data/tmp/<f>` can be read, a photo mail for photo `<f>` shall carry two attachments: first the framed photo `data/images/<f>` named `<f>`, then the original named `<name>-original.<ext>` (`<f>` = `<name>.<ext>`, e.g. `20260101_120000-original.jpg`); each as the mail copy of FR-8d.5 of the stored file. `[user]` 2026-12-14; mail copies `[user]` 2026-12-15 (v0.65; was: byte-identical to the stored files) | approved |
| FR-8d.2 | Must | While the original cannot be read (missing, e.g. `picture.keep_original` was off or the file was deleted), the photo mail shall be sent with the framed photo only, the guest shall get the same success answer as with both, and a warning naming the photo shall be written to upstream's main log (shown from `dev.loglevel` 1). `[user]` 2026-12-14 | approved |
| FR-8d.3 | Must | The admin panel's mail section shall have a switch `mail.attach_original`, labelled "Original-Foto zusätzlich anhängen" (German UI), on by default; while it is off, the photo mail carries the framed photo only, as upstream, and logs no warning. `[user]` 2026-12-14 | approved |
| FR-8d.4 | Must | A photo mail to several recipients (comma-separated, upstream sends one mail each) shall carry the attachments of FR-8d.1 / FR-8d.2 in every mail. `[derived]` FR-8d.1 | approved |
| FR-8d.5 | Must | Each attachment of a photo mail (framed photo and original; from the photo view and from the gallery) shall be a **mail copy** of the stored picture, saved as JPEG at quality MAIL_JPEG_QUALITY = **85**: a picture whose long side is more than MAIL_MAX_SIDE = **3000 px** scaled down so that its long side is 3000 px, aspect ratio kept; a smaller one at its own size, never enlarged (the camera's original at the default camera settings, 2976×1984, saved by the camera at about quality 98). When the copy is not smaller than the stored file, the stored file is attached. The stored files in `data/images/` and `data/tmp/` stay byte-identical. `[user]` 2026-12-15 (v0.65; original re-saved too, owner the same day after the laptop measure: 2.52 MB → 0.65 MB); not-smaller rule `[derived]` (a send never gets bigger) | approved |
| FR-8d.6 | Must | While a mail copy cannot be made (the picture's size cannot be read, it cannot be decoded, not enough memory), that attachment shall be the stored file as it is, the mail is sent and the guest gets the same answer, and a warning naming the photo shall be written to upstream's main log (shown from `dev.loglevel` 1). `[derived]` FR-8d.2 (the guest still gets the photo) | approved |
| FR-8d.7 | Must | The mail copies of a photo shall be made in advance: making them starts as soon as the mail dialog opens for that photo (photo view or gallery), so that a send finds them ready. A send whose copies are still being made waits for that one run (no second run for the same photo); a send with no run started makes them itself. Ready copies are kept outside the web server's folders, reused by further sends of the same photo, and deleted MAIL_COPY_KEEP = **15 min** after they were made, and with the photo when it is deleted. `[user]` 2026-12-15 (start at dialog open; keep time and reuse approved the same day) | approved |
| FR-8d.8 | Must | Making mail copies shall not slow the booth's screens: it runs at the lowest CPU and disk priority of the laptop (`nice` 19, idle I/O class), one photo at a time; while it runs, the booth page, the mail dialog (typing, the on-screen keyboard), the gallery and the printer page shall answer as without it (state poll within {{T_ui}}). `[user]` 2026-12-15 ("the UI still needs to be very responsive"); lowest priority approved the same day | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8d.1 | Mail set up with the test mail server, `mail.attach_original` default, photo `<f>` taken · send it to one guest address through `api/sendPic.php` | answer `success: true`; one mail with two attachments in this order: `<f>` with the picture size of `data/images/<f>` after FR-8d.5, `<name>-original.jpg` with the picture size of `data/tmp/<f>` after FR-8d.5 | one attachment; both named alike; the original first | integration |
| FR-8d.1 | Unit: image names `20260101_120000.jpg`, `a.b.jpeg`, `noext` | original names `20260101_120000-original.jpg`, `a.b-original.jpeg`, `noext-original` | a path in the name; the extension lost | unit |
| FR-8d.2 | As FR-8d.1, `data/tmp/<f>` removed, `dev.loglevel` 1 · send | `success: true`; one mail with `<f>` only; a WARNING in `var/log/main.log` naming `<f>` | error to the guest; no mail; an empty second attachment | integration |
| FR-8d.3 | Fresh config · open the admin panel's mail section; set the switch off, save · send | switch shown and on; with it off one mail with `<f>` only and no warning; on again → two attachments | switch missing or off by default; the original attached while off | integration |
| FR-8d.4 | As FR-8d.1 · send to two addresses in one entry | two mails, each with both attachments in order | a mail without the original; one mail to both | integration |
| FR-8d.5 | As FR-8d.1, the stored framed photo's long side over 3000 px (e.g. 4650×3149) and the original's under 3000 px (e.g. 2976×1984, saved at quality 95) · send | framed attachment 3000 px on its long side, aspect ratio within 1 px of the stored file's; original attachment the stored original's size; both JPEG quality 85 (estimated from the quantisation tables, ± 2) and smaller than the stored files; SHA-256 of `data/images/<f>` and `data/tmp/<f>` unchanged; no new file in `data/` | an attachment larger than 3000 px; a picture enlarged; an attachment bigger than its stored file; a stored file changed | integration |
| FR-8d.5 | Unit: sizes 4650×3149, 3149×4650, 3000×2000, 2976×1984, 3001×1; a copy not smaller than the stored file | 3000×2032, 2032×3000, 3000×2000, 2976×1984, 3000×1; the stored file attached without a warning | a long side over 3000 px; a picture enlarged; the bigger copy attached; a side of 0 | unit |
| FR-8d.6 | As FR-8d.1, `data/tmp/<f>` replaced by a file that is not a picture, `dev.loglevel` 1 · send | `success: true`; second attachment byte-identical to `data/tmp/<f>`; a WARNING in `var/log/main.log` naming `<f>` | error to the guest; no mail; the attachment left out | integration |
| FR-8d.7 | As FR-8d.5 · open the mail dialog for `<f>`, wait until the copy is ready, then send; second case: send within 0.2 s of opening | ready copy before the send; first case: the send takes no longer than a send of the same file sizes without copying + 0.5 s; second case: one run only (one copy made), mail as FR-8d.5; after MAIL_COPY_KEEP (test hook ages it) and after deleting the photo the copy is gone; the copy not reachable by URL | the send making a second copy; a copy reachable over HTTP; copies left after their time | integration |
| FR-8d.8 | As FR-8d.5, a 6000×4000 framed test photo · open the mail dialog, and while its copy is made poll `api/booth/state.php` and type into the address field | the copy process runs at nice 19 in the idle I/O class (read from `/proc`); every state poll answers within T_ui; typed characters appear within T_ui | a poll slower than T_ui; the process at normal priority; two copy processes at once | integration |


## 8e. Photo Mail Dialog

### 8e.1 Purpose

The guest's mail dialog (upstream's `showMailForm`, opened from the photo view's mail button or from the gallery; it sends at once through `api/sendPic.php`) gives no sign while the mail is on its way and answers in English. At event 1 (acceptance E-1, F-E1-2) guests tapped "Senden" 7–9 times within seconds. The dialog shall show that it is sending, take one send at a time, answer in German, close by itself after a sent mail, and then leave the guest on the photo view or take them to the start screen, as the admin panel says. `[user]` 2026-12-15

Storing addresses for later (`mail.send_all_later`) goes through the same dialog and the same answers ("E-Mail-Adresse gespeichert"). The mail itself and its attachments (§8d) are unchanged. `[user]` 2026-12-15

Since v0.94 a second guest mail account can take over when the first cannot send (FR-8e.10–8e.15): at event 1 the only account reached the provider's send limit and guests got no more photo mails. The mail alerts use it as their last account (FR-8c.36). `[user]` 2026-12-22

### 8e.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8e.1 | Must | From the guest's send (the dialog's send button, or Enter on a keyboard; upstream's on-screen keyboard has no Enter key) until `api/sendPic.php` answers, a dark layer shall cover the whole mail dialog with the loading circle of FR-7.28 and "E-Mail wird gesendet …" (Appendix B, photo mail dialog); it shall be shown before the request leaves the page. `[user]` 2026-12-15 | approved |
| FR-8e.2 | Must | While the layer of FR-8e.1 is shown, only that one request shall be sent: the send button, Enter, the address field, the on-screen keyboard and the dialog's close button shall not react; no photo shall start (buzzer, keys), the print key shall not print, and upstream's automatic return to the start screen (`picture.time_to_live`) and other upstream page reloads shall wait until the layer is gone. `[user]` 2026-12-15 | approved |
| FR-8e.3 | Must | On a successful answer the layer shall show, in place of the loading circle, the check mark of FR-7.29 drawn by its animation and "E-Mail gesendet" (with `mail.send_all_later`: "E-Mail-Adresse gespeichert") for {{T_mail_done}}; then the mail dialog shall close by itself. `[user]` 2026-12-15 | approved |
| FR-8e.4 | Must | On a refused or failed answer the layer shall close, the dialog stays open with the address still in the field, and the dialog shall show the German text of the cause from Appendix B (photo mail dialog) under the field: no address, an invalid address, too many mails (upstream's limit per browser), or not sent (any other cause: the mail server refused or failed — the provider's send limit included —, the photo is missing, the server answered with an error). No English server text shall be shown to the guest. `[user]` 2026-12-15 | approved |
| FR-8e.5 | Must | If `api/sendPic.php` has not answered {{T_mail_wait}} after the send, the layer shall close as for "not sent" (FR-8e.4) and the dialog can be used again. (The server may still deliver that mail; a second send by the guest may then arrive twice.) `[user]` 2026-12-15 | approved |
| FR-8e.6 | Must | A photo mail on its way shall not hold up the booth page's other requests: `api/sendPic.php` shall release the browser's PHP session before it talks to the mail server, so print state, print requests and a second page of the same browser answer as without the mail; each wait for the mail server (connect, each reply) is limited to {{T_mail_send}}. Upstream's limit of 10 sends per minute per browser counts each send that reaches the mail server, refused or not. `[derived]` FR-8e.2, FR-8e.5, FR-8c.9 | approved |
| FR-8e.7 | Must | The admin panel's mail section shall have a switch `mail.back_to_photo`, labelled "Nach dem Senden auf der Fotoansicht bleiben" (German UI), on by default. When the dialog closes after a successful send (FR-8e.3) and was opened from the photo view: with the switch on, the photo view stays and upstream's automatic return to the start screen starts again from then; with it off, the booth shall show the start screen within {{T_ui}}, and browser back and a reload do not bring that photo view back. Opened from the gallery, the gallery stays, whatever the switch. `[user]` 2026-12-15 | approved |
| FR-8e.8 | Must | The admin panel's mail section shall have a switch `mail.hide_mail_button`, labelled "E-Mail-Knopf nach dem Senden ausblenden" (German UI), on by default. While it is on, after a successful send from the photo view that stays (FR-8e.7) the photo view shall have no mail button, and no mail dialog shall open from it, until that photo view closes; the next photo's view has it again; the print button stays; the gallery keeps its mail button. `[user]` 2026-12-15 (v0.63; replaces hiding the print button after a mail) | approved |
| FR-8e.9 | Must | The texts of the dialog's layer and answers shall be German and match Appendix B (photo mail dialog) word for word. `[derived]` FR-7.3, FR-7.9 | approved |
| FR-8e.10 | Must | The admin panel's mail section shall have a block "Ersatzkonto für Gast-Mails" (German UI) with a switch `mail.backup_account` "Ersatzkonto für Gast-Mails verwenden", off by default, and the account's settings `mail.backup_host`, `mail.backup_port` (default 587), `mail.backup_secure` (default `tls`, choices as `mail.secure`), `mail.backup_username`, `mail.backup_password` and `mail.backup_fromAddress`, text fields empty by default; shown after upstream's SMTP settings (the main account) and before the admin mail account (FR-8c.28), in the same admin views. The sender name stays `mail.fromName`. `[user]` 2026-12-22 (second guest mail account as a backup; at event 1 the only account reached the provider's send limit) | approved |
| FR-8e.11 | Must | When a guest's photo mail cannot be sent through the main account and the backup account is switched on and complete (`mail.backup_host` and `mail.backup_fromAddress` valid and not upstream's example values), the booth shall send it at once through the backup account, from `mail.backup_fromAddress`, within the same request; the guest sees only the sending layer and then "E-Mail gesendet". This holds for the provider's send limit, a refused login or sender address, a main mail server that cannot be reached, and any other error, but not when the server refuses the guest's address (unknown, invalid, mailbox full) or in the case of FR-8e.12: then the mail counts as not sent (FR-8e.4). The cause is taken from the server's words before its code (IONOS answers "mailbox unavailable" to an unknown address and to a used-up limit). Without internet neither account can be reached: not sent, and the backup account does not take over (FR-8e.14). While the switch is off or the account is not complete, only the main account is used. `[user]` 2026-12-22 | approved |
| FR-8e.12 | Must | When the main account's server got the whole mail but gave no answer to it, the mail shall not be sent again through the backup account; it counts as not sent (FR-8e.4). `[derived]` (the server may have taken it; the guest would get it twice) | approved |
| FR-8e.13 | Must | While both accounts are tried, each wait for an account's connection and login shall be limited to {{T_mail_connect}} instead of {{T_mail_send}}, and the backup account shall not be started later than {{T_mail_failover}} after the guest's send. `[derived]` FR-8e.5 (the guest's dialog gives up after {{T_mail_wait}}; a mail sent after that would be sent a second time by the guest) | approved |
| FR-8e.14 | Must | After the backup account sent a mail that the main account could not, the main account shall pause for {{T_mail_pause}}, counted from its failure: guest mails go straight to the backup account and the main account is not tried, also when the backup account fails. The first guest mail after the pause tries the main account again; when that fails and the backup account sends it, the next pause starts. No test mails are sent. No pause starts when the backup account did not send either. Saving the admin panel ends the pause (the account may have been repaired, `[derived]`); a restart does not. `[user]` 2026-12-22 (not on every mail, a fixed interval) | approved |
| FR-8e.15 | Must | Each account that failed to send a photo mail shall be logged in the main log with the account, the cause (FR-8e.11), the mail server's own answer (code and text) and the account that sent the mail instead, or none, also with `dev.loglevel` 0; addresses masked in event mode (FR-16b.12). `[derived]` (event 1: the limit's wording was lost, failures were logged at debug level only) | approved |
| NFR-8e.16 | Must | `mail.backup_username` and `mail.backup_password` shall not reach guest pages (`api/settings.php` carries `secret` for both) and no mail password shall be written to a log. `[derived]` NFR-8c.34, §15 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8e.1 | Photo taken, mail dialog open from the photo view, a guest address entered, the answer of `api/sendPic.php` held 3 s · tap "Senden" | layer with the loading circle and "E-Mail wird gesendet …" over the whole dialog before the request is seen by the page's network, until the answer | no layer; the layer only after the answer; the dialog's buttons visible and clear above the layer | e2e |
| FR-8e.1 | As above with the on-screen keyboard (`mail.virtualKeyboard` on) · type the address on it, press Enter on a real keyboard; while the layer is shown tap its letter keys | the same layer, one request; the on-screen keys add no letter while the layer is shown | the form sent without the layer; letters added under the layer | e2e |
| FR-8e.2 | Layer shown, answer held 3 s · tap "Senden" 5 times, press Enter, tap the close button, type a letter, press the print key and the photo key | exactly one `api/sendPic.php` request; the dialog still open with the address unchanged; no print request, no countdown | a second request; the dialog closed; the address changed; a print or photo started | e2e |
| FR-8e.2 | `picture.time_to_live` 5 s · layer shown, answer held 8 s | no page reload while the layer is shown; the photo view stays after it | a reload or the start screen under the layer | e2e |
| FR-8e.3 | Mail set up with the test mail server · send to one guest address from the photo view | check mark drawn and "E-Mail gesendet" in the layer; the dialog closes by itself T_mail_done (± 0.5 s) later; one mail at the test mail server | dialog still open after T_mail_done + 1 s; English or upstream text; two mails | integration |
| FR-8e.3 | `mail.send_all_later` on · add an address | "E-Mail-Adresse gespeichert" with the check mark, then the dialog closes | "E-Mail gesendet" for a stored address | e2e |
| FR-8e.4 | Mail set up · send with an empty field; with "nope"; with the test mail server failing (`fail`) | "Bitte E-Mail-Adresse eingeben"; "Ungültige E-Mail-Adresse – bitte prüfen" with "nope" still in the field; "E-Mail konnte nicht gesendet werden – bitte später noch einmal versuchen"; the dialog usable again each time | English server text ("Invalid email addresses", "Failed to send"); the field cleared after a refusal; the dialog closed | integration |
| FR-8e.4 | Test mail server failing · 11 sends within a minute from one browser | sends 1–10 "E-Mail konnte nicht gesendet werden …"; send 11 "Zu viele E-Mails – bitte in einer Minute noch einmal versuchen" | "Rate limit exceeded" shown; more than 10 sends reach the mail server | integration |
| FR-8e.5 | Answer of `api/sendPic.php` held for good · send | the layer closes T_mail_wait (± 2 s) after the send with "E-Mail konnte nicht gesendet werden – bitte später noch einmal versuchen"; a second send possible | layer stays; page reload; the dialog closed | e2e |
| FR-8e.6 | Test mail server not answering (`hang`) · send a photo mail from the photo view; while it waits, fetch `api/booth/state.php` from the page and open the booth page in a second tab of the same browser | the state answers and the second page's start screen loads within T_ui each; the mail request ends with "not sent" within T_mail_send + T_ui | the state or the second page waiting for the mail; the mail request still open after T_mail_wait | integration |
| FR-8e.7 | Mail set up, `mail.back_to_photo` default · send from the photo view | after the dialog closes, the photo view of that photo with its print button, its mail button hidden (FR-8e.8 default); the start screen `picture.time_to_live` after the close | the start screen right after the send; the timeout counted from the photo | integration |
| FR-8e.7 | `mail.back_to_photo` off · send from the photo view; then browser back | the start screen within T_ui of the dialog's close; back does not show the photo view | the photo view stays; the start screen before the check mark | integration |
| FR-8e.7 | Either switch value · send from the gallery | the dialog closes; the gallery stays open on that photo | the start screen or the photo view after a gallery send | integration |
| FR-8e.7 | Fresh config · open the admin panel's mail section | switches "Nach dem Senden auf der Fotoansicht bleiben" shown and on, "E-Mail-Knopf nach dem Senden ausblenden" shown and on | a switch missing; other defaults | integration |
| FR-8e.8 | `mail.hide_mail_button` on (default) · send from the photo view; call upstream's mail button handler on that view; take a new photo; then with the switch off, send again | the photo view without its mail button, the print button there; no dialog opens; the new photo's view has its mail button; with the switch off the mail button stays after the send | the mail button after the send; a dialog from the hidden button; the next photo without its mail button | integration |
| FR-8e.9 | Walk every layer and answer text (sending, sent, stored, each refusal, not sent, no answer) · collect the dialog's visible text | every string equals its Appendix B row | other wording; English text | e2e |
| FR-8e.10 | Fresh config · open the admin panel's mail section | block "Ersatzkonto für Gast-Mails" with the switch "Ersatzkonto für Gast-Mails verwenden" off and the six settings; port 587, encryption `tls`, the rest empty; between upstream's SMTP settings and "Konto für Admin-Mails" | a setting missing; another default; the switch on | integration |
| FR-8e.11 | Backup account on and complete, main account failing (test mail server `fail` for its login) · send from the photo view | "E-Mail gesendet"; one mail, logged in as the backup account, from its sender address, with the same attachments as through the main account | "not sent" shown; no mail; two mails; the main account's sender address | integration |
| FR-8e.11 | Backup account on and complete, both accounts failing · send | "E-Mail konnte nicht gesendet werden – bitte später noch einmal versuchen"; the address kept | a mail; the layer staying | integration |
| FR-8e.11 | Main account failing · send with the backup account complete but switched off; then switched on without its sender address | not sent both times | a mail through the backup account | integration |
| FR-8e.12 | Backup account on and complete, the main account's server takes the whole mail and closes without an answer (`drop`) · send | "not sent"; exactly one mail at the test mail server, the main account's | a second mail through the backup account | integration |
| FR-8e.13 | Backup account on and complete, the main account's server accepts the connection and never answers · send; send the next photo | "E-Mail gesendet" through the backup account between T_mail_connect and T_mail_connect + 5 s after the send; the second mail through it without that wait | the guest waiting T_mail_send for the main account; "not sent"; the wait again for the second mail | integration |
| FR-8e.13 | Main account fails T_mail_failover − 1 s after the send; T_mail_failover + 1 s after it | backup account started; not started | a backup attempt after T_mail_failover | unit |
| FR-8e.14 | A mail sent through the backup account (main account at its send limit) · the main account accepts again; send the next photo; then again T_mail_pause after the switch | the second mail through the backup account, the third through the main account | the main account tried during the pause; the third mail through the backup account | integration |
| FR-8e.15 | `dev.loglevel` 0, backup account on, main account failing · send | one new line in the main log with the account `main`, the server's answer with its code and `backup` as the account that sent | no line; the server's answer missing | integration |
| NFR-8e.16 | Backup login set, `dev.loglevel` 2, both accounts failing · load `api/settings.php` as a guest; send | both `secret`; neither mail password in the main log | either password or the backup user name on a page or in the log | integration |
| FR-8e.11 | Backup account on and complete, the main account's server refuses the guest's address as unknown · send | "not sent", the address kept; no attempt through the backup account; the next mail to a good address goes through the main account | a mail or an attempt through the backup account; a pause of the main account | integration |
| FR-8e.11 | Server answers: IONOS's and other providers' texts for a send limit, unknown address, full mailbox, refused login, refused sender, blocked server, no answer | each classified as its cause; "mailbox unavailable" with a limit text as the limit | an unknown address taken for another cause; a limit taken for an unknown address | unit |
| FR-8e.14 | Main and backup account unreachable (no internet); then both reachable · send twice | first mail not sent, no pause; the second through the main account | a pause after an outage of both | unit |

## 8f. WebDAV Photo Upload

### 8f.1 Purpose

Besides upstream's FTP/SFTP upload (admin section "FTP-Server", config `ftp`), the booth can upload every new photo to a **WebDAV** server (Nextcloud, ownCloud, a NAS, Apache `mod_dav`), set up in its own admin panel section "WebDAV-Server" (config `webdav`). It uploads the photo, tests the connection, points the QR code at the uploaded photo and deletes it on the server. `[user]` 2026-12-14. Unlike the FTP upload it has no thumbnail and no gallery page: downloads and any gallery are the web server's job (v0.88, `[user]` 2026-12-19 (OD15)).

The two uploads are independent; the QR code points to one of them at most. `[user]` 2026-12-14

Terms: `<f>` the photo's file name; **WebDAV folder** the folder `webdav.path` below `webdav.url`: its levels split at `/`, each level as a slug (upstream's `SlugUtility`, e.g. `Hochzeit Anna` → `hochzeit-anna`), empty levels left out, so an empty `webdav.path` is `webdav.url` itself (v0.88). For the FTP/SFTP upload only (FR-8f.13): **storage folder** the set parts of `<folder>/<title>` (as slugs) below `ftp.baseFolder`, an empty part left out (v0.84, FR-8f.14; before: upstream's `n-a`); **webpage URI** `ftp.urlTemplate` with `%website%`, `%folder%` and `%title%` (each as slug) replaced; **gallery page** upstream's page, switch `ftp.create_webpage`. Since v0.84 the FTP photo goes straight into the storage folder; the subfolders `images/` and `thumbs/` and the thumbnail only exist for the gallery page, the only thing that reads them. Since v0.88 the WebDAV section has none of `baseFolder`, `folder`, `title`, `urlTemplate`, `create_webpage`, `template_location`: their values in an older configuration are dropped and not used.

### 8f.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8f.1 | Must | The admin panel shall have a section "WebDAV-Server" (German UI; "WebDAV Server" in English) with its own navigation entry, in the panel's own layout (one card per setting, as every section), holding `enabled`, `url`, `username`, `password`, a "Verbindung testen" button, `path` ("Ordner"), `useForQr`, `website` and `delete`, and nothing else; switches off and text fields empty by default; shown in the same admin views (basic/advanced) as the matching FTP settings (`path` as `ftp.folder`). `[user]` 2026-12-14; one folder field, no gallery page settings v0.88 `[user]` 2026-12-19 (OD15) | approved |
| FR-8f.2 | Must | While `webdav.enabled` is on, the booth shall upload each new photo after it is processed, in the background (FR-8g.9; before v0.80: before its result screen shows), byte-identical, creating missing folders, logging in with `webdav.username` / `webdav.password` (Basic or Digest) when a username is set: `data/images/<f>` to `<WebDAV folder>/<f>`, and nothing else (no thumbnail, no `images/` or `thumbs/`, no page). `[user]` 2026-12-14; layout `[user]` 2026-12-18 (bench test of v0.81 on the laptop); one folder v0.88 `[user]` 2026-12-19 (OD15) | approved |
| FR-8f.3 | Must | The WebDAV upload shall not depend on the FTP upload: with both on, each photo is on both servers; with WebDAV on and FTP off, only on the WebDAV server; with WebDAV off, the booth sends no photo to the WebDAV server. `[user]` 2026-12-14 | approved |
| FR-8f.4 | Must | While the WebDAV upload fails (server unreachable, login refused, an error answer), the guest shall get the result screen of the photo as without the upload, and an ERROR naming the photo and `webdav.url` (no password) shall be written to upstream's main log at every `dev.loglevel`. `[derived]` §1.3 (the booth keeps taking photos); unlike upstream's FTP upload, whose failure ends the photo with an error | approved |
| FR-8f.5 | Must | A WebDAV request shall give up when connecting takes longer than T_webdav_connect = **5 s** or when it has moved less than 1 byte per second for T_webdav_stall = **15 s**; a slow upload that keeps moving data is not cut off (no total limit). The first failed request ends the photo's upload (FR-8f.4), so with a server that stops answering the upload ends at most T_webdav_connect + T_webdav_stall + 10 s after the photo was processed (v0.80; the photo view does not wait for it, FR-8g.9). `[derived]` FR-8f.4 (values proposed; a stalled request measured 21 s on the test server, 2026-12-14) | approved |
| FR-8f.6 | Must | The "Verbindung testen" button shall test the server URL with the login entered in the form, also before saving, and show "Erfolgreich mit dem WebDAV-Server verbunden." when the server lists the URL, else "Verbindung zum WebDAV-Server nicht möglich!"; without a valid `http(s)://` URL it shows "Fehlende Parameter! Füllen Sie alle erforderlichen Eingaben aus." and marks the URL setting. The test needs the admin login (when `login.enabled`) and the page's CSRF token. `[user]` 2026-12-14 | approved |
| FR-8f.7 | Must | While `webdav.enabled` and `webdav.useForQr` are on, the QR codes of a photo (result screen, gallery, print) shall encode `webdav.website` exactly as written (trimmed), then the WebDAV folder followed by `/` when it is not empty, then `<f>`. A `/` is put between the Webseite and the rest only when the Webseite ends in neither `/` nor `=`. E.g. Webseite `https://example.de/photo.php?f=`, `webdav.path` `2026/Hochzeit Anna` → `https://example.de/photo.php?f=2026/hochzeit-anna/<f>`; Webseite `https://example.de/fotos`, `webdav.path` empty → `https://example.de/fotos/<f>`. Without `qr.append_filename` the QR encodes `webdav.website` alone. `[user]` 2026-12-14; folder and slash rule v0.88 `[user]` 2026-12-19 (OD15) | approved |
| FR-8f.8 | Must | At most one of `ftp.useForQr` and `webdav.useForQr` shall be on: switching one on in the admin panel switches the other off at once, and a save with both on keeps the one switched on last. While both are on all the same (e.g. a deployment config file sets `ftp.useForQr`), the QR codes use WebDAV. `[user]` 2026-12-14 ("either the WebDAV or the FTP one") | approved |
| FR-8f.9 | Must | While `webdav.enabled` and `webdav.delete` are on, deleting a photo in the booth shall delete `<WebDAV folder>/<f>` on the WebDAV server when it exists; with `webdav.delete` off it stays. A failed delete is logged as in FR-8f.4 and the local delete stands. `[user]` 2026-12-14; one layout v0.88 `[user]` 2026-12-19 (OD15) | approved |
| FR-8f.10 | Must | The WebDAV upload shall write no gallery page (`index.php`, `config.inc.php`) and no thumbnail, whatever an older configuration holds (`webdav.create_webpage` on); a page written earlier stays on the server. `[user]` 2026-12-19 (OD15: downloads and the gallery are the web server's job) | approved |
| NFR-8f.11 | Must | The WebDAV username and password shall not reach guest pages: the booth's browser configuration (`api/settings.php`) carries `secret` for both, as for FTP. `[derived]` §15 | approved |
| FR-8f.13 | Must | Upstream's FTP/SFTP upload (`ftp.*`) shall keep its own settings (`baseFolder`, `folder`, `title`, `urlTemplate`, `create_webpage`, `template_location`) and work as follows. Upload: with the gallery page off, `data/images/<f>` straight into the storage folder and no thumbnail; with it on, `images/<f>` and `thumbs/<f>` in the storage folder and the page (FR-8f.10's files, written once, not overwritten by later photos). QR (with `ftp.useForQr`): with the gallery page off, `ftp.website` exactly as written followed directly by `<f>` (no slash, folder or `images/` added); with it on, the webpage URI followed by `/images/<f>`; without `qr.append_filename` no `<f>` and no `/images/`. Delete (`ftp.delete`): the photo in either layout. `[user]` 2026-12-18 (bench test of v0.81 on the laptop); FTP rules moved here from FR-8f.2, FR-8f.7, FR-8f.9 in v0.88 `[user]` 2026-12-19 (OD15) | approved |
| FR-8f.14 | Must | No path on the server and no address shall have an `n-a` part or a double slash: an empty level of `webdav.path`, and an empty `ftp.folder`, `ftp.title` or `ftp.baseFolder`, is left out (also of the FTP webpage URI). With none set the photo is at `/<f>` below the server's address (WebDAV: `webdav.url`; FTP: its root). `[user]` 2026-12-18 (bench test of v0.81 on the laptop); WebDAV levels v0.88 | approved |
| FR-8f.15 | Must | The address a QR code encodes from an upload (FR-8f.7, FR-8f.13) shall be used as written: the booth shall never put its own address (`http://localhost/` in the kiosk) or any other host in front of it, also not when the Webseite value has no `https://`. `[user]` 2026-12-18 (bench test of v0.81 on the laptop) | approved |
| FR-8f.16 | Must | The admin panel shall not save a "Webseite" (`ftp.website`, `webdav.website`) changed to a value that is not empty and does not start with `https://` (leading and trailing spaces trimmed), and shall show "Webseite muss mit https:// beginnen" (Appendix C) at that setting; the saved value is kept. A value already in the configuration that the save does not change (written by photobooth-setup or an older version) is kept and used as written (FR-8f.15). `[user]` 2026-12-18 (https only); unchanged value kept `[derived]` (the test stack's gallery website is `http://`, written by photobooth-setup) | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8f.1 | Fresh config, admin browser · open the admin panel, open the "WebDAV-Server" navigation entry | section shown with exactly the settings of FR-8f.1, each as a card; switches off, text fields empty | section missing; a setting missing; Basisordner, Titel, URL-Vorlage, the gallery page switch or the template location shown; a switch on by default | e2e |
| FR-8f.2 | Test WebDAV server, WebDAV on with a fresh two-level `path` · take a photo, wait for its upload to end | image on the server at `<WebDAV folder>/<f>`, SHA-256 equal to the booth's file; nothing else in the folder (no `images/`, no `thumbs/`, no thumbnail, no page) | file missing or different; a thumbnail, subfolder or page uploaded | integration |
| FR-8f.2 | Unit: `url` with and without trailing slash and path; `path` empty, one level, two levels, with spaces, umlauts and punctuation, with leading, trailing and double slashes, a level of only punctuation | base URI ends in exactly one `/` with the path kept; WebDAV folder the levels as slugs joined by one `/` (`2026/Hochzeit Anna` → `2026/hochzeit-anna`), empty and punctuation-only levels left out, empty `path` → photo path `<f>` | the URL's last folder lost; a double slash; `n-a`; a level as typed | unit |
| FR-8f.3 | FTP (web-ftp) and WebDAV on · photo 1; FTP off · photo 2; WebDAV off, FTP on · photo 3 | photo 1 on both servers; photo 2 on WebDAV only; photo 3 on web-ftp only, not on WebDAV | a photo missing where it belongs; a photo on a switched-off server | integration |
| FR-8f.4 | WebDAV on with (a) a closed port, (b) a wrong password, `dev.loglevel` 0 · take a photo each | result screen of each photo; an ERROR in `var/log/main.log` naming the photo and the URL; the password not in the log | error to the guest; no result screen; no log line; the password logged | integration |
| FR-8f.5 | WebDAV on with a server that accepts and never answers · take a photo | the upload ends at most T_webdav_connect + T_webdav_stall + 10 s after the photo was processed (the photo view does not wait for it, FR-8g.9); an ERROR naming the photo | the upload never ending; no ERROR | integration |
| FR-8f.5 | Unit: the WebDAV client's settings | connect timeout 5 s; low-speed limit 1 byte/s for 15 s; no total time limit | a total time limit; no stall limit | unit |
| FR-8f.6 | Admin browser · enter the test server's URL and login without saving, press "Verbindung testen"; then a wrong password; then an empty URL | the three texts of FR-8f.6 in that order; the URL card marked after the third; config file unchanged | success with the wrong password; the form values saved by the test | e2e |
| FR-8f.6 | No CSRF token · POST to `api/testWebdavConnection.php` with the test server's URL and login | 403, no connection result in the answer | a connection test without the token | integration |
| FR-8f.7 | WebDAV on with `useForQr`, `path` `<fresh>/Party Gäste`, website `<test site>/photo.php?f=` (a script on the test site that sends the file below the WebDAV root named by `f`) · take a photo, read the result screen's QR code, open it as a phone | the QR decodes to the website followed by `<fresh>/party-gaste/<f>`; opening it returns the photo (same SHA-256) | the FTP or `qr.url` address; a level as typed; a slash or `images/` added after `=`; the booth's host added | e2e |
| FR-8f.7 | Unit: WebDAV QR URL of `<f>` with Webseite ending in `=`, in `/`, in neither (e.g. `https://example.de/fotos`), with spaces around; `path` empty, one and two levels, with spaces; `qr.append_filename` on/off; older config with `webdav.create_webpage` on | `=`/`/`: Webseite + folder + `/` + `<f>` without an extra slash; neither: one `/` added; empty path: Webseite + `<f>`; off: Webseite alone; `create_webpage` ignored | a double slash; no slash after `…/fotos`; `/images/`; a slug missing | unit |
| FR-8f.8 | Admin browser, FTP QR switch on · switch the WebDAV QR switch on; save; switch FTP's on again | FTP's switches off at once; saved: WebDAV on, FTP off; then WebDAV's switches off | both on in the form; both saved on | e2e |
| FR-8f.8 | Unit: save rule with both on (FTP before, WebDAV before, both before); QR source with both on | the one switched on last stays on, WebDAV if both were on; QR source WebDAV | both kept on; FTP as QR source with both on | unit |
| FR-8f.9 | WebDAV on, `delete` on · take a photo, delete it in the booth; `delete` off · the same | with `delete` on, `<WebDAV folder>/<f>` gone from the server (404); with it off, still there | file left with delete on; file removed with delete off | integration |
| FR-8f.10 | WebDAV on, fresh `path`, an older config with `webdav.create_webpage` on and a template location set (written into the config file) · take a photo | only `<f>` in the WebDAV folder: no `index.php`, no `config.inc.php`, no `images/`, no `thumbs/` | a page or thumbnail written | integration |
| NFR-8f.11 | WebDAV login set · load `api/settings.php` as a guest | `webdav.username` and `webdav.password` are `secret` | the real login in the page | integration |
| FR-8f.13 | FTP (web-ftp) on with `useForQr`, folder and title set, gallery page off · take a photo, open its QR, delete it with `ftp.delete` on | photo at `<folder>/<title>/<f>` on web-ftp, no thumbnail; QR = `ftp.website` + `<f>` opens it; after the delete 404 | upstream's `images/` + `thumbs/` layout; a thumbnail uploaded | integration |
| FR-8f.14 | WebDAV on with `path` empty; FTP with base folder, folder and title empty · take a photo | photo at `/<f>` on the WebDAV server and at the FTP root; no `n-a` anywhere on either server | a `n-a` folder; the photo below a subfolder | integration |
| FR-8f.15 | Unit: QR address with a Webseite without `https://` (`example.de/photo.php?f=`), WebDAV and FTP, as the QR image, the print QR and the gallery get it | `example.de/photo.php?f=<f>` (WebDAV: with the folder) exactly | `http://localhost/` or any host in front | unit |
| FR-8f.16 | Admin panel, FTP and WebDAV sections · enter `http://example.de/`, `example.de/`, ` https://example.de/p.php?f= `, save; then save another setting with an `http://` website already in the config file | the first two refused with "Webseite muss mit https:// beginnen" (en: "Website must start with https://") at that setting, the old value kept; the third saved trimmed; the unchanged `http://` value kept by the other save | a non-https value saved; an unchanged value from the config file refused or lost | e2e |

## 8g. QR Code

### 8g.1 Purpose

With `qr.enabled` on, upstream always shows a QR button next to "Drucken" and "Neues Foto" on the photo view (`template/components/stage.results.php`) and on the chroma page (`chroma/index.php`). The button opens the enlarged QR window (`showQrCode`: the QR, then a help text). The admin shall be able to hide that button. `[user]` 2026-12-16

The page a QR code leads to may need a user name and password (at the booth: the photo web server's login, `PHOTO_USER` / `PHOTO_PASSWORD` in photobooth-setup). The guest shall be able to read that login under the QR code. The admin enters it in the admin panel. It is shown to guests only. The booth does not use it for anything else and does not keep it in step with the photo server: the admin does that by hand. `[user]` 2026-12-16

Unchanged: the gallery's own QR (`qr.pswp`) and its button, the QR's content (`qr.url`, `qr.append_filename`), the caption `qr.short_text` and the help text (`qr.custom_text`, `qr.text`).

### 8g.2 Settings

All are in the admin panel's QR section, with German labels (Appendix C, admin panel QR settings).

| Key | Type | Default | Meaning |
|---|---|---|---|
| `qr.show_button` | switch | off | Show the QR button on the photo view and the chroma page (FR-8g.1) |
| `qr.show_login` | switch | off | Show the web login under the QR code (FR-8g.3) |
| `qr.login_user_label` | text | `Benutzer` | Label of the user name line |
| `qr.login_user` | text | empty | User name of the page the QR leads to |
| `qr.login_password_label` | text | `Passwort` | Label of the password line |
| `qr.login_password` | text | empty | Password of the page the QR leads to, stored and shown as plain text |

### 8g.3 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8g.1 | Must | The admin panel's QR section shall have a switch `qr.show_button`, off by default. While `qr.enabled` is on and the switch is on, the photo view and the chroma page shall show the QR button, as upstream. While the switch is off, neither page shall show it, and the enlarged QR window shall not open from either page. The small QR on the result photo (`qr.result`) and the gallery's QR and its button stay as they are. `[user]` 2026-12-16 | approved |
| FR-8g.2 | Must | The admin panel's QR section shall have the text fields `qr.login_user_label` (default "Benutzer"), `qr.login_user` (default empty), `qr.login_password_label` (default "Passwort") and `qr.login_password` (default empty). The booth shall store them, and the admin panel shall show `qr.login_password` as plain text. `[user]` 2026-12-16 | approved |
| FR-8g.3 | Must | The admin panel's QR section shall have a switch `qr.show_login`, off by default. While it is off, no login line (FR-8g.4) shall appear on any guest screen, whatever the fields of FR-8g.2 hold. `[user]` 2026-12-16 | approved |
| FR-8g.4 | Must | While `qr.show_login` is on, each login field that is not empty shall give one line, "*label*: *value*". The user name line comes from `qr.login_user_label` and `qr.login_user`, and the password line from `qr.login_password_label` and `qr.login_password`. The user name line comes first. An empty `qr.login_user` or `qr.login_password` shall give no line. The text shall appear exactly as entered: no markup interpreted, nothing cut off. A value wider than the QR wraps onto further lines. `[user]` 2026-12-16 | approved |
| FR-8g.5 | Must | On the small QR on the result photo (`qr.result` not `hidden`), the login lines of FR-8g.4 shall appear inside the same rounded white box as the QR, below the QR and below the caption `qr.short_text` if it is shown. The box grows taller to hold them. The QR image keeps its size, and at every `qr.result` position the whole box stays within the visible screen. With no login line, the box looks as it did before this chapter. `[user]` 2026-12-16 | approved |
| FR-8g.6 | Must | The enlarged QR window (`showQrCode`, wherever it opens) shall show the login lines of FR-8g.4 between the QR and the help text. `[user]` 2026-12-16 | approved |
| FR-8g.7 | Must | The booth shall not use the fields of FR-8g.2 for anything but the lines of FR-8g.4. No upload, gallery, mail, print or other request of the booth shall send them or depend on them. `[user]` 2026-12-16 | approved |
| FR-8g.8 | Must | The default labels and the admin panel labels of §8g shall be German and match Appendix C (admin panel QR settings) word for word. `[derived]` FR-7.3 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8g.1 | Fresh config, `qr.enabled` on · take a photo; open the chroma page with a photo; open the gallery | no QR button on the photo view or the chroma page; the small result QR at its `qr.result` position; the gallery's QR button there | a QR button on either page; the gallery's QR button gone | e2e |
| FR-8g.1 | `qr.enabled` on, `qr.show_button` on · take a photo, tap the QR button; the same on the chroma page | the button next to "Drucken" / "Neues Foto" on both pages; the enlarged window opens with the QR of that photo | button missing; no window | e2e |
| FR-8g.1 | `qr.show_button` off · on the photo view, call upstream's QR button handler (`[data-command="qrbtn"]` click) and send its keyboard shortcut, if any | no enlarged window opens | the window opens from a hidden button | e2e |
| FR-8g.1 | `qr.enabled` off, `qr.show_button` on · take a photo | no QR button and no QR anywhere, as upstream | a QR button shown with QR off | e2e |
| FR-8g.2 | Fresh config · open the admin panel's QR section; enter `max`, `p@ss w<rd>"&`, labels `Name` and `Kennwort`, save, reload the panel | four fields with the defaults "Benutzer", empty, "Passwort", empty; after save and reload the entered values unchanged, the password readable as text | a field missing; other defaults; a value changed or escaped wrongly; the password masked | integration |
| FR-8g.3 | Fields filled, `qr.show_login` off (default) · take a photo, `qr.result` `right right--bottom`; open the enlarged window | no login line in the small box or the window; the box as before this chapter | a login line while the switch is off | e2e |
| FR-8g.4 | `qr.show_login` on; cases: both filled; only the user name; only the password; both empty; password `<b>x</b> & "y"`; a user name of 60 characters without spaces · take a photo | both filled: "Benutzer: max", then "Passwort: …"; only one: that line only; both empty: no line; markup shown as typed; the 60-character value wrapped inside the box, all characters visible | a line with an empty value; a bare label; markup interpreted; text cut off or outside the box | e2e |
| FR-8g.5 | `qr.show_login` on, both fields filled, `qr.short_text` set · take a photo at each `qr.result` position (screen 1280×800 and 1920×1080) | in one white rounded box: QR, caption, user name line, password line, top to bottom; QR image the same size as with `qr.show_login` off; the box entirely inside the viewport | lines outside the box; QR smaller; the box cut off at the screen edge | e2e |
| FR-8g.5 | As above, `qr.short_text` empty · take a photo | QR, then the login lines directly below it in the box | an empty caption gap; lines above the QR | e2e |
| FR-8g.6 | `qr.show_login` on, `qr.show_button` on, both fields filled · open the enlarged window from the photo view, from the chroma page and from the gallery's QR button | QR, the login lines, then the help text (custom or default), in that order, each time | the lines below the help text or missing | e2e |
| FR-8g.7 | Test stack, fields filled with values that match no account · take a photo (FTP upload), open the gallery and the photo page the QR leads to, send a photo mail, print | upload, gallery, mail and print work as with the fields empty; the values appear in no request of the booth (test proxy log, FTP and mail server logs) except the guest page's own config | a request carrying a value; any flow failing or changing when the values change | integration |
| FR-8g.8 | Walk the admin panel's QR section and a guest screen with default labels · collect the texts | every string equals its Appendix C row | other wording; English text | e2e |

The password is shown to every guest at the booth and stored as plain text in the Photobooth configuration (§15, accepted risk). The Wi-Fi password must never be entered here (NFR-15.5).

### 8g.4 QR code while the photo uploads

The FTP and the WebDAV upload no longer hold the processing screen ("Foto wird bearbeitet"): the photo view comes as soon as the photo is processed, and the QR shows a blurred placeholder until the photo is on the server. `[user]` 2026-12-16 (v0.78)

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8g.9 | Must | The FTP and the WebDAV upload of a photo shall not hold the processing screen: the photo view shall appear as soon as the photo is processed, as with both uploads off; the uploads run on in the background. `[user]` 2026-12-16 | approved |
| FR-8g.10 | Must | An upload in the background shall run to its end (done or failed) also when the guest leaves the photo view, takes the next photo or opens the gallery; the uploads of several photos shall run one after another, in the order the photos were taken. `[user]` 2026-12-16 | approved |
| FR-8g.11 | Must | While `qr.enabled` is on and the upload the photo's QR points to (FR-8f.8: WebDAV with `webdav.useForQr`, FTP with `ftp.useForQr`) has not finished, the QR in the small box (FR-8g.5) and in the enlarged window (FR-8g.6, wherever it opens) shall be a fixed dummy pattern, blurred, with the guest print screen's loading circle on top (§7; not upstream's spinner icon, which is a gear in the booth's icon set, v0.84 `[user]` 2026-12-18 (bench test of v0.81 on the laptop)). The box keeps its size and position; the caption, the login lines and the help text are shown sharp. Only that upload counts; the other may still run. While no upload feeds the QR (`qr.url`), the real QR is shown at once. `[user]` 2026-12-16 | approved |
| FR-8g.12 | Must | The dummy pattern, as shown blurred, shall not be readable as a QR code. `[derived]` FR-8g.11 (the placeholder never leads anywhere; owner: "fixed pattern, not scannable") | approved |
| FR-8g.13 | Must | When the QR's upload has finished, the small box and an open enlarged window shall change to the sharp real QR within {{T_ui}}, fading from the blurred dummy over {{T_qr_fade}}; the loading circle goes. `[user]` 2026-12-16 | approved |
| FR-8g.14 | Must | When the QR's upload fails (FR-8f.4, FR-8f.5, FR-8g.16), the small box shall fade out over {{T_qr_fade}} within {{T_ui}} and not come back for that photo. `[user]` 2026-12-16 | approved |
| FR-8g.15 | Must | An enlarged window that is open when the QR's upload fails, or is opened for that photo afterwards, shall show "QR-Code nicht verfügbar" (Appendix C) instead of the QR, keep the login lines and the help text, and close by itself after {{T_qr_fail_close}}. `[user]` 2026-12-16 | approved |
| FR-8g.16 | Must | A failed FTP upload shall not end the photo with an error (upstream did): as FR-8f.4, the guest keeps the photo view, and an ERROR naming the photo and the FTP server (no password) shall be written to upstream's main log at every `dev.loglevel`. `[user]` 2026-12-16 | approved |
| FR-8g.17 | Must | Printing and the photo mail shall not wait for an upload; a printed QR (`print.qrcode`) encodes the same address as the photo view's QR, whether the upload has finished or not. `[user]` 2026-12-16 | approved |

Accepted risk `[user]` 2026-12-16: an upload still running when the laptop reboots, crashes or loses power is lost; that photo is not on the server and its QR may keep showing the placeholder. Not covered by a requirement.

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8g.9 | WebDAV (QR source) and FTP on, the WebDAV server slowed to finish after 20 s · take a photo; the same with both uploads off | photo view at most 1 s later than with the uploads off; the photo on both servers afterwards | the processing screen waiting for an upload | integration |
| FR-8g.10 | WebDAV slowed (10 s per photo) · take photo 1, at once start photo 2, open the gallery; then wait | both photos on the server, photo 1 finished before photo 2; no upload cancelled | a photo missing on the server; photo 2 before photo 1 | integration |
| FR-8g.11 | `qr.enabled`, WebDAV QR source slowed, `qr.show_button` and `qr.show_login` on · take a photo, look at the box, open the enlarged window, open the gallery's QR | box at its position and size with the blurred dummy and the print screen's loading circle (no gear); caption and login lines sharp; the same in both windows; with the QR from `qr.url` (no upload): the real QR at once | the real QR before the upload ends; no circle; login lines or help text blurred; the box missing or moved | e2e |
| FR-8g.12 | Screenshot of the box and of the enlarged window while blurred, at 1280×800 and 1920×1080 · decode with a QR reader (`jsqr`) | no code found | any code decoded | e2e |
| FR-8g.13 | As FR-8g.11, enlarged window open · the upload finishes | box and window show the sharp real QR within T_ui after the upload's end, fading over T_qr_fade (0.4–0.6 s measured), no circle; the QR decodes to the photo's address | a jump without fade; blur or circle left; the dummy kept | e2e |
| FR-8g.14 | WebDAV QR source with a closed port; then FTP QR source with a wrong password · take a photo each | the box fades out within T_ui after the failure, stays away; the photo view stays | the real or dummy QR left; an error screen | e2e |
| FR-8g.15 | Upload failing · (a) window open at the failure, (b) window opened after it | "QR-Code nicht verfügbar", login lines and help text shown; the window closes by itself T_qr_fail_close later (± 0.5 s) | the dummy or a QR in the window; the window staying open | e2e |
| FR-8g.16 | FTP on with a wrong password, `dev.loglevel` 0 · take a photo | photo view as without the upload; an ERROR in `var/log/main.log` naming the photo and the FTP server; the password not in the log | an error to the guest; no photo view; no log line; the password logged | integration |
| FR-8g.17 | WebDAV QR source slowed, `print.qrcode` on · take a photo, press "Drucken" at once; send a photo mail at once | print request accepted without waiting; the print image's QR decodes to the photo view's address; the mail sent without waiting for the upload | the print or the mail waiting for the upload; another address on the print | integration |

## 8h. Photo File Names

### 8h.1 Purpose

The photo's file name is the only thing that keeps a photo online from strangers: the QR code links to it by name on the photo server, and the server keeps it for about 3 days (owner's setup: upload to the owner's own web space, served by a `photo.php?f=<name>` page there). `[user]` 2026-12-18

Upstream's `Image::createNewFilename()` (`src/Image.php`) makes the "random" name as `md5(microtime())`: it looks random but comes from the time the photo was taken. Someone who knows roughly when a photo was taken can work out every possible name for that time on their own computer and then try only those on the server. `[code]` Owner's estimate, at 100 requests a second: the photo right after one's own (±10 s, about 2 × 10⁷ names) in about 2.5 days; any photo of an event day (6 h, 500 photos online, about 2 × 10¹⁰ names) in about 5 days. With 128 bits from a secure random source, guessing is not feasible. Two names made in the same microsecond are also the same. The other option, `dateformatted` (`20261218_153000.jpg`), can be guessed in minutes. `[user]` 2026-12-18

Upstream's default for `picture.naming` is `dateformatted` (`src/Configuration/Section/PictureConfiguration.php`). `[code]`

Names are made in `api/capture.php` (photo, collage, video, and the temporary rename of a leftover file), `api/selfie.php`, `api/chromakeying/save.php` (two places) and `api/print.php` (the print file). `[code]` The `<database>_` prefix that `api/capture.php` puts in front of the name when `database.file` is not `db` stays as it is. Moving a deleted photo into the `deleted` folder (`FileUtility::moveToDeleted`, `uniqid()` on a clash) makes no new photo name and is not covered.

Not covered: photos already online with old names (delete or rename them on the server before the next event); the photo server and its `photo.php` page, which already accept 32-character hex names and delete photos after 3 days with a daily job; signed links (an HMAC key in the link), not needed while names are random; reporting the `md5(microtime())` naming to upstream, which the owner wants so the fix need not be carried in the fork. `[user]` 2026-12-18

### 8h.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-8h.1 | Must | With `picture.naming` `random`, the name part of a new file name shall be made from 16 bytes of the operating system's secure random source (`random_bytes()`), written as hex (`bin2hex()`). `[user]` 2026-12-18 (R1) | approved |
| FR-8h.2 | Must | A random name shall be the optional `<database>_` prefix, exactly 32 lowercase hex characters and the extension (`.jpg`, `.mp4` for video). Thumbnails, prints, QR codes, the gallery, deleting a photo and the photo upload shall work with these names without other changes. `[user]` 2026-12-18 (R2) | approved |
| FR-8h.3 | Must | No random name shall contain or be made from a predictable value: no `microtime()`, `time()`, `uniqid()`, counter, `rand()`, `mt_rand()`, or a hash of any of them. `[user]` 2026-12-18 (R3) | approved |
| FR-8h.4 | Must | If the secure random source fails, the photo shall not be saved: no file in `data/images`, `data/thumbs` or `data/tmp` for it, an ERROR in the log, and the guest gets upstream's normal capture error. No weaker source shall be used instead. `[user]` 2026-12-18 (R4) | approved |
| FR-8h.5 | Must | Before a random name is used, the booth shall check that no file of that name exists in the images folder (`data/images`); if one does, it shall make a new name, up to 5 tries, and then fail as FR-8h.4. `[user]` 2026-12-18 (R5) | approved |
| FR-8h.6 | Must | Every place of the fork that makes a name for a taken or made file (single photo, collage, selfie, the print file, the temporary rename) shall use FR-8h.1 when the name is random. `[user]` 2026-12-18 (R6); chroma photo and video left out v0.83: not used at the booth, like filters, and off at events (FR-8h.11) `[user]` 2026-12-18. They share the name function of FR-8h.1 all the same. | approved |
| FR-8h.7 | Should | The admin panel's help text for `picture.naming` shall say that `dateformatted` names can be guessed and must not be used for photos reachable online (Appendix C). `[user]` 2026-12-18 (R7) | approved |
| FR-8h.8 | Should | A new installation shall have `picture.naming` `random` by default. `[user]` 2026-12-18 (R8) | approved |
| FR-8h.9 | Should | While the photo upload is on (`ftp.enabled` or `webdav.enabled`, §8f) and `picture.naming` is `dateformatted`, the admin panel shall show the warning of Appendix C next to the naming setting and next to each upload switch that is on, as soon as either setting changes (before saving) and after saving. It warns but does not block saving. `[user]` 2026-12-18 (R9) | approved |
| FR-8h.11 | Must | At events, chroma keying (`keying.enabled`), video (`video.enabled`) and filters (`filters.enabled`) shall be off: the booth does not use them `[user]` 2026-12-18. photobooth-setup's install check (`install-booth.sh --check`, also run by the event-mode self-check, FR-16b.14) reports each one that is on. | approved |
| FR-8h.10 | Must | At events, `picture.naming` shall be `random`. `[derived]` FR-8h.8 (a default does not change an existing configuration that already holds `dateformatted`, upstream's old default) | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-8h.1 | Unit · make 10,000 random names | every name matches `^[0-9a-f]{32}\.jpg$`; all different | a wrong format; a repeat | unit |
| FR-8h.1 | Unit · make two names with the clock held at the same microsecond (time functions stubbed) | different names | the same name | unit |
| FR-8h.2 | Test stack, `picture.naming` `random`, upload on · take a photo; open its thumbnail, the gallery, the QR link (upload server), print it, delete it | name `^[0-9a-f]{32}\.jpg$`; each step works; QR link opens the photo | a step failing for the new name | integration |
| FR-8h.2 | As above, `database.file` `event1` · take a photo | name `^event1_[0-9a-f]{32}\.jpg$` | the prefix lost or doubled | integration |
| FR-8h.3 | Source · search `src/`, `api/` and `lib/` for `microtime(`, `md5(time`, `uniqid(`, `mt_rand(`, `rand(` and `time()` and check every hit | no hit builds a photo or print file name (moveToDeleted's `uniqid()` is the only name-related hit, out of scope) | a hit in name making | unit |
| FR-8h.4 | Integration with the random source made to fail (test hook) · take a photo | capture error to the guest; no new file in `data/images`, `data/thumbs`, `data/tmp`; ERROR in the log | a photo saved; a name made another way | integration |
| FR-8h.5 | Unit · the random source stubbed to give name A, then B; a file A in the images folder · make a name; then with A for 5 tries | B; after 5 tries a failure as FR-8h.4 | A reused; more than 5 tries | unit |
| FR-8h.6 | Test stack, `random` · take a collage quickly (all shots), a selfie; print one | every saved and print file name has 32 hex characters; collage results of quick shots unrelated | a time-based name anywhere | integration |
| FR-8h.7 | Admin panel · open the help of the naming setting | the Appendix C text | no warning | e2e |
| FR-8h.8 | Fresh install (empty config) · read `picture.naming` | `random` | `dateformatted` | unit |
| FR-8h.9 | Admin panel, upload on · set naming to `dateformatted` (not saved); save; switch naming to `random`; then `dateformatted` with upload off | warning next to both settings before and after saving; gone with `random`; gone with upload off; saving possible with the warning shown | no warning; warning blocks saving; warning stays with `random` | e2e |
| FR-8h.10 | Booth configured for an event · read the config | `picture.naming` `random` | `dateformatted` | integration |
| FR-8h.11 | Booth configured for an event · read the config; then `install-booth.sh --check` with each of the three switched on in turn | all three off; with one on, the check names it as MISSING | one of them on at an event; the check silent | integration |
| FR-8h.10 | Event laptop · take a photo, scan its QR code with a phone | the link's name has 32 hex characters and opens the photo | a date name in the link | bench |

---

# Part B — Interfaces (L1)

## 9. CUPS Status Interface

### 9.1 Purpose

Delivers, for the `selphy` queue: whether a job was accepted, each job's state (pending / processing / completed / cancelled / aborted), whether the queue is stopped, the printer's state and error message, the backend's printer-state messages for the active job, and — while the queue is stopped — the printer's own status from a standalone query.

**Observed source data** `[code]` (P-1, §17.3.1; job 28 from the 2026-11-22 event): with `FAST_RETURN=0` the backend reports the printer state about once a second as `printer-state-message` and `job-printer-state-message`: `Waiting for printer idle`, `Waiting for printer acknowledgement`, `Printer state: Feeding Paper`, `Printer state: Printing YELLOW` / `MAGENTA` / `CYAN` / `LAMINATE`, `Print complete (0 copies remaining)`. Errors appear as `Printer error: <text>`, e.g. `Printer error: Paper Feed (02)`, and stay in `job-printer-state-message` after the job ends. IPP `Get-Job-Attributes` keeps completed / cancelled / aborted apart (FR-9.3). Errors seen in P-1: `Paper Feed (02)` (empty tray inserted), `No Paper (03)` (tray removed), `No Ink (07)` (cassette removed), `Unknown Error (0c)` (ink sheet torn, during printing); each stopped the queue with the job pending (FR-9.6), `printer-state-reasons` was `media-empty,paused` for the paper and ink errors, so only the message text tells them apart.

**Printer status query** `[code]` (P-1): `BACKEND=canonselphyneo gutenprint53+usb -s`, as root, about once a second while the queue is disabled. It showed the printer print the held photo (*Feeding Paper → Printing … → Idle*) while CUPS still reported the job pending, and *Idle* without printing after a power cycle (photo lost). It hung twice per print for ~17 s (`libusb error -7`, `Unable to attach to printer`) at layer changes, with wrong layer names around the hangs (R14).

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-9.1 | Must | Shall report job acceptance or refusal for each print request. `[derived]` FR-5.1, FR-5.9 | approved |
| FR-9.2 | Must | Shall report printer errors with the CUPS/Gutenprint message text (e.g. `Paper Feed (02)`), including when the backend has stopped the queue. `[code]` | approved |
| FR-9.3 | Must | Shall distinguish completed, cancelled and aborted jobs (not `lpstat -W completed`, which lists cancelled jobs too). `[code]` | approved |
| FR-9.4 | Must | A failed printer status read while a job is processing shall not be reported as a printer error. `[code]` R2 | approved |
| FR-9.5 | Must | A printer error shall reach the tracker within {{T_cups_poll}}. `[derived]` FR-7.5, T_cups_poll | approved |
| FR-9.6 | Must | Shall report a job left pending in a stopped queue as pending, so reconciliation (FR-6.4) can find it. `[code]` R3 | approved |
| FR-9.10 | Must | Shall deliver the backend's printer-state messages for the active job (`Feeding Paper`, `Printing YELLOW/MAGENTA/CYAN/LAMINATE`, `Print complete`) to the tracker within {{T_cups_poll}}, tagged with the job ID they belong to. `[user]` §2.3 | approved |
| FR-9.14 | Must | A backend message not in that list shall be delivered to the tracker as *unknown*, with its text, and logged. `[user]` §2.3 (split from FR-9.10 v0.36) | approved |
| FR-9.7 | Must | While the queue is stopped and a copy is in `ERROR` or `AWAIT_OPERATOR`, shall start the next printer status query {{T_printer_poll}} after the previous one ended (answered, failed or stopped, FR-9.13). `[user]` R14 | approved |
| FR-9.11 | Must | No printer status query shall run while the queue is enabled, a CUPS backend is attached to the printer, or `cupsenable` runs. `[user]` R14 (split from FR-9.7 v0.36) | approved |
| FR-9.15 | Must | When the queue stops while a job is processing and no backend error stopped it (the booth's own `cupsdisable` at a restart, FR-5.13, or one run by hand), no printer status query shall start until {{T_backend_gone}} after the stop: CUPS ends that backend with SIGTERM and kills it only after its `JobKillDelay`, and shows no sign of when it has gone. `[derived]` FR-9.11 `[user]` approved 2026-11-28,, R14; CUPS 2.4 probe 2026-11-28 (job `pending`, printer `stopped`/`paused` from the stop on, backend still running) | approved |
| FR-9.16 | Must | A backend message `Failure to receive data from printer (libusb error -4 …)` for the active job (`LIBUSB_ERROR_NO_DEVICE`: the USB cable pulled or the printer switched off mid-print) shall count as a printer error *printer not connected* (Appendix B): the copy goes to `ERROR`, not to a stall, and the booth stops the queue itself (CUPS does not, and its retry-job policy would resend the job once the cable is back, while the SELPHY may have finished the photo without it); only the operator's decision releases it (FR-6.4). It is not the query's *no answer* `libusb error -7` (FR-9.9). `[user]` v0.48 (acceptance A-3 print 18, F-A3-1: on the laptop the message was taken as *unknown* and the booth showed the stall text 13 s later) | approved |
| FR-9.8 | Must | From the printer status query, shall report only: *printing* (any `Feeding Paper` / `Printing …` state), *idle*, *error* (with text), *no answer*; layer names from the query shall not be used. A reported printer state or error counts whatever the query's exit code; *no answer* only when it reported neither. `[derived]` R14; exit code `[code]` v0.46: on the event laptop the query answered `Printer state: Idle`, `Media type: None` and exited 1 (acceptance A-1, F-A1-2) | approved |
| FR-9.12 | Must | Per held copy, shall report *printed* when *printing* was seen and *idle* followed, and *nothing printed* when *idle* followed without *printing*. `[derived]` R14 (split from FR-9.8 v0.36) | approved |
| FR-9.9 | Must | A query that hangs or fails (e.g. `libusb error -7`) shall be reported as *no answer*, never as a printer error. `[code]` R14 | approved |
| FR-9.13 | Must | A query running longer than {{T_query_hang}} shall be stopped, and the next one started per FR-9.7. `[code]` R14 (split from FR-9.9 v0.36) | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-9.1 | Simulated queue accepting / rejecting | acceptance / refusal reported | refusal reported as accepted | integration |
| FR-9.2 | Simulated backend stops queue with `Paper Feed (02)` | error with that text | generic error only | integration |
| FR-9.3 | One job each completed, cancelled, aborted | three distinct states | cancelled reported as completed | integration |
| FR-9.4 | Status read fails while processing | no error reported | `ERROR` | unit |
| FR-9.5 | Inject printer error | tracker sees it within T_cups_poll | later | integration |
| FR-9.6 | Queue stopped, job pending | job reported pending | job missing | integration |
| FR-9.10 | Simulated backend emits the P-1 job 119 message sequence | each message reaches the tracker with job ID within T_cups_poll | message lost; wrong job | integration |
| FR-9.14 | Simulated backend emits `Printing BLACK` (not in the list) | delivered as *unknown* with its text, logged; stage unchanged | message dropped; mapped to a stage | unit |
| FR-9.11 | Queue enabled, print running | no printer status query runs | query while the backend is attached | integration |
| FR-9.11 | Queue stopped, query running · operator decides | query stopped before `cupsenable` runs; none after it | query during or after `cupsenable` | integration |
| FR-9.15 | Simulated print running (FAST_RETURN=0) · restart booth-printd | first printer status query ≥ T_backend_gone after the restart's `cupsdisable`; none while the backend is attached | query while the killed backend is still attached | integration |
| FR-9.16 | Backend message `Failure to receive data from printer (libusb error -4: (12/12 from 0x82))` | printer error *not connected*; guest text "Drucker nicht verbunden", hint "USB-Kabel und Strom prüfen. Dann am Handy bestätigen, ob das Foto da ist." | *unknown*; stall; other text | unit |
| FR-9.16 | Simulated print at `LAYER_2` · cable pulled (backend emits libusb error -4) | `ERROR` "Drucker nicht verbunden" on booth and phone; queue stopped by the booth until the decision; no second job sent | stall text; `AWAIT_OPERATOR`; job resent by CUPS | integration |
| FR-9.7 | Queue stopped by an error | each query starts T_printer_poll ± 10 % after the previous one ended | gap outside 0.9–1.1 s; no query | integration |
| FR-9.8 | Simulated query: `Printing MAGENTA` | *printing* reported | layer name reported or shown | unit |
| FR-9.8 | The event laptop's query lines: `Printer state: Idle` / `Printing CYAN` / `Feeding Paper` + `Printer error: Paper Feed`, each with `Media type: None`, exit 1; and a query with no state line, exit 1 | *idle* / *printing* / *error* `Paper Feed`; *no answer* for the last; printing then Idle → "Foto ist da" (FR-6.15 (a)) | *no answer* for a reported state | unit |
| FR-9.12 | Simulated query: Feeding, Printing, Idle | *printed* reported | *nothing printed* | unit |
| FR-9.12 | Simulated query: Idle only (power cycle) | *nothing printed* | *printed* | unit |
| FR-9.9 | Simulated query hangs 17 s, then fails with `libusb error -7` | *no answer* for both | printer error shown | unit |
| FR-9.13 | Simulated query hangs 40 s | stopped T_query_hang after it started; next query T_printer_poll later | query left running; no new query | unit |

§10 (Unit Interface), §11 (ESP32 Sensor Unit) and §12 (Operator Panel) were removed in v0.16; see `fsd-esp32-v0.15.md`. FR-10.7 and FR-10.8 continue as FR-12b.17 and FR-12b.18.

## 12b. Operator Web UI (phone, main interface)

### 12b.1 Purpose

The operator's interface: a printer status page served by the booth laptop and opened on a phone on the booth Wi-Fi. Shows everything the booth knows about the current print in full and takes the operator's decisions. `[user]` When the phone or Wi-Fi is not available, the same page is opened on the booth laptop (FR-12b.20).

Access reuses upstream's admin login `[user]`: the operator opens the login page (`login/`), logs in with the admin login, and reaches upstream's menu (`login/menu.php`), where gallery, admin panel, slideshow etc. are already listed `[code]`. That menu gets a new **"Drucker"** button that opens the printer status page. `[user]` Upstream sessions last 48 h (`lib/boot.php`) `[code]`, so one login covers an event.

### 12b.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-12b.1 | Must | Shall be reachable from a phone browser on the booth Wi-Fi through the upstream login page, whose address is printed on a label inside the booth; no app installed. `[user]` | approved |
| FR-12b.2 | Must | Shall use the upstream admin login (`login/`, username/password or keypad PIN as configured, with upstream's login throttling); without a valid admin session the printer status page shall show nothing and accept no decision, and shall send the browser to the login page. `[user]` R11 | approved |
| FR-12b.13 | Must | The upstream menu after login (`login/menu.php`) shall show a "Drucker" button that opens the printer status page, under the same condition as the admin panel button. `[user]` | approved |
| FR-12b.14 | Must | A login on the phone shall stay valid for at least 24 h (upstream: 48 h, `lib/boot.php` `[code]`). `[user]` | approved |
| FR-12b.33 | Must | The printer status page shall not log the operator out by itself. (Upstream's menu page logs out after 60 s `[code]`; that stays on the menu only.) `[user]` (split from FR-12b.14 v0.36) | approved |
| FR-12b.15 | Should | The printer status page shall have a link back to the menu. `[user]` (approved in review v0.23) | approved |
| FR-12b.3 | Must | Shall show the current stage and copy k of N. `[user]` | approved |
| FR-12b.26 | Must | During a CUPS error, shall show the full CUPS error text with the Appendix B guest text and staff hint. `[user]` (split from FR-12b.3 v0.36) | approved |
| FR-12b.27 | Must | Shall show the last backend message. `[user]` (split from FR-12b.3 v0.36) | approved |
| FR-12b.28 | Must | Shall show the evidence of FR-5.14 with timestamps, including the printer status query results and *no answer* periods; consecutive equal query results shall be shown as one entry with the time of the first and the last. `[user]` (split from FR-12b.3 v0.36; grouping v0.44) | approved |
| FR-12b.29 | Must | Shall show whether the CUPS queue is stopped. `[user]` (split from FR-12b.3 v0.36) | approved |
| FR-12b.4 | Must | While a copy is in `ERROR` or `AWAIT_OPERATOR`, shall offer "Foto ist da" and "Foto fehlt" (for `0x0A` only "Behoben – nochmal drucken", FR-5.18). `[user]` | approved |
| FR-12b.25 | Must | A decision shall be sent only after a second confirmation step naming the copy ("Kopie 2 von 3: Foto ist da – bestätigen?"). `[user]` (split from FR-12b.4 v0.36) | approved |
| FR-12b.17 | Must | The booth shall accept an operator decision only while a copy is in `ERROR` or `AWAIT_OPERATOR`. `[derived]` (was FR-10.7) | approved |
| FR-12b.18 | Must | For each copy in `ERROR` or `AWAIT_OPERATOR`, only the first confirmed decision shall be applied, from whichever browser it came. `[derived]` R12 (was FR-10.8) | approved |
| FR-12b.34 | Must | A later decision for the same copy shall be ignored and logged. `[derived]` R12 (split from FR-12b.18 v0.36) | approved |
| FR-12b.35 | Must | Every open printer status page shall show the decision that was applied, within {{T_ui}}. `[derived]` R12 (split from FR-12b.18 v0.36) | approved |
| FR-12b.6 | Must | Shall update within {{T_ui}} of a state change without a manual reload. `[derived]` FR-12b.3, T_ui | approved |
| FR-12b.7 | Must | When the page loses its connection to the booth, it shall show "Keine Verbindung zur Booth" within {{T_ui}}. `[user]` (approved in review v0.23) | approved |
| FR-12b.30 | Must | While not connected, and until it is connected again and shows current data, the page shall offer no decisions. `[user]` (split from FR-12b.7 v0.36) | approved |
| FR-12b.9 | Must | All printer status page texts shall be German. `[user]` | approved |
| FR-12b.31 | Must | The page shall fit a 360 CSS px wide viewport without horizontal scrolling. `[user]` (split from FR-12b.9 v0.36) | approved |
| FR-12b.32 | Must | Every button, link and switch shall be at least 48×48 CSS px. `[user]` (split from FR-12b.9 v0.36) | approved |
| FR-12b.10 | Should | Shall list the print requests since the booth service last started: requested, printed and failed copies, and each operator decision; older requests are found in the logs (FR-14.2). `[user]` (boundary v0.33) | approved |
| FR-12b.11 | Must | The supply counter functions of §8 (counts and warnings FR-8.2, 8.4, 8.9; entry FR-8.3, 8.11; "Blatt verbraucht?" FR-8.10) shall be on the printer status page itself. `[user]` (v0.36: stated as one obligation, the functions are in §8) | approved |
| FR-12b.12 | Must | Shall not offer actions beyond those in this section; Quick Settings (§12c) adds those of FR-12c.18 (no cancelling jobs, no re-enabling the queue directly, FR-6.11). `[derived]` R3 | approved |
| FR-12b.20 | Must | The printer status page shall also be usable on the booth laptop itself, reached the same way as on the phone (admin login → menu → "Drucker"), with the same content, decisions and confirmation step; no hidden gesture. Besides it, standalone mode (§12d) offers a staff view for the printer problem at hand, opened by a visible button and a PIN (v0.99). `[user]` OD12 | approved |
| FR-12b.19 | Should | Shall show a warning when the startup check finds `FAST_RETURN=0` missing (NFR-13.4): "Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt". `[derived]` R2 | approved |
| FR-12b.43 | Must | While a queue release is possible (FR-6.18) the printer status page shall offer "Warteschlange freigeben" with the stopped-queue line (FR-12b.29); the release is sent only after a confirmation (as FR-12b.25). `[user]` 2026-11-28 | approved |
| FR-12b.21 | Must | The printer status page shall have a switch "Automatisch fortsetzen" (auto-resume, FR-6.15) on / off (manual resume), on by default. `[user]` OD13 | approved |
| FR-12b.36 | Must | The switch setting shall survive a booth restart. `[user]` OD13 (split from FR-12b.21 v0.36) | approved |
| FR-12b.37 | Must | A change of the switch shall apply from the next decision; when it is switched on, a copy already waiting shall be evaluated again. `[user]` OD13 (split from FR-12b.21 v0.36) | approved |
| FR-12b.38 | Must | Each change of the switch shall be logged with time and browser. `[user]` OD13 (split from FR-12b.21 v0.36) | approved |
| FR-12b.39 | Must | Every open printer status page shall show the current switch setting within {{T_ui}} of a change. `[user]` OD13 (split from FR-12b.21 v0.36) | approved |
| FR-12b.22 | Must | When the operator chooses "Foto fehlt" and the latest printer status query result is anything other than *Idle* with no printer error (error still active, *printing*, *no answer*, or no result yet), the printer status page shall show the power-cycle prompt (Appendix C) instead of the normal confirmation. `[user]` R18 | approved |
| FR-12b.23 | Must | After the power-cycle prompt (FR-12b.22), the booth shall apply "Foto fehlt" only when the operator confirms that the printer was switched off and on; closing the prompt leaves the copy in its state. `[user]` R18 | approved |
| FR-12b.24 | Must | A "Foto fehlt" applied through the power-cycle prompt shall be logged with the operator's power-cycle confirmation (FR-14.1). `[user]` R18 | approved |
| FR-12b.40 | Must | When the operator chooses "Foto fehlt", the latest printer status query result is *Idle* with no printer error, *printing* has not been seen since the copy's error, and the printer has not been unreachable (switched off) since, the printer status page shall show the wait prompt (Appendix C), which asks whether the photo really did not print and suggests waiting {{T_selfprint_wait}}, instead of the normal confirmation. `[user]` 2026-11-28, R18 (after a paper or ink fix the printer is *Idle* for up to ~16 s before it prints the held photo by itself, B-1; the simulator models this) | approved |
| FR-12b.41 | Must | The wait prompt shall offer "Abbrechen und warten", which closes it, sends nothing and leaves the copy in its state, and "Trotzdem senden", which applies "Foto fehlt" at once without a further confirmation step. `[user]` 2026-11-28 | approved |
| FR-12b.42 | Must | A "Foto fehlt" applied through the wait prompt shall be logged as sent through it (FR-14.1). `[derived]` FR-12b.24 | approved |
| FR-12b.44 | Must | The printer status page shall have a section "Einstellungen" holding the threshold entry (FR-8.18) and the switches of FR-8c.25 and FR-8c.26, opened and closed by a button "Einstellungen". In Quick Settings (§12c) the threshold entry shall be on the tab Drucker and the switches on the tab System. `[user]` 2026-12-15 (event 1), tabs `[user]` 2026-12-22, section back with the printer page `[user]` 2026-12-28 | approved |
| FR-12b.45 | Must | The section "Einstellungen" shall be closed whenever the printer status page is loaded; the section, the chosen tab of Quick Settings and an open entry shall stay as the operator left them while the page updates (FR-12b.6); the chosen tab stays after a reload. `[user]` 2026-12-15 (event 1), tabs `[user]` 2026-12-22 | approved |
| FR-12b.46 | Must | The printer status page shall follow the browser's colour setting: while the browser reports `prefers-color-scheme: dark` (the phone's or laptop's system setting) it shall use the dark palette of the table below, otherwise the light palette; its input fields, switches and buttons use the same palette. The page shall have no switch of its own for the palette. `[user]` 2026-12-15 (system setting, no toggle); palette `[user]` 2026-12-16 (neutral dark greys; upstream has no dark theme) | approved |
| FR-12b.47 | Must | A change of the colour setting while the page is open shall apply within {{T_ui}}, without reloading the page and without changing the tab or closing an open entry (FR-12b.45). `[derived]` FR-12b.46, FR-12b.45 | approved |
| FR-12b.48 | Must | In both palettes the same elements shall carry the same state colour: green for ok, amber for a warning, red for an error. `[derived]` FR-12b.46 | approved |
| NFR-12b.49 | Must | In both palettes every text on the page shall have a contrast ratio of at least **4.5 : 1** against the colour directly behind it (WCAG 2.1 AA, normal text). `[derived]` FR-12b.46; threshold WCAG AA `[user]` 2026-12-16 (with the light grey fixed: `#6b7280` measured 4.39 : 1 on the page background) | approved |

**Palettes (FR-12b.46).** Light = the page's colours before v0.75 (`assets/sass/booth-printer.scss`) with a darker grey for muted text; dark = the neutral greys the owner chose, with a lighter red and dark text on coloured fills so that NFR-12b.49 holds `[user]` 2026-12-16.

| Role | Light | Dark |
|---|---|---|
| page background | `#f3f4f6` | `#111827` |
| card | `#ffffff` | `#1f2937` |
| text | `#111827` | `#f3f4f6` |
| muted text | `#656d7a` (was `#6b7280`) | `#9ca3af` |
| lines, borders | `#d1d5db` | `#374151` |
| ok (green) | `#15803d` | `#22c55e` |
| warning (amber) | `#b45309` | `#f59e0b` |
| error (red) | `#b91c1c` | `#f87171` |
| text on a green, amber or red fill | `#ffffff` | `#111827` |
| warning box background | `#fffbeb` | `#422006` |
| error box background | `#fef2f2` | `#450a0a` |
| info box background | `#e0f2fe` | `#082f49` |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-12b.2 | Not logged in · open the printer status page directly | sent to login page | status or decisions shown | integration |
| FR-12b.2 | Not logged in · POST a decision to the booth | refused, logged | decision applied | integration |
| FR-12b.13 | Log in on the phone | menu shows "Drucker" next to gallery and admin panel; tapping it opens the printer status page | button missing; button shown without login (phone) | integration |
| FR-12b.14 | Logged in · simulated clock advanced 24 h, open the printer status page | page shown, still logged in | login page shown | integration |
| FR-12b.33 | Logged in, printer status page open for 30 min | still logged in, page still updating | logout; login page shown | integration |
| FR-12b.3 | Copy 2 of 3 in `LAYER_2` | "Magenta wird gedruckt (2/4)", "Kopie 2 von 3" | stage or count missing or stale | integration |
| FR-12b.26 | `ERROR` `Paper Feed (02)`, paper count 5 | raw "Paper Feed (02)", "Papiereinzug gestört" and its staff hint | raw text, guest text or hint missing | integration |
| FR-12b.27 | `LAYER_3` | "Printing CYAN" shown as last backend message | missing; an older message | integration |
| FR-12b.28 | `ERROR` · simulated query: printing, 17 s hang, Idle | each result with its time, the *no answer* period with start and end | entry or time missing | integration |
| FR-12b.28 | `ERROR` · the same query result many times in a row | one entry "hh:mm:ss–hh:mm:ss" with that result; no two neighbouring entries alike | one entry per query | integration |
| FR-12b.29 | `ERROR`, queue stopped; then queue re-enabled after a decision | "Druckwarteschlange angehalten", then gone | stopped queue not shown; shown after re-enable | integration |
| FR-12b.4 | `ERROR` `Paper Feed (02)` / `ERROR` after `0x0A` | "Foto ist da" and "Foto fehlt" / only "Behoben – nochmal drucken" | other decisions offered | integration |
| FR-12b.4 | `LAYER_2` · open page | no decisions offered | decisions offered | integration |
| FR-12b.25 | `ERROR` · tap "Foto ist da", no confirmation; then confirm | nothing sent on the tap; sent after confirming, naming the copy | decision sent on first tap | integration |
| FR-12b.17 | `LAYER_2` · POST "Foto ist da" | ignored, logged | `DONE` | unit |
| FR-12b.18 | `ERROR`, two phones · phone A "Foto ist da", phone B "Foto fehlt" 1 s later | `DONE`, job not resent | copy resent; duplicate photo | integration |
| FR-12b.34 | Same scenario | phone B's decision logged as ignored | B's decision applied or not logged | integration |
| FR-12b.35 | Same scenario, a third page open | phone B and the third page show "Bereits entschieden: Foto ist da" within T_ui | page shows the decision buttons still | integration |
| FR-12b.6 | Page open · inject layer message | new stage within T_ui, no reload | stale stage | integration |
| FR-12b.7 | Page open · cut the connection | "Keine Verbindung zur Booth" within T_ui | page silent; stale data shown as current | integration |
| FR-12b.30 | Page open, `ERROR` · cut the connection, restore it | decision buttons gone while cut; back only after fresh data arrived | decision sent from stale page | integration |
| FR-12b.12 | Any state | no cancel / enable buttons | queue re-enabled from the web UI | integration |
| FR-12b.20 | Booth browser, `ERROR`, Wi-Fi off · admin login on the laptop → menu → "Drucker" → "Foto ist da", confirm | decision applied; queue re-enabled; guest print screen continues afterwards | page needs the phone; decision refused | e2e |
| FR-12b.21 | Fresh install · open printer status page | switch shown, on | switch missing; off | integration |
| FR-12b.43 | Queue stopped, no request · tap "Warteschlange freigeben", then cancel; then confirm | nothing sent on the tap or the cancel; released after confirming, button gone | release on the first tap; button while a copy waits | integration |
| FR-12b.36 | Switch auto-resume off on the phone · restart booth | still off; next error waits for the operator | reset to on; automatic decision | integration |
| FR-12b.37 | Switch off, copy waiting in `ERROR` with clean *printed* evidence · switch on | copy decided "Foto ist da" automatically | copy left waiting | integration |
| FR-12b.38 | Switch off on phone A, on on phone B | two log entries with time and browser | change not logged; browser missing | integration |
| FR-12b.39 | Two pages open · switch off on one | other page shows off within T_ui | other page stale | integration |
| FR-12b.22 | `ERROR` `Paper Feed (02)`, simulated query: error still active · operator "Foto fehlt" | power-cycle prompt | normal confirmation shown; copy resent | integration |
| FR-12b.22 | `ERROR`, simulated query: *Idle*, no error · operator "Foto fehlt" | normal confirmation (Appendix C), copy resent once after it | power-cycle prompt shown | integration |
| FR-12b.23 | Power-cycle prompt shown · operator confirms "aus- und eingeschaltet" | "Foto fehlt" applied, copy resent once | copy resent before the confirmation; resent twice | integration |
| FR-12b.23 | Power-cycle prompt shown · operator closes it | copy stays in `ERROR`, nothing resent | copy resent; decision applied or logged | integration |
| FR-12b.24 | Prompt confirmed | log entry for the decision carries the power-cycle confirmation, time and browser | decision logged without it | unit |
| FR-12b.40 | `ERROR` `Paper Feed (02)`, paper refilled, simulated printer holds the photo for its self-print delay (query: error, then *Idle*) · operator "Foto fehlt" during the delay | wait prompt (Appendix C) | normal confirmation; copy resent | integration |
| FR-12b.40 | `ERROR` `Unknown Error (0c)`, auto-resume off · power cycle (query: unreachable, then *Idle*) · operator "Foto fehlt" | normal confirmation, no wait prompt | wait prompt; power-cycle prompt | integration |
| FR-12b.41 | Wait prompt shown · "Abbrechen und warten"; the printer then prints the held photo | nothing sent; copy stays in `ERROR`; evidence "Drucker hat gedruckt"; exactly one photo | copy resent; duplicate photo | integration |
| FR-12b.41 | Wait prompt shown · "Trotzdem senden" | "Foto fehlt" applied at once, copy resent once | another confirmation step; decision not applied | integration |
| FR-12b.42 | "Trotzdem senden" | log entry for the decision marks the wait prompt, with time and browser | decision logged without it | unit |
| FR-12b.44 | Printer page loaded · tap "Einstellungen"; tap it again | threshold entry and both switches hidden on load; shown after the first tap; hidden after the second | settings visible on load; button does not close them | e2e |
| FR-12b.44 | Panel open · tab Drucker; tab System | threshold entry on Drucker only; both switches on System only | either missing, on both, or behind a further button | e2e |
| FR-12b.45 | Settings open · a print runs (page updates for its stages); then reload | section still open after the print; closed after the reload | closed by an update; open after a reload | e2e |
| FR-12b.45 | Tab Drucker, threshold entry open with a typed value · a print runs (page updates for its stages); then reload | tab, entry and typed value unchanged after the print; tab Drucker after the reload | another tab; typed value lost by an update | e2e |
| FR-12b.46 | Browser colour setting dark (Playwright `colorScheme: 'dark'`) · open the printer status page with an `ERROR` copy, a supply warning and the settings section open; the same with `light` | dark: page background, card and text colours of the dark column, input fields dark; light: the light column | the light palette while dark is set; a palette switch on the page | e2e |
| FR-12b.47 | Page open, light, settings and threshold entry open with a typed value · colour setting changed to dark | dark palette within T_ui; no page load; settings section and entry still open with the typed value | a reload; entry or section closed; still light | e2e |
| FR-12b.48 | Each palette · states idle, supply warning, `ERROR` with decision buttons | the same elements green, amber and red in both palettes | a state colour missing, swapped or grey in one palette | e2e |
| NFR-12b.49 | Each palette · states idle, printing, `ERROR` with decisions and confirmation, queue stopped, supply warning, mail waiting with error, settings open with an invalid entry refused | every visible text element ≥ 4.5 : 1 against its effective background colour, computed in the browser | any text below 4.5 : 1 | e2e |
| FR-12b.9 | Settings section open, threshold entry open, an invalid entry refused | all text German (Appendix C) | English text | e2e |
| FR-12b.31 | 360×800 viewport · settings section open, threshold entry open | page width ≤ 360 px | horizontal scrolling | e2e |
| FR-12b.32 | 360×800 viewport · settings section open, threshold entry open | every button, input and switch ≥ 48×48 CSS px | a target under 48 px in either dimension | e2e |
| FR-12b.1 | Mobile browser (360×800 viewport) on the booth network, nothing installed · open `login/`, log in, menu → "Drucker" | printer status page shown | app, plugin or desktop browser needed | e2e |
| FR-12b.1 | Real booth, operator phone on the booth Wi-Fi · type the address from the label inside the booth | upstream login page loads | label missing or its address wrong | bench |
| FR-12b.9 | Every printer status page state (idle, printing, `ERROR` with decisions, confirmation, power-cycle prompt, "Blatt verbraucht?", counter entry) | all text German (Appendix C; raw CUPS message excepted) | English text | e2e |
| FR-12b.31 | 360×800 viewport · same states | page width ≤ 360 px | horizontal scrolling | e2e |
| FR-12b.32 | 360×800 viewport · same states | every button, link and switch ≥ 48×48 CSS px | a target under 48 px in either dimension | e2e |
| FR-12b.10 | Booth started · request 1 printed; request 2 with 2 copies, copy 1 `Paper Feed (02)` → "Foto fehlt" → resent → both `DONE` | list: request 1 1 requested / 1 printed; request 2 2 requested / 2 printed / 1 failed, decision "Foto fehlt" with time | request missing; failed copy counted as printed; decision missing | integration |
| FR-12b.10 | After that scenario · restart the booth service | list empty; both requests still in the logs | requests from before the restart listed; logs lost | integration |
| FR-12b.11 | Printer status page, idle · set paper 18 and prints 50, then correct paper to 17; then `ERROR` → "Foto fehlt" confirmed | page shows 17 / 50; "Blatt verbraucht?" shown on the same page | counts only settable outside this page; question missing | e2e |
| FR-12b.15 | Printer status page open · tap the menu link | `login/menu.php` opens, session still valid | no link; link logs out or opens the login page | integration |
| FR-12b.19 | `SetEnv FAST_RETURN 0` removed · start booth, open printer status page; then restore it, restart | warning text from Appendix C shown; after the restore no warning | warning missing; warning shown while the line is set | integration |

---

## 12c. Quick Settings (operator panel, phone)

### 12c.1 Purpose

Quick Settings is the one page with everything the operator needs at the event, the printer included; everything else is set up beforehand in the admin panel. `[user]` 2026-12-22 One operator, no helpers, so the admin login is enough; phone: iPhone, with an Android phone as spare. `[user]` 2026-12-22 

Guests often leave the result screen open and the next guest presses "new photo" there, so the booth may not see its start screen for hours `[user]` 2026-12-22. That is why a press for a new photo is a safe moment too (FR-12c.9).

Built in v0.98 in place of the printer page; since v0.103 it is a page of its own and the printer status page (§12b) is back at `/printer/` `[user]` 2026-12-28. "Operator panel" and "panel" in this document mean Quick Settings. This chapter changed FR-7.24, FR-12b.12, FR-12b.44 and FR-12b.45. Address `/quick-settings/`, menu entry "Quick Settings"; `#uebersicht`, `#drucker`, `#aufnahme`, `#teilen` and `#system` open a tab.

### 12c.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-12c.1 | Must | The operator panel shall be a page of its own, **Quick Settings**, with everything the operator needs during an event, including all functions of the printer status page (§12b), with the same access rule (FR-12b.2). `[user]` 2026-12-22, own page and name `[user]` 2026-12-28 | approved |
| FR-12c.2 | Must | The panel shall have five tabs in a bar at the bottom of the screen: Übersicht, Drucker, Aufnahme, Teilen, System; each function is on the tab the table below names. `[user]` 2026-12-22 | approved |
| FR-12c.3 | Must | A status header shall stay visible on every tab, with: the overall state (green „Alles in Ordnung“, else the most urgent problem in amber or red), what the booth shows now (FR-12c.4), printer, paper and ink counts, power, internet, laptop mode and uptime. `[user]` 2026-12-22 | approved |
| FR-12c.4 | Must | The panel shall name the kiosk's current screen within {{T_ui}} of a change: start screen, screensaver, countdown, photo being taken, photo being processed, result, QR code, mail dialog, gallery, print screen with its stage (FR-12b.3), pause screen, error. `[user]` 2026-12-22 | approved |
| FR-12c.5 | Must | When the kiosk has not reported for {{T_kiosk_gone}}, the panel shall show „Booth-Bildschirm antwortet nicht“ in red instead of its last screen. `[derived]` FR-12c.4 | approved |
| FR-12c.6 | Must | While a copy needs a decision, the decision card (FR-12b.4, FR-12b.25) shall be shown above the content of every tab. `[derived]` FR-12b.4 | approved |
| FR-12c.7 | Must | While no print runs, the panel shall show „Drucker aus oder nicht verbunden“ within {{T_presence}} of the printer leaving the USB bus, without sending the printer a query. `[user]` 2026-12-22 | approved |
| FR-12c.8 | Must | The panel shall offer the settings of the table below, each showing the value in effect. `[user]` 2026-12-22 | approved |
| FR-12c.9 | Must | A changed setting not marked *at once* shall be held by the booth and take effect only at a **safe moment**: the idle start screen, or a guest's press that starts a new photo or collage (screen, key or buzzer) from the start or result screen. Until then server and kiosk both use the old value. `[user]` 2026-12-22 | approved |
| FR-12c.10 | Must | When held changes take effect at a press, the kiosk shall load them and start the pressed photo or collage by itself, its countdown beginning within {{T_apply}} of the press, without a second press. `[user]` 2026-12-22 | approved |
| FR-12c.11 | Must | A held change shall never take effect during a countdown, a photo or its processing, between the shots of a collage, in an open mail dialog, QR window or gallery, or during the guest print screen. `[user]` 2026-12-22 | approved |
| FR-12c.12 | Must | Each changed setting shall show „Wartet auf nächstes Foto“ while held, then „Aktiv seit hh:mm“. `[user]` 2026-12-22 | approved |
| FR-12c.13 | Must | „Drucken erlauben“ off and „E-Mail aktivieren“ off shall refuse new requests from every page (result screen and gallery) at once and remove the kiosk's buttons within {{T_ui}}; a print or mail already accepted is finished. `[user]` 2026-12-22 | approved |
| FR-12c.14 | Must | While the kiosk does not answer (FR-12c.5), the panel shall offer to apply held changes anyway, after a confirmation. `[derived]` FR-12c.9 | approved |
| FR-12c.15 | Must | A change that leaves guests no way to start a photo (photo and collage both off; or the trigger buttons hidden) shall be sent only after a confirmation naming that effect. `[derived]` FR-12c.8 | approved |
| FR-12c.16 | Must | „Booth pausieren“ shall show the guests „Gleich geht's weiter“ from the next safe moment (FR-12c.9) and refuse new photos until „Weiter“; the pause survives a restart. `[user]` 2026-12-22 | approved |
| FR-12c.17 | Must | Switching to event mode (§16b) shall store the settings of FR-12c.8 as the event start; „Zurück auf Event-Start“ shall restore all of them after a confirmation, under FR-12c.9. `[user]` 2026-12-22 | approved |
| FR-12c.18 | Must | The panel shall offer, each after a confirmation: reload the booth page, restart the print service, restart the laptop, shut down the laptop. `[user]` 2026-12-22 | approved |
| FR-12c.19 | Must | The actions of FR-12c.18 shall be refused with a reason while a copy is being sent or printed; they are allowed while a copy waits for a decision. `[user]` 2026-12-22 | approved |
| FR-12c.20 | Must | „Event-Check“ shall list, each green or red with its reason: camera, printer, paper and ink, internet, mail account, uploads switched on, free disk space, power. A test photo and a test print run only when chosen; the test photo is deleted afterwards. `[user]` 2026-12-22 | approved |
| FR-12c.21 | Must | The panel shall warn when: paper or ink is low (FR-8.2), free disk space is below 10 GB, the internet is unreachable, an upload or mail has waited longer than {{T_stuck}}, the camera is not connected, or the laptop runs on battery. `[user]` 2026-12-22 | approved |
| NFR-12c.22 | Must | The panel and its API answers shall contain no guest photo, no mail address of a guest and no password. `[user]` 2026-12-22 | approved |
| FR-12c.23 | Must | While the connection is lost (FR-12b.7), every switch, entry and action of the panel shall be disabled. `[user]` 2026-12-22 | approved |
| FR-12c.24 | Must | Every change and action on the panel shall be logged with time, old and new value, and browser; the System tab shows those since the event start. `[user]` 2026-12-22 | approved |
| FR-12c.25 | Should | The booth shall send a push message through a notification server on the laptop, readable by an Android phone on the booth Wi-Fi without internet, and by an iPhone while laptop and phone have internet. `[user]` 2026-12-22 | approved |
| FR-12c.26 | Must | Push messages and the alarm sound shall be sent for: printer error or copy waiting for a decision, paper or ink low or empty, power cut in event mode, kiosk not answering, camera missing; once per problem. A problem that comes back within {{T_alarm_forget}} is the same one; camera and power count after {{T_alarm_persist}}; kiosk and camera not during the first {{T_alarm_boot}} after the laptop's start. `[user]` 2026-12-22, times approved `[user]` 2026-12-22 | approved |
| FR-12c.27 | Must | A push message shall contain no guest data, and nothing readable about the problem shall leave the booth network. `[derived]` NFR-12c.22 | approved |
| FR-12c.28 | Must | The laptop shall play an alarm sound for the problems of FR-12c.26, switched on or off on the panel. `[user]` 2026-12-22 | approved |
| FR-12c.29 | Must | The upstream menu after login shall show a "Quick Settings" button that opens Quick Settings, next to "Drucker", which opens the printer status page (FR-12b.13), both under the same condition. `[user]` 2026-12-28 | approved |
| FR-12c.30 | Must | A printer function shall work the same on the printer status page and in Quick Settings; a decision, count or switch changed on one shall show on the other within {{T_ui}}. `[derived]` FR-12c.1, FR-12b.35; `[user]` 2026-12-28 | approved |

**Tabs (FR-12c.2, FR-12c.8).**

| Tab | Content | Settings (upstream label) |
|---|---|---|
| Übersicht | section „Booth“: pause and standalone mode; today's photos and prints, time of the last photo, Event-Check, latest events | Standalone-Modus *(at once)* (§12d) |
| Drucker | §12b's printer functions: counters, queue, evidence, request list, auto-resume, low threshold | Drucken erlauben *(at once)* · Drucken von Ergebnisseite erlauben (`print.from_result`) · Drucken von Galerie erlauben (`print.from_gallery`) · Kopien höchstens (`print.max_multi`) |
| Aufnahme | none | Fotoaufnahme erlauben (`picture.enabled`) · Foto-Collage erlauben (`collage.enabled`) · Bild mit Rahmen aufnehmen (`picture.take_frame`) · Countdown Timer (`picture.cntdwn_time`) · Auslöse-Taste(n) verstecken (`button.force_buzzer`) · Bildschirmschoner aktiv (`screensaver.enabled`) · Ergebnisseite schließen nach (`picture.time_to_live`) |
| Teilen | waiting uploads and mails | QR-Codes aktivieren (`qr.enabled`) · E-Mail aktivieren (`mail.enabled`, off *at once*) · Original-Foto zusätzlich anhängen (`mail.attach_original`) · FTP Upload einschalten (`ftp.enabled`) · WebDAV Upload einschalten (`webdav.enabled`) · USB-Sync aktivieren (`synctodrive.enabled`) |
| System | power, internet, disk, camera, alarms (the mail switches of §8c), Zurück auf Event-Start, action log | Alarmton am Laptop *(at once)* · Push-Nachrichten *(at once)* (FR-12c.26) · Actions: Booth-Seite neu laden · Druckdienst neu starten · Neustart · Herunterfahren |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-12c.1, FR-12c.2 | Logged in, 360×800 viewport · open each tab | five tabs; every function on the tab the table names; every §12b contract still holds | a function missing or on two tabs; horizontal scrolling | e2e |
| FR-12c.3 | Panel open on each tab, content scrolled to its end · printer error, then none | header visible with all its values; red with the error's text, then green | header scrolled away; green during an error | e2e |
| FR-12c.4 | Panel open · on the kiosk: photo, result, QR window, mail dialog, gallery, print, start screen | each named within T_ui | a wrong or stale screen | integration |
| FR-12c.5 | Panel open · close the kiosk page; open it again | message after T_kiosk_gone; gone once it reports | the last screen shown as current | integration |
| FR-12c.6 | `ERROR` · open each tab | decision card at the top of each | card on one tab only | e2e |
| FR-12c.7 | Idle · simulated printer leaves the USB bus; comes back | message within T_presence; gone after it | a printer query sent; no message until the next print | integration |
| FR-12c.8 | Panel open · change each setting, start screen idle | value stored and in effect on the kiosk; shown on a second panel | a setting without effect | integration |
| FR-12c.9, FR-12c.10 | Result screen left open · change the countdown from 5 s to 8 s; press „new photo“ once (screen; again with the buzzer key) | one press: countdown of 8 s begins within T_apply, one photo taken | countdown of 5 s; second press needed; two photos | integration |
| FR-12c.10 | Same, with „new collage“ | the collage starts by itself with the new value | a single photo; the start screen | integration |
| FR-12c.11 | Change a setting during: countdown, processing, collage after shot 1, mail dialog with typed text, QR window, gallery, print screen | nothing reloads; server and kiosk keep the old value; applied at the next safe moment | typed text lost; collage broken; mixed values | integration |
| FR-12c.12 | Result screen open · change a setting; press „new photo“ | „Wartet auf nächstes Foto“, then „Aktiv seit“ with the time | „Aktiv“ before it is in effect | integration |
| FR-12c.13 | Result screen open, a print running · „Drucken erlauben“ off; the same for mail | buttons gone within T_ui; an old page's request refused; the running print finishes | a new print accepted; the running one stopped | integration |
| FR-12c.14 | Kiosk page closed, change held · tap „Trotzdem anwenden“, cancel; then confirm | nothing on cancel; in effect after confirming | applied without confirmation | integration |
| FR-12c.15 | Collage off · switch photo off, cancel; hide the trigger buttons, confirm | confirmation naming the effect; unchanged after cancel | change sent on the tap | integration |
| FR-12c.16 | Result screen open · „Booth pausieren“; press „new photo“; restart the booth; „Weiter“ | result stays; then the pause screen, no photo; still paused; start screen after „Weiter“ | a photo while paused; the result view cut off | integration |
| FR-12c.17 | Event start stored · change three settings on the panel; „Zurück auf Event-Start“, confirm | all three back at the next safe moment | another setting changed | integration |
| FR-12c.18 | Idle · each action, cancel; then confirm (reboot and shutdown as recording stubs) | nothing on cancel; exactly that action once after confirming | action on the first tap | integration |
| FR-12c.18 | Laptop · restart and shut down from the phone | laptop restarts into the kiosk; shuts down | a password prompt | bench |
| FR-12c.19 | `LAYER_2` · each action; then `ERROR` · restart the print service | refused with the reason; allowed in `ERROR`, the copy still waits afterwards | a print cut off; the copy lost or printed twice | integration |
| FR-12c.20 | Everything fine; then camera gone and printer off · Event-Check, with and without test photo and test print | all green; then both red with reasons; test photo gone from gallery and disk | a missing device shown green; a print not asked for | integration |
| FR-12c.21 | Cause each condition, then remove it | warning in the header; gone afterwards | a silent condition | integration |
| NFR-12c.22 | Photos and guest mails exist · read every panel page and API answer | no photo, guest address or password | any of them | integration |
| FR-12c.23 | Panel open · cut the connection; restore it | all controls disabled within T_ui; enabled after fresh data | a change sent from a stale page | integration |
| FR-12c.24 | Change a setting, pause, restart the print service | three log entries with time, values and browser; shown on the System tab | one missing | integration |
| FR-12c.25 | Android phone locked, on the booth Wi-Fi, router without internet · printer error; iPhone locked, with internet · printer error | message on each within 1 min | message only after unlocking | bench |
| FR-12c.26 | Cause each problem and leave it longer than T_alarm_forget; push and sound off · another problem | one message and one alarm per problem; none while off | none; repeats for the same problem | integration |
| FR-12c.27 | Push on, outgoing traffic recorded · printer error during a guest's print | outside: only a message ID and hashed topic; no guest data in the message | the problem's text outside the network | integration |
| FR-12c.28 | Sound on · printer error; sound off · printer error | audible at the booth; silent | sound while off | bench |
| FR-12c.29 | Phone, menu open · tap "Drucker"; back, tap "Quick Settings" | printer status page at `/printer/` without tabs; Quick Settings at `/quick-settings/` with its five tabs | both open the same page; one missing | e2e |
| FR-12c.30 | Printer page and Quick Settings (tab Drucker) open, `ERROR` · change a count on one, a switch on the other; decide on the printer page | each change on both within T_ui; the decision card gone from both, one decision logged | a stale value; a second decision accepted | e2e |

---

## 12d. Standalone Mode

### 12d.1 Purpose

Standalone mode lets staff resolve a printer problem (paper or ink empty, and the like) at the booth screen with a number PIN, without a phone. `[user]` 2026-12-22 It is built after the operator panel. `[user]` 2026-12-22

Built in v0.99; this chapter changed FR-12b.20 and OD12: the staff view exists while standalone mode is on, opened by a visible button.

### 12d.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-12d.1 | Must | A switch „Standalone-Modus“ on the panel's Übersicht tab, in the section „Booth“, shall let printer problems be resolved on the booth screen without a phone; off by default, kept across restarts. `[user]` 2026-12-22 | approved |
| FR-12d.2 | Must | While standalone mode is on and a copy waits for a decision or the queue is stopped, the guest print screen shall show a „Personal“ button that opens a number pad. A stopped queue that no copy waits on shows no print screen (FR-6.18); the button is then on the idle start screen, and the staff view offers „Warteschlange freigeben“ (FR-12b.43) (v0.99). `[user]` 2026-12-22 | approved |
| FR-12d.3 | Must | The standalone PIN shall have 6 digits, be set in the admin panel, be stored only as a hash and appear on no page; standalone mode cannot be switched on without it. `[derived]` FR-12d.2, NFR-15.12 | approved |
| FR-12d.4 | Must | The PIN shall open only the problem at hand: its cause and staff hint, „Papier nachgefüllt“ / „Farbkassette gewechselt“, and the decisions of FR-12b.4 with the prompts of FR-12b.22 and FR-12b.40; it gives no access to the panel, the admin panel or any setting. `[derived]` FR-12d.2 | approved |
| FR-12d.5 | Must | After the decision, printing shall continue as after the same decision on the phone (§5.4), and the booth shall return to the guest screens by itself. `[user]` 2026-12-22 | approved |
| FR-12d.6 | Must | After 5 wrong PINs in a row the number pad shall refuse every entry for {{T_pin_lock}}, also after a page reload. `[derived]` FR-12d.3 | approved |
| FR-12d.7 | Must | The number pad and the staff view shall close after {{T_staff_idle}} without input, leaving the problem as it is. `[derived]` guests at the screen | approved |
| FR-12d.8 | Must | The phone panel shall keep working in standalone mode; the first decision wins (FR-12b.18). `[derived]` FR-12b.18 | approved |
| FR-12d.9 | Must | PIN entries (right or wrong, never the digits) and standalone decisions shall be logged with the time and the source „Booth-Bildschirm“. `[derived]` FR-14.1 | approved |
| FR-12d.10 | Must | The „Personal“ button, the number pad and the staff view shall use the theme colours set in the admin panel, as the booth's dialogs do. `[user]` 2026-12-22 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-12d.1, FR-12d.2 | Standalone off, then on, then restart · empty tray | no „Personal“ button; button and number pad; still on after the restart | the button while off; the button without a problem | integration |
| FR-12d.3 | No PIN set · switch on; PIN set · read every page, API answer and the config file | refused with the reason; only a hash, only in the config file; an entry that is not 6 digits is refused in the admin panel | the PIN or its hash on a page | integration |
| FR-12d.4 | PIN entered · look at the staff view; open the panel and admin pages in the same browser | only the problem's functions; login page | a session with more rights | integration |
| FR-12d.5 | Phone off, empty tray · PIN, „Papier nachgefüllt“, „Foto ist da“; again with „Foto fehlt“ | count set; exactly one photo each; result or start screen afterwards | a second photo; a phone needed | e2e |
| FR-12d.6 | Problem open · 5 wrong PINs, reload, right PIN; after T_pin_lock the right PIN | refused with the waiting time; then accepted | the lock lifted by the reload | integration |
| FR-12d.7 | Number pad open; staff view open · no input | each closed after T_staff_idle, problem unchanged | a decision; the staff view left open | integration |
| FR-12d.8 | Staff view and phone open · decide on both | the first applied, both show it | both applied | integration |
| FR-12d.9 | One wrong PIN, the right one, a decision | three log entries with source | digits in the log | integration |
| FR-12d.10 | Another primary and secondary colour set in the admin panel · open number pad and staff view | „Personal“ and the action buttons in the primary, „Abbrechen“ and „Schließen“ in the secondary colour, their text in the button text colour | fixed colours of their own | integration |

---

# Part C — Foundation (L0)

## 13. CUPS + Gutenprint, USB host link

Configured, not owned: the `selphy` queue (photobooth-setup `native/setup-printer.sh`), the Gutenprint `canon-cp1300` backend, USB enumeration of the printer. Tested transitively through §9.

| ID | Pri | Requirement | Status |
|---|---|---|---|
| NFR-13.1 | Must | The queue options set by Docker (`cups/entrypoint.sh`) and by the native install (`setup-printer.sh`) shall be identical. `[code]` | approved |
| NFR-13.2 | Must | The Gutenprint backend shall run with `FAST_RETURN=0` (`SetEnv FAST_RETURN 0` in `cups-files.conf`, §4.3), so it stays attached for the whole print and reports stages and errors during it. `[derived]` R2 | approved (B-Q1: 4 clean prints, §17.3.2; R7) |
| NFR-13.3 | Must | Printing and the print screen shall keep working when the booth router or its Wi-Fi is down; only the operator web UI on the phone is lost (fallback: FR-12b.20). `[derived]` R10 | approved |
| NFR-13.5 | Must | The print stack shall run on exactly these Debian 12 packages, in the Docker stack and on the event laptop alike, held against upgrades and installable again at any time from a fixed snapshot.debian.org timestamp: CUPS `2.4.2-3+deb12u9` (all binaries of the `cups` source, incl. the CUPS client in the Photobooth container), cups-filters `1.28.17-3+deb12u2`, Gutenprint `5.3.4.20220624T01008808d602-1`. A different version is an FSD change and needs the full test suite. `[user]` 2026-11-29: exactly the CUPS, cups-filters and Gutenprint the event laptop printed about 120 photos with; `deb12u10` (2026-11-29, security fixes) is not taken: it never printed on the real printer, and it segfaults on `Require user @OWNER` for unauthenticated network clients, which the Docker `cupsd.conf` therefore omits (Method → booth, CUPS behaviour). Its holes stay open; NFR-15.7 keeps CUPS off the network | approved |
| NFR-13.4 | Should | At startup the booth shall check that `cups-files.conf` sets `FAST_RETURN 0` and log a warning otherwise (FR-12b.19). `[derived]` R2. Read on the laptop through the fixed command line of NFR-15.4; in Docker, where CUPS runs in its own container, from the copy its entrypoint leaves on a volume shared read-only with the photobooth container (v0.44) | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| NFR-13.2 | Booth after a photobooth-setup run · read `/etc/cups/cups-files.conf`; during a simulated print read the backend process's environment | `SetEnv FAST_RETURN 0` present (not only in `cupsd.conf`); backend runs with `FAST_RETURN=0` | line missing or only in `cupsd.conf`; backend without it | integration |
| NFR-13.2 | Real SELPHY · one print | backend attached until `Print complete`; CUPS *completed* 1–3 s after the eject (Appendix A `T_cups_completed`) | job *completed* before `Printing LAMINATE` | bench |
| NFR-13.3 | Print running · switch the router off | print completes, print screen shows every stage | print or tracker stops | bench |
| NFR-13.4 | `SetEnv` line removed · start booth | warning logged and shown on the phone | silent start | integration |
| NFR-13.5 | Test stack built from scratch · read the package versions in the cups container (`install-print-stack.sh --verify`) and the CUPS client version in the Photobooth container | exactly the NFR-13.5 versions in both; every pinned package on hold | another version of any of them; a version taken from whatever Debian serves at build time | integration |
| NFR-13.5 | Event laptop after a photobooth-setup run · `install-booth.sh --check`; `apt-mark showhold` | the version check `ok`; the packages on hold | an `apt upgrade` able to replace them | bench |
| NFR-13.1 | CI, photobooth-setup via the read-only token (R13) · set up the queue with `cups/entrypoint.sh` in its container and with `native/setup-printer.sh` on the runner; dump `lpoptions -p selphy -l` and the queue's `lpstat -l -p selphy` options from each | identical option sets and values | an option set by one script only, or with a different value | integration |

---

# Part D — Cross-cutting

## 14. Logging

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-14.1 | Must | Every stage change, backend message, error, printer status query result and operator decision shall be logged with timestamp, job ID, copy k of N and source (CUPS/backend/printer query/operator/timeout); ignored decisions (FR-12b.17, FR-12b.34) included. A printer status query result is logged with the query's own output lines and its exit code. `[derived]` FR-14.2, FR-5.14; query lines and exit code `[derived]` v0.46 (acceptance A-1: only the last line was logged, which hid F-A1-2) | approved |
| FR-14.2 | Should | Logs shall let staff reconstruct after an event how many copies were requested, printed, and failed. `[derived]` event findings | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-14.1 | 2 copies · copy 1 `Paper Feed (02)`, printer query results, "Foto fehlt" from phone A, a second decision from phone B 1 s later, copy 2 printed | one entry per stage change, backend message, error, query result and decision, each with timestamp, job ID, copy k/N and source; phone B's decision logged as ignored | an event without an entry; an entry missing a field; wrong source; ignored decision not logged | integration |
| FR-14.2 | That scenario plus one clean single print, then restart the booth · count from the log files alone | 3 copies requested, 3 printed, 1 failed | counts differ from what happened; anything besides the logs needed | integration |

## 15. Security

Threat model: physical booth at a private event; the operator web UI on the booth Wi-Fi, which only the laptop and the operator phone join `[user]`; a root-run printer status query on the laptop. No port forwarding to the laptop; the booth Wi-Fi is joined by staff devices only. `[user]` 2026-12-18 What stays reachable without either (review 2026-12-18): Bluetooth and Wi-Fi radios, from anyone near the booth; the outbound connections over the booth router (photo upload, mail, software updates); the booth router itself, which faces the internet; and the touchscreen, from guests. The kiosk browser shows only the booth's own pages. `[derived]` Accepted risk: someone with physical access can operate the printer and the laptop. `[user]` Accepted risk: the web login shown under the QR code (§8g) is stored as plain text in the Photobooth configuration and shown to every guest. It is a login for guests, not a secret from them. `[user]` 2026-12-16

| ID | Pri | Requirement | Status |
|---|---|---|---|
| NFR-15.1 | Must | The booth Wi-Fi shall use WPA2 or WPA3. `[user]` (narrowed v0.33; who may know the password is an operating rule in the user manual) | approved |
| NFR-15.5 | Must | The booth Wi-Fi password shall appear on no guest-visible screen, QR code, gallery page or label. `[user]` (split from NFR-15.1 v0.36) | approved |
| NFR-15.2 | Must | The operator web UI shall require the upstream admin login (FR-12b.2), also from the booth Wi-Fi. A localhost exception for the booth laptop itself (`protect.localhost_admin` off) is allowed, as for the admin panel. `[derived]` R11 | approved |
| NFR-15.6 | Must | At events, `login.enabled` and admin protection (`protect.admin`) shall be on. `[derived]` R11 (split from NFR-15.2 v0.36) | approved |
| NFR-15.3 | Must | The operator web UI shall not be reachable from the internet (no port forwarding, not exposed through the public photo/QR host). `[derived]` | approved |
| NFR-15.7 | Must | On the laptop, CUPS shall be reachable only from the laptop itself: no CUPS web interface or administration from the network, no remote access, no printer sharing. Staff manage the queue on the printer page (§12b). `[user]` 2026-11-29 (the fixed print stack of NFR-13.5 gets no later security updates; with CUPS closed, only a program on the laptop could reach its known holes) | approved |
| NFR-15.8 | Must | On the laptop, the web server shall not hand out the Photobooth configuration or copies of it, the source, library and template folders upstream marks private (`bin`, `config`, `lib`, `src`, `tools`, `template`, `resources/template`, `vendor` except `vendor/Seriously`, which the chroma page loads), the git checkout, hidden files, backup copies (`*.bak*`, `*.orig`, `*~`), the booth's state folders (`data/booth-print`; `data/booth-upload`, the upload queue with its photo copies and per-photo state, FR-8g.9), upstream's log folder (`var`: its logs hold guest mail addresses) or any folder listing. Configuration backups are kept outside the web folder, readable by root only. Pages keep loading their own files (`assets`, `resources`, `node_modules`, `vendor/Seriously`, `private`, photos, thumbnails, QR codes). The rules hold whether or not the web server reads `.htaccess` files. `[derived]` v0.46 (acceptance A-1: Debian's Apache ignores upstream's `.htaccess` files; config backups with the FTP password and the admin login hash were readable from the booth Wi-Fi); `var` added v0.65 `[user]` 2026-12-15 (found on the laptop: `/var/log/main.log` served, with guest mail addresses); `data/booth-upload` added v0.81 `[user]` 2026-12-17 (found before deploying §8g.4: the queue's files were served) | approved |
| NFR-15.4 | Must | The web server user shall have passwordless root rights only for the fixed command lines the print stack needs (the printer status query, `cupsenable selphy`, `cupsdisable selphy`, `cancel -a selphy`, `cat /etc/cups/cups-files.conf`), with no arguments taken from the web side, all listed in one dedicated sudoers drop-in file (`NOPASSWD`) that photobooth-setup provides and the owner installs by hand (no script writes sudoers). Besides it, only upstream Photobooth's own fixed lines from its installer's drop-ins may exist: `/sbin/shutdown -h now`, `/sbin/shutdown -r now` (the admin panel's shut down / restart buttons) and `systemctl start|stop go2rtc.service` (the live preview); no other root rights. `[user]` R14; queue lines 2026-11-28; `cancel -a selphy` v0.44 `[derived]` FR-6.18 (cancelling another user's job is an admin operation); `cat /etc/cups/cups-files.conf` v0.44 `[derived]` NFR-13.4 (the file is root:lp 0640); installed by hand `[user]` 2026-11-29 ; upstream lines kept `[user]` v0.48 (acceptance A-3, T-15-f) | approved |
| NFR-15.9 | Must | At events, Bluetooth on the laptop shall be off: the `bluetooth` service disabled and not running, and every Bluetooth adapter blocked (`rfkill`). `[derived]` 2026-12-18 (reachable by anyone near the booth without a network; a kernel Bluetooth crash froze the laptop at the 2026-11-22 event, photobooth-setup `event-2026-11-22-findings.md`) | approved |
| NFR-15.11 | Must | Before each event, the booth router shall run the newest firmware its maker offers for it. `[derived]` 2026-12-18 (the only device of the booth facing the internet) | approved |
| NFR-15.12 | Must | The configuration the booth sends to pages (`api/settings.php`) shall not contain `mail.password`, `ftp.password`, `login.password`, `login.pin` or `login.rental_pin` (nor `webdav.password` and `mail.admin_password`, `[derived]` v0.82: the booth's own secrets, already kept from pages by NFR-8f.11 and NFR-8c.34; nor `mail.backup_password`, v0.94, NFR-8e.16), for any caller, logged in or not; pages that need these values (the admin panel's form) get them from the server, never from that configuration. `qr.login_password` (§8g) is sent, because guests are shown it. `[derived]` 2026-12-18 (today the whole configuration is sent to every page, readable by anyone who can load one)  Approved on the condition that it is tested thoroughly on the event laptop before an event (bench row below, acceptance §17.4 item 15). `[user]` 2026-12-18 | approved |
| NFR-15.13 | Must | At events, photo uploads from the laptop shall use SFTP (`ftp.type` `sftp`). `[derived]` 2026-12-18 (uploads leave over LTE; plain FTP sends its password readable; photobooth-setup `native-setup-plan.md` already plans SFTP. Mail needs no rule: upstream offers only `ssl` and `tls` for `mail.secure`) | approved |
| NFR-15.14 | Must | Every connection the booth opens to a WebDAV server (photo upload or any later WebDAV use) shall be HTTPS. The booth shall send no request to a WebDAV server over plain HTTP, also not after a redirect from HTTPS to HTTP. A connection refused for this sends nothing (no login, no photo); the upload of that photo fails, a WARNING naming the cause goes to the log, and taking photos, the result, the QR code and printing go on. `[user]` 2026-12-18 (very important); applies to the WebDAV upload of §8f, its connection test (FR-8f.6) and every later WebDAV use. A refused QR upload ends the QR as a failed upload does (FR-8g.14) | approved |
| NFR-15.15 | Must | For every WebDAV connection the booth shall check the server's certificate against the laptop's trusted certificate authorities and the host name of the address. A self-signed, expired, not yet valid or other-host certificate shall end the connection before any login or photo is sent, with the failure behaviour of NFR-15.14. No setting shall turn this check off. `[user]` 2026-12-18 | approved |
| NFR-15.16 | Must | The admin panel shall not save a WebDAV address that does not start with `https://` and shall show "WebDAV-Adresse muss mit https:// beginnen" (Appendix C). Another address in the configuration file (edited by hand or from an older version) is still refused at connect (NFR-15.14). `[user]` 2026-12-18 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| NFR-15.1 | Real booth router · scan the booth Wi-Fi from a phone and read the router's security setting | WPA2 or WPA3 | open, WEP or WPA1 | bench |
| NFR-15.5 | Real booth · walk every guest page (start, result, gallery, QR) and decode every QR code shown; check the booth labels | booth Wi-Fi password found nowhere; no `WIFI:` QR for the booth network | password shown, encoded or printed for guests | bench |
| NFR-15.6 | Booth configured for an event · read the config | `login.enabled` and `protect.admin` both on | either off | integration |
| NFR-15.2 | Second host on the booth network (not localhost), no session · open the printer status page and POST a decision | login page; decision refused | status shown; decision applied | integration |
| NFR-15.3 | Real booth at the event site · from a device off the booth network (mobile data), request the printer status page and decision endpoint via the public photo/QR host and the router's WAN address | no response or 404; no printer data | page or decision endpoint reachable | bench |
| NFR-15.7 | Laptop after `setup-printer.sh` · `cupsctl`; from the operator phone on the booth Wi-Fi open `http://<laptop>:631/` | `_remote_admin=0`, `_remote_any=0`, `_share_printers=0` (also checked by `install-booth.sh --check`); 631 refused or forbidden from the phone | any of them 1; CUPS pages load on the phone | bench |
| NFR-15.8 | Test stack with photobooth-setup's web server rules · request config, source, `.git`, hidden files, `data/booth-print/state.json`, `var/log/main.log`, folder URLs; take a photo, request its `data/booth-upload` state file and the queue counter; then the start page and files pages load | 403 or 404 for every private path (incl. `vendor/autoload.php`); 403 for the existing upload queue files; 200 for the start page, `node_modules`, `vendor/Seriously`, the state API | a private path served; a page file blocked | integration |
| NFR-15.8 | Laptop after `install-booth.sh` · `install-booth.sh --check`; from the phone on the booth Wi-Fi request `/config/`, a config backup name, `/.git/HEAD`, `/data/`, `/var/log/main.log`, `/data/booth-upload/seq` | check `ok`; 403/404 from the phone; no `*.bak*` in `config/`; backups only in `/var/backups/photobooth-config` (0700) | any of them served; a backup in the web folder | bench |
| NFR-15.4 | Booth after a photobooth-setup run · `sudo -l -U <web server user>`; list `/etc/sudoers.d/` | only the fixed print-stack command lines, `NOPASSWD`, all from the one drop-in file, plus upstream's shutdown/restart and go2rtc start/stop lines | any other root command; wildcards or arguments; a print-stack rule outside the drop-in | integration |
| NFR-15.9 | Laptop as set up for an event · `systemctl is-enabled bluetooth`, `systemctl is-active bluetooth`, `grep . /sys/class/rfkill/*/type /sys/class/rfkill/*/soft` (LAPTOP.md, no `rfkill` command on the laptop; v0.90); scan for the laptop from a phone | `disabled` or `masked`; `inactive`; `soft` `1` for every `bluetooth` entry; the laptop not found | service enabled or running; an adapter not blocked; the laptop visible | bench |
| NFR-15.11 | Booth router before an event · read the running firmware version in its admin page and the maker's newest for that model | the same version | an older firmware | bench |
| NFR-15.12 | Test stack, mail, FTP and login passwords and both PINs set to marker strings, `qr.login_password` set · fetch `api/settings.php` without a session and with an admin session; open the admin panel | none of the five markers in either answer; `qr.login_password` present; the admin panel still shows and saves the mail and FTP settings; mail, upload and admin login still work | a marker in any answer; a saved setting lost because the page lacked its value | integration |
| NFR-15.12 | Event laptop with the event's real settings (mail, SFTP, admin login, keypad PIN if used, §8g QR login) · from the operator phone on the booth Wi-Fi fetch `api/settings.php` and every page's loaded config without and with an admin session; then on the laptop: admin login (password and keypad PIN), open and save the admin panel's mail, upload and login sections without changing them, send a test photo mail, take a photo (upload, QR shown with its login), print, open the gallery and the printer status page, run a print error to the mail alert | none of the five values in any answer; every flow works as before the change; after the unchanged save the five values in the config file are byte-identical | a value in an answer; a flow failing or a setting emptied or changed by the save | bench |
| NFR-15.13 | Booth configured for an event · read the config | `ftp.enabled` on with `ftp.type` `sftp` | `ftp` as type | integration |
| NFR-15.14 | Test stack with a test WebDAV server answering on HTTP and HTTPS (certificate from a test authority the booth trusts) · upload with an `http://` address written into the config file by hand; then an `https://` address whose server redirects the upload to `http://` | no request reaches the HTTP side (server log); no upload; one WARNING per photo naming the cause; photo, result and QR shown, a print possible | any request over HTTP, with or without login; the photo flow stopped | integration |
| NFR-15.14 | As above, valid `https://` address · take a photo | the photo on the WebDAV server, sent over TLS (server log) | a plain HTTP request | integration |
| NFR-15.15 | Test WebDAV server with, in turn, a self-signed, an expired and an other-host certificate · take a photo each time | TLS handshake ended by the booth; no upload; no login header at the server; WARNING naming the certificate problem; photo flow goes on | an upload or a login sent; a setting that accepts the certificate | integration |
| NFR-15.16 | Admin panel · enter `http://dav.example`, `dav.example`, ` https://dav.example` (leading space trimmed or refused, never saved as http), save; then `https://dav.example` | the first two refused with "WebDAV-Adresse muss mit https:// beginnen", the old value kept; the https address saved | a non-https address saved | integration |
| NFR-15.14 | Event laptop with the event's WebDAV server · take a photo; capture the laptop's traffic to the server (`tcpdump` on port 80 and 443) | traffic to the server only on 443, TLS; photo on the server | any packet to port 80 of the server | bench |
| NFR-15.8, NFR-15.4 | Stub system (setup test `ci/test-install-scripts.sh`: Debian 12 container, install script unchanged, run as the admin user through real sudo with the LAPTOP.md command line; hardware and services are recording stubs; PHP 8.4, git, a two-commit fake fork) · `install-booth.sh` with `BOOTH_REPO`/`BOOTH_REF`; `--check`; `FORCE=1` | checkout at `BOOTH_REF`, build as the checkout's owner with a temporary HOME (removed after), welcome marker back, RemoteStorageService patched, `print.lock` gone, config backup 600 in a 700 folder with old `.bak` copies moved there, Apache rules filled in, enabled and reloaded, booth-printd unit filled in, enabled and restarted, config folder 750 and file 640, every check `ok`, exit 0 each time | the build as root; a config copy left in the web folder; the print service stopped before the download | unit |
| NFR-15.8 | Stub system (as T-15-t) · `PHOTOBOOTH_DIR` not a checkout; a changed tracked file plus the known RemoteStorageService patch; an unreachable fork; Apache refusing the rules | refused each time: the changed file listed (not the patch), checkout, print service and build untouched; three tries then "nothing changed" with checkout and print service untouched, no build, no Apache rules (acceptance A-4 F-A4-1); the rules switched off again, no reload | a refused run that stopped the print service or changed the checkout | unit |
| NFR-15.4, NFR-15.7, NFR-15.8, NFR-13.5, FR-6.11, FR-8h.11 | Stub system (as T-15-t), after a good install · break one item at a time, `install-booth.sh --check`, repair: sudoers drop-in missing or without NOPASSWD, a print stack version, FAST_RETURN, queue, CUPS shared, autoresume unit, config served, start page down, config copy in the web folder, config folder 755, admin login off, gallery previews off, welcome marker gone, booth-printd down or its FAST_RETURN check not ok, a `booth-config-check` MISSING or stray line | exit 2 with that item MISSING each time; with all repaired exit 0 and the `booth-config-check` ok lines shown | a broken item reported `ok`; exit 0 with an item MISSING | unit |

---

# Part E — Operations & Verification

## 16. Operational procedures

How the booth is run at an event: [User Manual → At an event](../UserDocumentation/User-Manual.md#4-at-an-event).

## 16b. Laptop Modes (event mode, dev mode)

### 16b.1 Purpose

The booth laptop is used at events and for development. The two need different settings: at an event nothing may interrupt the guests (no blank screen, no pop-ups, no updates, no CUPS restart, booth reachable only as needed), and guest data is protected; during development the laptop behaves like a normal computer. One switch, `booth-mode`, sets everything at once. `[user]` 2026-12-15

Terms: **event mode**, **dev mode**; **kiosk user** `photobooth_user`, **admin user** `photobooth_admin`; **USB drive**: a removable drive mounted under `/media/`. The switch lives in photobooth-setup (`native/mode/`); the fork reads the mode for FR-16b.12 and shows it (FR-16b.3); booth-printd's alert switch is set through its own interface (FR-16b.13). SSH is never changed by a mode. `[user]` 2026-12-15

### 16b.2 Requirements

| ID | Pri | Requirement | Status |
|---|---|---|---|
| FR-16b.1 | Must | `sudo booth-mode event`, `sudo booth-mode dev`, `booth-mode status` and `sudo booth-mode end-event` shall exist for the admin user. The mode is stored in `/var/lib/photobooth-mode/mode` (readable by every user), kept across reboots, and only changed by `booth-mode`: installing or updating (photobooth-setup's install scripts, a fresh install) keeps the current mode; before the first switch the mode is `none` and nothing is changed. Switching to the mode already set applies all its settings again. Each mode sets fixed values (FR-16b.4–16b.16): nothing is recorded before a switch and nothing is restored, so a switch gives the same result whichever mode (or `none`) came before. Values recorded by an earlier version (`/var/lib/photobooth-mode/saved/`) are deleted at the next switch. `[user]` 2026-12-15; fixed values v0.90 `[user]` 2026-12-19 (OD16) | approved |
| FR-16b.2 | Should | The admin user's desktop and app menu shall have "Event-Modus", "Dev-Modus" and "Event beenden"; each opens a terminal window that runs the matching command (asking for the sudo password), shows its result and closes on Enter. `[user]` 2026-12-15 | approved |
| FR-16b.3 | Must | The printer page (§12b) shall show the current mode ("Event-Modus", "Dev-Modus"; nothing while `none`) next to its title, within {{T_ui}} of a switch. `[user]` 2026-12-15 | approved |
| FR-16b.4 | Must | Event mode shall turn data saver on and dev mode shall turn it off, each to fixed values. On: every saved NetworkManager connection metered (`connection.metered yes`); the timers `apt-daily`, `apt-daily-upgrade` and `fwupd-refresh` disabled and stopped; `packagekit` and `fwupd` masked; GNOME Software does not download updates (`download-updates` false) and is not started in the kiosk user's session; the Chromium background-traffic policy installed. Off: the connections of the booth's LTE router (TP-Link Archer MR200, its connection named in photobooth-setup `LAPTOP.md`) metered `yes`, every other saved connection `unknown` (NetworkManager decides); the three timers enabled and started; `packagekit` and `fwupd` unmasked; `download-updates` true; GNOME Software starts as normal (the kiosk user's `Hidden` override removed); the Chromium policy removed. `[user]` 2026-12-15; fixed values, LTE router always metered v0.90 `[user]` 2026-12-19 (OD16) | approved |
| FR-16b.5 | Must | In event mode CUPS shall not be restarted by log rotation: the `cups-daemon` logrotate entry is disabled; dev mode enables it again. `[derived]` acceptance E-1, F-E1-1 (job 267 printed twice after the midnight CUPS restart) | approved |
| FR-16b.8 | Must | The laptop shall use the power profile `performance` in event mode and `balanced` in dev mode. In dev mode the kiosk user and the login screen suspend (not hibernate) after **15 min** without input on battery and never on mains (`sleep-inactive-battery-type` `suspend`, `sleep-inactive-battery-timeout` 900, `sleep-inactive-ac-type` `nothing`). In event mode they never suspend by themselves (`sleep-inactive-battery-type` and `sleep-inactive-ac-type` `nothing`): on battery the power watch shuts the laptop down instead (FR-16b.18). `[user]` 2026-12-15 (GNOME suspended on battery before); fixed values v0.90 `[user]` 2026-12-19 (OD16); event mode without suspend, shutdown instead v0.91 `[user]` 2026-12-19 | approved |
| FR-16b.9 | Must | In event mode the kiosk user's screen shall never blank and never lock; in dev mode it blanks after **1 min** without input and does not lock (a key wakes it straight to the session; on the Acer a touch does not wake it, accepted `[user]` 2026-12-19 laptop bench). `[user]` 2026-12-15 (supersedes the earlier "blanking is set by hand", for the modes); 1 min v0.90 `[user]` 2026-12-19 (OD16) | approved |
| FR-16b.10 | Must | In event mode the kiosk user's session shall show no notification banners (GNOME "Do not disturb"); dev mode shows them. `[user]` 2026-12-15 | approved |
| FR-16b.11 | Must | The kiosk shall start at login in both modes. The touch lock (kiosk wish, setup 9e392c2) is active only in event mode; in dev mode the touchscreen is never locked. `[user]` 2026-12-15 | approved |
| FR-16b.12 | Must | In event mode Photobooth's `dev.loglevel` shall be 1 and every mail address written to upstream's logs (`var/log/*.log`) by the photo mail shall be masked as first character + `***@` + domain (e.g. `g***@gmail.com`); in dev mode `dev.loglevel` is 2 and addresses are written unmasked. `[user]` 2026-12-15 | approved |
| FR-16b.13 | Must | Switching to event mode shall set the printer page's switch "E-Mail bei Druckerproblemen" (FR-8c.16) on, and switching to dev mode shall set it off; in dev mode it can be switched on by hand on the printer page (for testing) and then works as in FR-8c.16. Each change by `booth-mode` is logged like a change on the page (FR-8c.17), with `booth-mode` as the browser. `[user]` 2026-12-15; on in event mode v0.90 `[user]` 2026-12-19 (OD16) | approved |
| FR-16b.14 | Must | Switching to event mode shall end with a self-check and switch even when an item fails; each item is shown as `ok` or `FEHLER` with its reason, and the list is also written to `/var/log/booth-mode.log`: (a) `install-booth.sh --check` all ok; (b) printer connected, CUPS queue enabled, booth-printd without error; (c) paper and ink count, `FEHLER` at or below LOW_THRESHOLD; (d) free disk space, `FEHLER` below **10 GB**, with "Platz für ca. N Fotos" (N = free space / average size per photo of all photo folders, 8 MB while there are no photos); (e) clock synchronised (NTP); (f) a test mail "Photobooth: Event-Modus aktiv" to the mail alert recipient accepted by the mail server; (g) every setting of FR-16b.4–16b.5, 16b.8–16b.12 in place, and the power watch running (FR-16b.19, v0.91). `[user]` 2026-12-15 | approved |
| FR-16b.15 | Must | `booth-mode end-event` shall need exactly one USB drive (several: it asks which; none: it stops with "Kein USB-Stick gefunden" and changes nothing). It copies the framed photos (`data/images/`), the originals (`data/tmp/`), the photo list (`data/db.txt`) and the stored address list (`mail.send_all_later`, `data/<mail.file>.txt`, not deleted) to `photobooth-<date>/` on the drive, stops before copying when the drive has less free space than needed, and checks the SHA-256 of every copied file. Only when every file checks out it then (a) replaces the mail addresses in upstream's logs by `<Adresse entfernt>`, (b) deletes the kiosk browser's saved form entries, (c) deletes the mail copies (§8d) and the guest PHP sessions, (d) saves the Photobooth settings as a known-good copy on the drive and in `~/known-good-<date>/`; and ends with "N Fotos gesichert, Gastdaten gelöscht". It never deletes photos or originals and does not change the mode. `[user]` 2026-12-15 | approved |
| FR-16b.16 | Must | Both modes shall switch Bluetooth off as NFR-15.9 requires: the `bluetooth` service disabled and stopped, and every Bluetooth adapter blocked through the kernel's rfkill switch (`/sys/class/rfkill/*/soft` `1` for each entry of type `bluetooth`; the laptop has no `rfkill` command). No other radio is changed. The self-check (FR-16b.14 (g)) reports Bluetooth when it is not off. `[derived]` NFR-15.9 (v0.85); off in dev mode too v0.90 `[user]` 2026-12-19 (OD16) | approved |
| FR-16b.17 | Must | In event mode, once the laptop has run on battery without a break for {{T_power_ignore}} (a **power cut**: no mains supply online in `/sys/class/power_supply`; it starts at the power watch's first reading on battery, FR-16b.19), every booth page in the kiosk (start screen, countdown, result view, gallery, dialogs, and the guest print screen „Druck läuft“ of §7) shall be covered within {{T_power_poll}} + {{T_ui}} by a full-screen red message (Appendix C): "Stromausfall", "Bitte Stromversorgung wiederherstellen", the time until the shutdown of FR-16b.18 and the battery charge, both kept current. While it shows no new photo can be started; work already started (a photo being processed, a print, an upload, a mail) carries on, a print behind the message. A cut shorter than {{T_power_ignore}} shows nothing. Within {{T_power_poll}} + {{T_ui}} of mains returning the message goes and the booth page is as before. Never in dev mode or `none`, never on the printer page or the admin pages, and no mail (the LTE router has no backup power). `[user]` 2026-12-19 | approved |
| FR-16b.18 | Must | In event mode the laptop shall shut down cleanly (`systemctl poweroff`) {{T_power_shutdown}} after the start of a power cut that has not ended, and at once when it runs on battery with a charge below {{POWER_LOW}}, also within the first {{T_power_ignore}} (the red message then shows at once and says it shuts down now). Mains returning before the shutdown ends the countdown; the next cut starts a new one. The start and end of each cut and each shutdown with its reason are written to `/var/log/booth-mode.log`. Never in dev mode or `none`. `[user]` 2026-12-19 (implements the parked wish "shut down on a power cut", 2026-11-30) | approved |
| FR-16b.19 | Must | The power watch shall be a system service of photobooth-setup (`booth-power`), started at boot and running in every mode; it reads `/sys/class/power_supply` (mains online, battery charge; no extra package) at least every {{T_power_poll}}, acts only in event mode, and keeps its state (on mains or battery, start of the cut, charge, shutdown time) in a file the web server user can read, from which the booth page takes FR-16b.17. The self-check (FR-16b.14 (g)) reports "Stromüberwachung" when the service is not running. `[user]` 2026-12-19 | approved |

| ID | Precondition · stimulus | Expected observation | Must NOT happen | Tier |
|---|---|---|---|---|
| FR-16b.1 | Laptop, mode `none` · `install-booth.sh`; `booth-mode event`; reboot; `booth-mode status`; `install-kiosk-system.sh` (dev mode first); `booth-mode dev` | `none` after the install; `event` after reboot; still `dev` after the kiosk install; after `dev` every setting at dev mode's value (FR-16b.4–16b.16) | an install changing the mode; a setting not at its mode's value | bench |
| FR-16b.1 | Stub system (setup test: gsettings, systemctl, nmcli, powerprofilesctl as recording stubs, `/sys/class/rfkill` as files) · from `none` with odd values before (other power profile, suspend, blanking, Bluetooth on): event, event, dev; dev, dev, event; an old `saved/` folder | the second switch changes nothing more; after each switch every value is that mode's, the same whichever mode came before; a key no mode sets never written; `saved/` gone | a value depending on the mode before; a value recorded or restored | unit |
| FR-16b.2 | Admin user's desktop · open each icon, enter the sudo password | the command runs; result shown; window closes on Enter | an icon in the kiosk user's session | bench |
| FR-16b.3 | Test stack, mode file `event` / `dev` / missing · open the printer page | "Event-Modus" / "Dev-Modus" / no mode text, within T_ui of changing the file | a wrong or stale mode | integration |
| FR-16b.4–16b.5, 16b.8–16b.11 | Laptop · `booth-mode event`, then `booth-mode dev` | after each: data saver state, `cups-daemon` logrotate entry, `powerprofilesctl get`, suspend and blanking/lock gsettings, notification banners, touch lock behaviour as the requirement says | any item not as stated | bench |
| FR-16b.12 | Test stack, mode `event`, then `dev` · a photo mail to an address the mail server refuses | `var/log/main.log` line with `g***@…` and no full address; in dev the full address | a full address in event mode | integration |
| FR-16b.13 | Test stack, switch off · mode switch to `event` (test hook); mode `dev`; cause a printer error; switch on by hand; cause one again; mode `event` | on after `event` (also when off before); off after `dev`, no mail for the first error; mail for the second; on after `event` again; changes logged with `booth-mode` | the switch not on in event mode; a mail while off; the switch not switchable in dev mode | integration |
| FR-16b.14 | Laptop · `booth-mode event` with (a) everything fine, (b) printer off and a fake 9 GB free disk (test variable) | (a) every item `ok`, test mail arrives; (b) `FEHLER` for printer and disk with reasons, mode still `event`; list in `/var/log/booth-mode.log` | the switch refused; a failing item shown `ok` | bench |
| FR-16b.15 | Laptop with photos · `end-event` without a drive; with a drive too small; with a good drive | stops and changes nothing; stops before copying; copies, all hashes equal, then log addresses replaced, form entries, mail copies and sessions gone, settings saved, photos and originals still on the laptop | guest data deleted without a verified copy; a photo deleted; the mode changed | bench |
| FR-16b.16 | Stub system (setup test: systemctl as recording stub, `/sys/class/rfkill` as files with a `bluetooth` and a `wlan` entry) · event, dev; Bluetooth on before dev; a radio that stays unblocked | after event and after dev: service disabled and inactive, `bluetooth` soft `1`, `wlan` unchanged; radio unblocked: the self-check names Bluetooth | Bluetooth on in either mode; another radio changed; a silent self-check | unit |
| FR-16b.17 | Test stack, mode `event` · power state (test hook) on battery since 1 min 59 s, then since 2 min; at the start screen, in the result view and on the print screen during a print; mains again; printer page and admin page open meanwhile; mode `dev` on battery since 3 min; a print started before the cut | nothing at 1 min 59 s; the red message within T_ui at 2 min with "Stromausfall", "Bitte Stromversorgung wiederherstellen", "13 min" and the charge, both updated; no photo can be started; gone within T_ui after mains, the same view as before; nothing on the printer and admin pages; nothing in dev mode; the print finishes | the message before T_power_ignore or not at it; the booth usable while red; the message elsewhere or in dev mode; the message staying after mains | integration |
| FR-16b.18 | Stub system (setup test: `booth-power` with a fake `/sys/class/power_supply`, a test clock, `systemctl` as recording stub) · event: on battery 14 min 59 s, then 15 min; mains back after 10 min, then a new cut; battery 19 % on battery at 30 s; 19 % on mains; dev and `none` on battery 20 min at 5 % | no poweroff before 15 min, one at 15 min; none after mains returned, the new cut counted from its own start; poweroff at once at 19 % on battery, none on mains; never in dev or `none`; start, end and shutdown with reason in `booth-mode.log` | a shutdown too early, twice, after mains, on mains or outside event mode; a cut not logged | unit |
| FR-16b.19 | Stub system (as FR-16b.18) · each case of FR-16b.18; `booth-mode event` with the service stopped | the state file after each step (mains/battery, start of the cut, charge, shutdown time), readable by the web server user; the self-check names "Stromüberwachung" | a stale or unreadable state; a silent self-check | unit |
| FR-16b.17, 16b.18 | Laptop in event mode, kiosk on the start page · unplug 1 min, plug in; unplug 3 min, plug in; unplug and wait; another day, run on battery down to 19 % | nothing; red with the countdown, normal again after plugging in; shut down 15 min after unplugging; shut down at 19 %; the cuts and shutdowns in `booth-mode.log` | the message on a short cut; no shutdown; a shutdown on mains | bench |
| FR-16b.14, 16b.12 | Test stack · `booth-mode-app event`, `status`; `dev`, `status`; `event`, `status` | `status` exit 0 with loglevel 1 / 2 / 1 (the effective value: 1 is the default and not in the config file), the line the self-check (g) looks for | `status` reporting a loglevel other than the one in effect | integration |
| FR-16b.1, 16b.2 | Stub system (setup test `ci/test-install-scripts.sh`: Debian 12 container, install script unchanged, run as the admin user through real sudo with the LAPTOP.md command line; hardware and services are recording stubs) · `install-mode.sh` without sudo; as root without `SUDO_USER`; install; mode file `event` and a `~/Desktop`, install again; `--remove` | both refusals; command 755 with the checkout path filled in, state folder 755, `saved/` 700, the three app-menu entries of the admin user running `sudo booth-mode <n>`, `booth-mode status` `none`; the update keeps `event` and adds the desktop icons; remove deletes the command and the entries and keeps the mode and the saved values | an install changing the mode; an entry for another user | unit |
| FR-16b.11 | Stub system (setup test `ci/test-install-scripts.sh`: Debian 12 container, install script unchanged, run as the admin user through real sudo with the LAPTOP.md command line; hardware and services are recording stubs; the laptop's original GDM `daemon.conf`) · `install-kiosk-system.sh --check` on a bare system; unknown `KIOSK_USER`; no GDM; install; `booth-touch.sudoers` by hand; `--check`; install again; `--remove` | exit 2 with all 7 items MISSING; both refused with nothing installed; files equal to the repo's, system user `booth-button` without login or home, service enabled and restarted, auto-login lines once in `[daemon]`, original kept, only the two sudo items MISSING; then exit 0 and the kiosk user may not `hold`; the rerun changes nothing; remove restores `daemon.conf` byte for byte and deletes every file and the user | auto-login lines twice; the original overwritten; a file left after remove | unit |

## 17. Verification & Validation

### 17.0 Test architecture

| Tier | Where | Covers |
|---|---|---|
| unit | CI, no hardware | §5 state model, §7 text mapping, §8b image preparation, §8c alert rules and outbox, §9 query interpretation, gate logic as pure functions |
| integration | Virtual test setup (§17.1) on the Docker stack, driven through the booth's HTTP API and CUPS | §5–§9 (incl. §8c against a test mail server), §12b, exactly-once contracts in simulation |
| e2e | Virtual test setup (§17.1) with real browsers (Playwright) acting as guest, admin and operator, the way people use the booth at an event | §6–§7, §12b, §17.5, exactly-once contracts as seen on screen |
| bench | Event laptop + real SELPHY | B-1 (§17.3), §5.4 contracts on hardware, Appendix A |

Traceability is generated from the requirement IDs in this document and the test plan (`testing/test-plan.yaml`, [Method → test plan](../Method/project/test-infrastructure.md#test-plan)) — not maintained by hand here.

**Where tests live:** [Method → test infrastructure](../Method/project/test-infrastructure.md#where-tests-live).

### 17.1 Virtual test setup

Required before booth logic is built (Phase 1). `[user]` What it consists of: [Method → test infrastructure](../Method/project/test-infrastructure.md#virtual-test-setup).

#### 17.1.1 Browser test setup (e2e)

[Method → test infrastructure](../Method/project/test-infrastructure.md#browser-test-setup-e2e).

### 17.2 GitHub Actions plan

[Method → test infrastructure](../Method/project/test-infrastructure.md#github-actions-plan).

### 17.3 Bench session B-1 — real printer, five prints

Five prints answer the `FAST_RETURN=0` safety question and all real-printer questions without wasting paper. `[user]` Since v0.16 no sensor unit is needed; B-1 can run as soon as the logger is ready (it is, from P-1).

**Preconditions:** `selphy-autoresume` stopped and disabled (it would re-enable the queue by itself); `FAST_RETURN=0` set for CUPS (checked in each run's `envp`); CUPS `LogLevel debug`; `testing/bench/cups-poll-test.sh` logging CUPS state and backend messages about every second, and its `printer-poll` mode for the printer query while the queue is stopped; rear passes and the eject marked by key press; booth lighting as at an event; phone video of the printer front and back.

| # | Print | Questions answered |
|---|---|---|
| 1 | Normal print | B-Q1, B-Q2 |
| 2 | Normal print (second timing sample) | B-Q1, B-Q2 |
| 3 | Paper tray empty at start; after the error: refill, wait for the printer to print by itself (press its print button only if it does not) | B-Q3, B-Q4, B-Q5 |
| 4 | Ink cassette removed at start; after the error: reinsert, as print 3 | B-Q3, B-Q4, B-Q5 |
| 5 | Normal print (third timing sample) | B-Q1, B-Q2 |

No jam is provoked (R15). If a real jam happens during any print, follow the printer's display (power cycle), log it with the printer query running, and answer B-Q3…B-Q5 for it.

**Duplicate check without paper (prints 3–4, and a real jam if one happens):** after the photo has come out, remove the paper tray, then run `cupsenable selphy`. If CUPS sends the job again, the printer reports a paper error instead of printing, which shows the duplicate without using a sheet. Then cancel the job.

**Questions:**

| ID | Question |
|---|---|
| B-Q1 | Over all five prints, does `FAST_RETURN=0` work without confusing the printer (no hangs, no extra errors, no lost prints)? How long from send to `Print complete` / CUPS *completed*, compared with the eject? (R7, A6, A9, NFR-13.2) |
| B-Q2 | Exactly 4 layer messages per print, in order YELLOW, MAGENTA, CYAN, LAMINATE (A1)? Times: send → YELLOW, between layers, LAMINATE → `Print complete`. (Appendix A) |
| B-Q3 | For each error: what do CUPS job state, printer state and message show; is the queue stopped; is the job pending? (FR-9.2, FR-9.6) |
| B-Q4 | After the fix, does the printer print the held photo by itself, or only after its print button, or not at all? After a jam or ink-sheet error, was an ink panel set used up (check the cassette's ribbon), and how many sheets were lost? (A4, A7, FR-8.10) |
| B-Q5 | With the job still pending, does `cupsenable` send it again (duplicate)? What does CUPS report afterwards? (R3, FR-6.4) |
| B-Q6 | When `0x0A` ("Incorrect media for job") first occurs: was really nothing printed and no sheet used? Recorded only if it happens; can be provoked with a wrong-size paper tray or ink cassette if one is at hand. (R9, FR-5.18) |
B-Q7 (front sensor) was removed with the ESP32 unit in v0.16. B-Q8 (photo left on the tray) was answered by the owner in v0.17: no effect (A8). B-Q9 (printer query reliability) moved to the event observation E-1 (§17.6) as E-Q1; B-1 still runs the query in prints 3–5 and logs it.

**Exit:** B-Q1…B-Q5 answered (B-Q6 if seen); Appendix A filled; results added to this FSD's lifecycle (Appendix D, `related_test_baseline`). Met 2026-11-27 (§17.3.2).

#### 17.3.1 Pre-bench runs P-1 — 2026-11-26

A rehearsal of the B-1 logger. It does not replace B-1, and its numbers are single samples. `[code]`

**Setup:** event laptop, SELPHY CP1300 on USB, `selphy` queue as deployed; CUPS `LogLevel debug`. Script `testing/bench/cups-poll-test.sh` (fork): sends the print with Photobooth's own options (`lp -d selphy -o landscape -o fit-to-page`), and about every 1.2 s logs `lpstat -l -p selphy`, `lpstat -W all -o selphy`, and IPP `Get-Printer-Attributes` / `Get-Jobs` / `Get-Job-Attributes` (state, reasons, state message). Rear passes and the eject were marked by a person pressing a key, so those times include reaction time (~0.5–1 s). No booth flash, no phone video.

**Runs:**

| Job | Backend mode | Send → CUPS *completed* | Send → eject (human) | Result |
|---|---|---|---|---|
| 118 | fast return **on** (the `SetEnv` line was put in `cupsd.conf` and ignored, §4.3) | 10.4 s | ~58 s | backend exits at "Printing YELLOW"; CUPS sees nothing for the last ~48 s (R2) |
| 119 | `FAST_RETURN=0` (checked: `envp[0]="FAST_RETURN=0"` in the debug log) | 57.1 s | 54.5 s | backend stays until "Print complete"; *completed* ~2.6 s after the eject mark |

**Job 119 timeline** (seconds after the send; backend times from `error_log`, whole seconds):

| Event | Key press | Backend message | First poll that saw it |
|---|---|---|---|
| processing | | | 0.1 |
| Feeding Paper | | 1 | 1.4 |
| Rear pass 1 | 7.1 | | |
| Printing YELLOW | | 10 | 11.0 |
| Rear pass 2 | 19.5 | | |
| Printing MAGENTA | | 21 | 22.0 |
| Rear pass 3 | 31.4 | | |
| Printing CYAN | | 33 | 33.9 |
| Rear pass 4 | 42.7 | | |
| Printing LAMINATE | | 44 | 45.2 |
| Front eject | 54.5 | | |
| Print complete, backend exits | | 56 | 57.1 (job *completed*) |

**Preliminary answers (one print each; B-1 still decides):**

- **B-Q1:** with `FAST_RETURN=0`, CUPS *completed* came ~1–3 s after the eject (reaction time included). No hang, no extra error, no lost print: 1 of the 5 clean prints R7 asks for.
- **B-Q2:** exactly 4 layer messages, in order. Send → YELLOW: 10 s; between layers: 11 / 12 / 11 s; LAMINATE → Print complete: 12 s. Each rear pass comes ~1.5–3 s before the backend reports the next layer, so the sheet goes out at the back before each layer, including the first.
- **§9 / `T_cups_poll`:** each backend message reached the poll within ~1.5 s at a ~1.2 s poll interval.
- **Config:** `SetEnv` belongs in `cups-files.conf` on CUPS 2.4 (§4.3). Check every bench run for `FAST_RETURN=0` in the backend's `envp` lines.

**Error prints** (B-1 prints 3–4 rehearsed; all with `FAST_RETURN=0`, checked in each run's `envp`). After the error the CUPS poll was stopped and a second mode of the script, `printer-poll`, asked the printer itself about once a second (`BACKEND=canonselphyneo gutenprint53+usb -s`, root, only while the queue is disabled). A `watch` mode polls CUPS again without sending, for the duplicate check.

| Job | Provoked | CUPS error (send → error) | After fixing the cause | CUPS afterwards |
|---|---|---|---|---|
| 120 | empty paper tray inserted | `Printer error: Paper Feed (02)` after 14.5 s of "Feeding Paper"; seen by the poll 1.6 s later | printer printed the held photo **by itself** when the filled tray went in; photo out ~54 s later | job **pending**, queue stopped: CUPS did not see the print |
| 120 (duplicate check) | tray removed, then `cupsenable selphy` | job 120 *processing* again → `Printer error: No Paper (03)` after 5 s, queue stopped | — | **duplicate confirmed**: the already printed photo was sent again |
| 121 | empty paper tray inserted (rerun with `printer-poll`) | `Paper Feed (02)` after 14 s | printer itself: `Feeding Paper` + `Printer error: Paper Feed` → tray in → `Feeding Paper` (8 s) → `Printing YELLOW` → … → `Idle` after ~55 s; photo fine | job pending |
| 122 | ink cassette removed | `Printer error: No Ink (07)` after 5 s ("Sending spool data", "Feeding Paper" first) | printer itself: `Feeding Paper` + `No Ink` → cassette in → `Printing YELLOW` 8 s later → … → `Idle` after ~47 s | job pending |
| 123 | hand-held sheet at the back during pass 1 → 2 (meant as a jam) | gears slipped, sheet pulled in and out; at the 2nd hold the **ink sheet tore**, the magenta layer stuck to the paper, sheet stuck at the back. `Printer error: Unknown Error (0c)` at 35 s, **during printing**; poll saw it ~1 s later. Printer display: problem with the ink cassette — switch off, remove the cassette, tighten the ink sheet, reinsert, switch on | printer itself: `Printing MAGENTA` + `Unknown Error`; switched off (cassette could not be removed while off), on again, cassette replaced → **`Idle`, nothing printed: photo lost** | job pending; resent with `cupsenable` (correct here). The tray was out → `No Paper (03)` after 4 s, stopped again; tray in → printer printed the photo **by itself**, photo fine; job 123 still pending afterwards and had to be cancelled |

**Preliminary answers:**

- **B-Q3:** the error reaches CUPS and the poll within ~1–2 s; the queue stops and the job stays pending (FR-9.2, FR-9.6). `printer-state-reasons` is `media-empty,paused` for paper and ink alike; only the text differs. An empty tray gives `Paper Feed (02)`, the same text as a misfeed (R1); a missing tray gives `No Paper (03)`.
- **B-Q4:** paper and ink: the printer had the job and printed it by itself once the tray or cassette was back; no button (A4). Ink-sheet error (`0c`): the printer needs a power cycle and loses the photo; resend. Used: 1 sheet and the damaged cassette (replaced). A real paper jam was not produced (R15).
- **R2:** with `FAST_RETURN=0` an error **during** printing reaches CUPS (job 123, ~1 s), which fast return would have missed.
- **B-Q6:** status `0x0A` not seen; every error stopped the queue with the job pending.
- **B-Q5:** yes. `cupsenable` with the job still pending sends it again (R3), even though the photo was already printed.
- **Printer status query (R14, E-Q1):** shows the held print as *Feeding Paper → Printing … → Idle* while CUPS still reports the job pending. In both runs the query hung twice for ~17 s (`libusb error -7`, `Unable to attach to printer`) at layer changes, and the layer names around the hangs were inconsistent (e.g. LAMINATE for 1 s); *Printing → Idle* was reliable (2 of 2). The photo printed during the queries (job 121) was fine.

**Rule seen in all five error cases:** whenever the backend had sent the photo before the error, the printer keeps it and prints it by itself once the cause is fixed — unless it is switched off. CUPS sees none of this: the job stays pending, and `cupsenable` would print it again. Whether the photo came out can be told by the operator or the printer status query (*Printing → Idle* = printed; *Idle* after a power cycle without printing = lost). This is the basis for removing the ESP32 unit in v0.16.

**Still open:** a real paper jam (R15; happened later in acceptance A-7, §17.4, see A4), ink panels used by a jam (A7; settled by the owner for a paper jam 2026-12-21: one panel set), B-Q6 (not seen), four more complete prints with the backend attached under `FAST_RETURN=0` for R7 (only job 119 counts: the self-resumed prints ran with no backend attached; no misbehaviour in the attached parts of jobs 120–123).

Raw logs stay on the laptop (`~/poll-test-20261126-*`: 172543, 173429, 175408, 182634, 183252, 184007); the printer serial is redacted in the copied `error_log`.

#### 17.3.2 B-1 results — 2026-11-27

`FAST_RETURN=0` checked in every run's `envp`. All prints prepared as in §8b (B-1 tested that path; it was adopted as FR-8b.1–8b.3). Run as four planned prints plus one extra: print 1 was dropped by the owner to save paper, job 125 (a prescaled normal print made just before) is used as an extra timing sample. `[user]` Times in seconds after the send; backend times from `error_log` (whole seconds), passes and eject by key press (~0.5–1 s reaction).

| Job | Print | Feeding | YELLOW | MAGENTA | CYAN | LAMINATE | Print complete | Eject (key) | CUPS *completed* |
|---|---|---|---|---|---|---|---|---|---|
| 125 | extra, normal | 1 | 10 | 21 | 33 | 44 | 56 | 55.3 | 56.6 |
| 128 | 2, normal | 1 | 10 | 21 | 33 | 44 | 56 | 55.9 | 57.1 |
| 129 | 5, normal | 1 | 9 | 21 | 33 | 44 | 56 | 55.5 | 56.8 |

Rear passes (key) ~2 s before each layer message: 8.1–8.2, 20.6–21.2, 32.1–32.5, 43.6–44.7 s. Each message reached the poll within ~1.5 s.

| Job | Print | Error (poll) | After the fix (key `f`) | Ending |
|---|---|---|---|---|
| 126 | 3, empty tray | `Paper Feed (02)` at 14.1 s; queue stopped, job pending | printer printed the held photo by itself: first pass 16 s, eject 52 s after the fix | duplicate check: `cupsenable` resent job 126 → `No Paper (03)` 4 s later; job cancelled in CUPS; tray back in → **printer printed it again** (R18). 2 sheets used |
| 127 | 4, ink cassette out | `No Ink (07)` at 3.9 s; queue stopped, job pending | printed by itself: first pass 8 s, eject 55 s after the fix | as the booth will: job cancelled in CUPS, then `cupsenable` → nothing printed, queue idle |

**Answers:**

- **B-Q1:** no hang, no extra error, no lost print in 3 attached prints; *completed* 1.2–1.3 s after the eject mark. With P-1 job 119: 4 of the 5 prints R7 asks for (owner accepted, rest in §17.4).
- **B-Q2:** exactly 4 layer messages, in order, in 3 of 3. Send → YELLOW 9–10 s; between layers 11–12 s; LAMINATE → Print complete 12 s. Prescaling did not change the timing against P-1 (job 119, camera JPEG).
- **B-Q3:** as in P-1: `Paper Feed (02)` for an empty tray (~14 s, after the printer's feed retries), `No Ink (07)` for a missing cassette (~4 s); the queue stops and the job stays pending; `printer-state-reasons` as in P-1.
- **B-Q4:** paper and ink: the printer printed the held photo by itself once the cause was fixed, no button (A4); 1 sheet each. No jam happened in B-1. A real jam came later in acceptance A-7 (§17.4 item 3, A4); it cannot answer A7 either (rewound cassette); the owner settled A7 for a paper jam on 2026-12-21: one ink panel set `[user]`.
- **B-Q5:** `cupsenable` resends a pending job (again). New: cancelling the job in CUPS does **not** remove it from the printer once it has been resent; the printer prints it when the cause is fixed (R18).
- **B-Q6:** `0x0A` not seen.
- **Printer status query (R14):** *printing → Idle* at the eject in 2 of 2 (138.2 s vs eject 138.9 s; 135.9 s vs 135.7 s). Hangs of 18.0–18.1 s with `libusb error -7` 3× (2 in job 126, 1 in job 127), at layer changes; layer names after a hang wrong again (CYAN 4 s after MAGENTA). The query saw the cleared paper error ~3 s before the operator's key press.

Logs on the laptop: `~/b1-*-20261127-*` (printer serial redacted in the copied `error_log`).

### 17.4 Acceptance (before the next event)

1. 10 consecutive single-copy prints: every stage shown, 10 photos out, "Fertig" never before the photo is out.
2. One request with 3 copies, no photo taken until the end: "Kopie k von 3 fertig – bitte Foto entnehmen" for T_take_hint after copies 1 and 2, each next copy starts by itself, 3 good photos out.
3. Each error in Appendix B provoked once on the real printer: correct text on the booth screen and the phone, printer query evidence shown, new prints rejected, photo/QR still work, operator fixes the printer and confirms on the phone, exactly one photo per requested copy.
4. A gallery page loaded before a print started: its print button is refused while the print runs.
5. Printer USB cable unplugged mid-print: "Drucker nicht verbunden" shown; after plugging back in, the operator decides and exactly one photo per copy results.
6. Booth router switched off mid-print: the print completes and the print screen shows every stage (NFR-13.3); a following error is resolved on the booth laptop (FR-12b.20).
7. Two phones decide the same error within a few seconds: only the first decision is applied, no duplicate (FR-12b.18).
8. Paper counter: load 3 sheets and enter 3 on the phone; print 3 photos — low warning shown, count 0 → refill warning on the phone, the 4th request still prints and stops with "Papier leer" (FR-8.6); refill, enter 18, the printer prints the held photo, operator confirms; empty the tray with the count at 5 → "Papiereinzug gestört" shown, as expected for a wrong count (FR-8.6).
9. `FAST_RETURN` line removed from `cups-files.conf`, CUPS restarted: warning on the phone (NFR-13.4); a print goes to `AWAIT_OPERATOR`, never "Fertig" early (FR-5.4). Restore the line afterwards.
10. The phone on the booth Wi-Fi opens the login page from the address on the booth label (FR-12b.1, bench row).
11. The backend stays attached until `Print complete` in the prints of item 1 (NFR-13.2, bench row).
12. Booth Wi-Fi scanned: WPA2 or WPA3 (NFR-15.1); every guest page and QR code checked: no Wi-Fi password (NFR-15.5).
13. With the booth router connected to the internet as at an event: the printer status page and the decision endpoint are not reachable from mobile data, through the public photo/QR host or the router's WAN address (NFR-15.3).
14. Mail alerts (§8c) on the laptop with the event's SMTP settings: the ink cassette taken out mid-print → one mail "Photobooth: Farbkassette fehlt" arrives in the booth's mailbox; the booth router switched off, a paper error, router on again → the mail arrives within {{T_mail_retry}} after the router is back.
15. NFR-15.12 on the laptop with the event's real settings (bench row): no password or PIN in the configuration pages receive; admin login, keypad PIN, mail, SFTP upload, QR login, print, gallery, printer page and mail alerts all work; saving the admin panel unchanged keeps every password `[user]` 2026-12-18.

Items 10, 12 and 13 (with their bench rows T-12b-ah, T-15-a, T-15-b, T-15-e) need the event router (the LTE
router) and the photo hosting: they stay planned and are run when both are set up, but they do not block this
acceptance or the FSD's completion `[user]` v0.48 (2026-12-01).
Likewise T-13-e (NFR-13.1, CI sets up the queue with photobooth-setup's own script) stays planned, to be built
later, non-blocking `[user]` v0.48. T-6-j (bench) is accepted as covered by the integration test T-6-i `[user]`.

### 17.5 Upstream characterisation (print limit, auto-print, rate limit)

**Purpose:** since v0.7 the print limit is not used (§8, FR-8.8), so this no longer decides whether to reuse it. It (a) confirms why the booth stayed locked at the 2026-11-22 event, (b) checks that upstream's limit is really inert with `print.limit` = 0, and (c) records how auto-print and upstream's per-session print rate limit behave, which still matter (§1.4, FR-7.17). Characterisation only: it records what happens. `[user]`

**Runs:** in the virtual test setup (§17.1) with the e2e browsers (§17.1.1), via `upstream-characterisation.yml` (§17.2), against:

- upstream `dev` 49b09a94 (current base of `booth`, includes fix #1667 to the limit threshold);
- upstream `76d76e36^` (just before #1667), for the event failure only (L-Q1);
- `booth`, once Phase 2 is done.

**What the code suggests** (read in `api/print.php`, `src/Service/PrintManagerService.php`, `api/printLimit.php`, `api/admin.php`, `lib/configsetup.inc.php`, `assets/js/core.js`, `assets/js/tools.js`; not yet observed) `[code]`:

- With `print.limit` > 0, a print is counted when CUPS accepts it; at an exact multiple the booth locks (`print.lock`). Before #1667, the threshold after unlocking was `ceil(count/limit)*limit` = the current count, so every further print was refused with "Unable to print 1 copies" — matching the event log.
- The unlock button deletes only the lock; the count stays. The admin reset only touches the count when its "print database" checkbox (expert view, off by default) is ticked.
- With `print.limit` = 0 the limit code is skipped; the lock check (`print.lock` exists) still runs on every print.
- Auto-print (`print.auto`, only with filters disabled) prints 1 copy `print.auto_delay` ms after the result is rendered.
- `api/print.php` refuses prints above a per-session rate (`Rate limit exceeded…`, English).

**Questions:**

| ID | Question | Feeds |
|---|---|---|
| L-Q1 | Event failure: with `print.limit` = 18, after the 18th print, unlock with the booth's unlock button — are further prints refused on `76d76e36^`, and allowed on 49b09a94? Same after an admin reset without and with the "print database" checkbox. | §8.1 (cause), upstream bug report |
| L-Q2 | With `print.limit` = 0: is printing ever locked or refused by limit code? Does a `print.lock` left over from earlier use still block printing? | FR-8.8 |
| L-Q3 | Auto-print: does it respect a busy printer and a stopped queue? Does reloading the result page print the same photo again? | §1.4, G0 |
| L-Q4 | Does the per-session rate limit refuse legitimate prints (gallery reprints in a row, several copies)? What does the guest see? | FR-7.17, FR-7.3 |

**Scenarios** (each a scenario file, §17.1):

| # | Scenario | Answers |
|---|---|---|
| S1 | Limit 18 · 18 prints · unlock button · print again (both upstream refs) | L-Q1 |
| S2 | Limit 18 · 18 prints · admin reset without, then with "print database" · print again | L-Q1 |
| S3 | Limit 0 · 20 prints; then place a stale `print.lock` · print | L-Q2 |
| S4 | `print.auto` on, `auto_delay` 2 s · take a photo, reload the result page during and after the delay; repeat with the queue stopped and with a print running | L-Q3 |
| S5 | Limit 0 · 10 gallery reprints in quick succession; one request with 3 copies | L-Q4 |

**Evidence per scenario:** browser traces and screenshots (browser video only on request, `BOOTH_VIDEO=on`; off by default since v0.67), the simulated SELPHY job log (jobs received, duplicates), CUPS `error_log`, and `printed.csv` / `print.count` / `print.lock` before and after each step.

**Exit:** L-Q1…L-Q4 answered; results recorded in Appendix D (`related_test_baseline`). If L-Q1 shows the failure still on 49b09a94, the owner decides whether to report it upstream. L-Q2 must confirm the limit is inert before the next event (else FR-8.8 needs more than `print.limit` = 0). L-Q3 is input for whether auto-print is ever used.

#### 17.5.1 Runs V-2 — 2026-11-28

`upstream-characterisation.yml` in GitHub Actions against upstream 49b09a94, upstream `76d76e36^` and `booth`, with photobooth-setup de216d07 (`FAST_RETURN=0` in `cups-files.conf`, NFR-13.2) and the simulated SELPHY (§17.1). S1–S3 and S5: run 46137659133 at 1c45f93c. S4: run 46139977667 at aa2f9122, after S4c was fixed to make the two prints really overlap (simulator in real time; at the default time scale a whole print fitted into the test's waits). All runs passed; reports, videos and traces are the runs' artifacts (30 days). They replace the preliminary local runs V-1 of 2026-11-27, whose answers they confirm. `[code]`

| Scenario | 49b09a94 and `booth` (same results) | `76d76e36^` |
|---|---|---|
| S1 | Limit 18: prints 1–18 accepted, print 19 refused with "Print locked."; the unlock button is shown on the start screen; after pressing it, 3 more prints are accepted. Printer received 21 jobs, 21 photos out. | Prints 1–18 accepted, print 19 refused with "Print locked."; the unlock button is shown; after pressing it **every print is refused with "Unable to print 1 copies"**. 18 jobs, 18 photos. |
| S2 | Limit 18, 18 prints; admin reset **without** "print database": still refused ("Print locked."); reset **with** it: prints accepted. | Same. |
| S3 | Limit 0: 20 paced prints all accepted. Limit 1: the first print is accepted and locks the booth; limit set back to 0 with that `print.lock` left: every print refused with "Print locked." | Limit 0: 20 accepted. Limit 1: already the first print is refused ("Unable to print 1 copies"), so no lock is made; back at limit 0 prints are accepted. |
| S4 | Auto-print, delay 2 s. (a) Page reloaded 0.8 s into the delay: nothing printed (the reload returns to the start screen). (b) Queue stopped by a paper error: a second auto-print still submits a job (2 jobs pending in CUPS). (c) Second photo while the first print runs: Photobooth submits the job (2 jobs not completed in CUPS) but the printer has received only 1: with `FAST_RETURN=0` CUPS holds job 2 until job 1 is done; then both photos come out. | Same. |
| S5 | Gallery reprints as fast as the viewer allows (it ignores the print button while the print overlay, `print.time` 5 s, is up): 13 in 75 s, none refused; the 10-per-60-s rate limit is not reached this way. With `print.max_multi` 3, a 3-copy request is refused with "General error. Check printer status or file path.": `api/print.php` passes the copy count as the first `sprintf` argument when `max_multi` > 1, so the default command `lp -o landscape -o fit-to-page %s` is run as `lp -o landscape -o fit-to-page 1`. | Same. |

**Answers:**

- **L-Q1:** the event failure is reproduced on `76d76e36^`: after the limit is reached, the booth's unlock button removes the lock but every further print is refused with "Unable to print 1 copies", as in the 2026-11-22 event log (§8.1). On 49b09a94 (with #1667) unlocking works. On both, an admin reset clears the block only with "print database" ticked. The failure is fixed upstream, so there is nothing to report upstream (§17.5 exit).
- **L-Q2:** with `print.limit` = 0 the limit code refuses nothing in 20 prints, but on 49b09a94 a `print.lock` left from earlier limit use blocks every print. Deleting the lock (photobooth-setup's `apply-config.php` on each start of the Docker stack, `native/setup-printer.sh` on the laptop) is required, not just tidy (FR-8.8).
- **L-Q3:** auto-print checks neither a stopped queue nor a running print: each photo submits a CUPS job, and the jobs wait in CUPS (with `FAST_RETURN=0` CUPS sends the next job only after the running one). A reload during the delay prints nothing. Auto-print is therefore no substitute for the booth's own one-print-at-a-time logic (FR-6.1).
- **L-Q4:** through the UI, the per-session rate limit does not refuse reprints at the default `print.time`; the English "Rate limit exceeded…" text was not reached. Upstream's copies path with the default print command fails outright (relevant to FR-7.16, whose backend path is open).

### 17.6 Event observation E-1 — auto-resume at a real event

How reliable the printer status query and auto-resume (FR-6.15) are gets checked at a real event, not on the bench: errors there are real (jams, empty trays at random points), and there are more of them than B-1 can provoke without wasting paper. `[user]`

**Setup:** the first event with the new print stack (Phase 5). Auto-resume is on (FR-12b.21 default) unless the operator switches it off. The log (FR-14.1) already holds, per error: CUPS error, every query result with time, *no answer* periods, and the decision with its source (printer query or operator). The operator also notes for each error what really happened (photo came out / not), e.g. by a short note on the phone or afterwards from the event photos and the paper count.

| ID | Question |
|---|---|
| E-Q1 | Per error: did the query report *printed* exactly when the photo came out, and *nothing printed* when it did not? How often did it hang, for how long, and did a hang ever hide the *printing → Idle* change? Did any print made while the query ran come out damaged? Was any automatic decision wrong (duplicate or missing photo)? How many errors did auto-resume decide alone? (R14, FR-6.15, FR-9.8, FR-9.9) |

**Exit:** E-Q1 answered over all errors of the event; results in Appendix D (`related_test_baseline`). If any automatic decision was wrong, or a clean query result disagreed with the real outcome, the switch default becomes off (manual resume) until the cause is fixed; otherwise the default stays on. With few or no errors at the event, E-1 repeats at the next event.

---

## Appendix A — Timing parameters (measured in P-1 and B-1)

| Parameter | Meaning | Value |
|---|---|---|
| `T_sent_to_layer1` | max time from SENT to `Printing YELLOW`, through `FEEDING` (stall limit) | **40 s** `[user]`: 20 s for the stage plus 20 s for the printer's paper-feed retries. B-1: 9–10 s (3 prints), P-1: 10 s |
| `T_layer` | max time between layer messages (stall limit) | **20 s** `[user]`. B-1: 11–12 s, P-1: 11–12 s |
| `T_layer4_to_complete` | max time from `Printing LAMINATE` to `Print complete` (stall limit) | **20 s** `[user]`. B-1: 12 s, P-1: 12 s |
| `T_take_hint` | how long "Fertig – bitte Foto entnehmen" stays after the last copy, and "Kopie k von N fertig – bitte Foto entnehmen" between copies | **3 s** `[user]` |
| `T_cups_poll` | max delay for a CUPS error or backend message to reach the tracker | **2 s** `[user]`. B-1 and P-1: messages and errors within ~1.5 s at a ~1.3 s poll |
| `T_printer_poll` | pause from the end of one printer status query to the start of the next, while the queue is stopped | **1 s ± 10 %** `[user]` (as in P-1; tolerance v0.35) |
| `T_query_hang` | a printer status query running longer than this is stopped and retried | **25 s** `[user]` (B-1 hangs 18.0–18.1 s, 3×; P-1 ~17 s) |
| `T_backend_gone` | after a stop that ends a running backend (FR-9.15), the time until no backend can be attached any more | **35 s** `[derived]` CUPS `JobKillDelay` default 30 s + 5 s; `[user]` approved 2026-11-28 |
| `T_prepare` | max time to prepare a copy's print image (§8b) before falling back (FR-8b.4) | **10 s** `[user]` (B-1: 2.6 s on the booth laptop) |
| `T_selfprint_wait` | how long the wait prompt suggests waiting before "Foto fehlt" (FR-12b.40) | **20 s** `[user]` 2026-11-28 (B-1: first pass 16 s after a paper fix, 8 s after an ink fix) |
| `T_ui` | max delay from event to screen (booth screen and operator web UI), and for print buttons to change state | **2 s** `[user]` |
| `T_resume` | max delay from operator confirmation to queue enabled (incl. stopping a running printer query) | **5 s** `[user]` |
| `T_busy_notice` | how long the busy notice stays on screen (FR-6.17) | **3 s** `[user]` (v0.36) |
| `LOW_THRESHOLD` | supply count at which the low warning starts (not a timing value; FR-8.2); one operator setting for paper and ink (FR-8.18) | **3** until set `[user]`; settable 2 to 60 `[user]` 2026-12-15 |
| `T_mail_done` | how long the mail dialog shows the check mark and "E-Mail gesendet" before it closes (FR-8e.3) | **2 s** `[user]` 2026-12-15 ("about 2 s") |
| `T_qr_fade` | fade of the QR box from the blurred dummy to the real QR, and out on a failed upload (FR-8g.13, FR-8g.14) | **0.5 s** `[user]` 2026-12-16 |
| `T_qr_fail_close` | how long the enlarged QR window shows "QR-Code nicht verfügbar" before it closes (FR-8g.15) | **5 s** `[user]` 2026-12-16 |
| `T_power_ignore` | a power cut shorter than this shows nothing (FR-16b.17) | **2 min** `[user]` 2026-12-19 |
| `T_power_shutdown` | time from the start of a power cut to the shutdown in event mode (FR-16b.18) | **15 min** `[user]` 2026-12-19 |
| `POWER_LOW` | battery charge below which the laptop shuts down at once on battery in event mode (not a timing value; FR-16b.18) | **20 %** `[user]` 2026-12-19 |
| `T_power_poll` | max time between two readings of the power supply by `booth-power` (FR-16b.19) | **10 s** `[user]` 2026-12-19 (v0.92; 30 s in v0.91: on the laptop bench the red message stayed up to 30 s after plugging back in, unintuitive for staff) |
| `T_mail_wait` | how long the mail dialog waits for `api/sendPic.php` before it gives up (FR-8e.5) | **30 s** `[user]` 2026-12-15 |
| `T_mail_send` | max duration of one mail send attempt before it is stopped as failed (FR-8c.10); for the photo mail, each wait for the mail server (FR-8e.6) | **20 s** `[user]` approved 2026-12-03 (v0.50 proposal 30 s) |
| `T_mail_connect` | max wait for each step of an account's connection and login while main and backup account are both tried (FR-8e.13) | **8 s** `[user]` approved 2026-12-22 |
| `T_mail_failover` | latest start of the backup account after the guest's send (FR-8e.13) | **15 s** `[user]` approved 2026-12-22 |
| `T_mail_pause` | how long the main guest account pauses after the backup account took over (FR-8e.14) | **15 min** `[user]` 2026-12-22 |
| `T_mail_retry` | pause after a failed send attempt before the next (FR-8c.11) | **30 s** `[user]` approved 2026-12-03 (v0.50 proposal 60 s) |
| `T_mail_keep` | how long a mail alert may wait unsent before it is dropped (FR-8c.12) | **15 min** `[user]` approved 2026-12-03 (v0.50 proposal 2 h; a backstop since FR-8c.20) |
| `MAIL_OUTBOX_MAX` | most mail alerts waiting at once (not a timing value; FR-8c.13) | **10** `[user]` approved 2026-12-03 (v0.50 proposal 20) |
| `T_kiosk_gone` | time without a report from the kiosk before the panel calls it not answering (FR-12c.5) | **15 s** `[user]` approved 2026-12-22 |
| `T_presence` | max delay until a printer missing from the USB bus is shown (FR-12c.7) | **10 s** `[user]` approved 2026-12-22 |
| `T_apply` | max time from a guest's press to the countdown when held settings are loaded first (FR-12c.10) | **4 s** `[user]` approved 2026-12-22 |
| `T_stuck` | age from which a waiting upload or mail is a warning (FR-12c.21) | **10 min** `[user]` approved 2026-12-22 |
| `T_alarm_forget` | time a problem must be gone before its return is a new alarm (FR-12c.26) | **30 s** `[user]` 2026-12-22 |
| `T_alarm_persist` | time a missing camera or mains power must last before the alarm (FR-12c.26) | **10 s** `[user]` 2026-12-22 |
| `T_alarm_boot` | time after the laptop's start without alarms for kiosk and camera (FR-12c.26) | **180 s** `[user]` 2026-12-22 |
| `T_pin_lock` | lock of the number pad after 5 wrong PINs (FR-12d.6) | **5 min** `[user]` approved 2026-12-22 |
| `T_staff_idle` | time without input until number pad and staff view close (FR-12d.7) | **60 s** `[user]` approved 2026-12-22 |
| `T_cups_completed` | send → CUPS *completed*: ~17 s observed with fast return on `[code]`; with `FAST_RETURN=0` | observation, not a limit: **56.6–57.1 s** with `FAST_RETURN=0` (B-1, 3 prints; 1.2–1.3 s after the eject); fast return on: 10.4 s (P-1) |

Removed in v0.16 with the ESP32 unit: `T_sent_to_pass1`, `T_pass`, `T_eject` (replaced by the layer-message limits above), `T_rear_block`, `T_eject_settle`, `T_debounce`, `F_raw`, `T_fault`, `T_output_wait`, `T_confirm`, `T_alive`.

## Appendix B — Messages (German; wording approved `[user]` v0.24)

**Stages**

| State | Text |
|---|---|
| `SENT` | Druckauftrag gesendet |
| `FEEDING` | Papier wird eingezogen |
| `LAYER_1` | Druck gestartet – Gelb wird gedruckt (1/4) |
| `LAYER_2` | Magenta wird gedruckt (2/4) |
| `LAYER_3` | Cyan wird gedruckt (3/4) |
| `LAYER_4` | Schutzschicht wird aufgetragen (4/4) |
| `DONE` (last copy, for T_take_hint) | Fertig – bitte Foto entnehmen |
| `DONE` of copy k < N, for T_take_hint (FR-7.19) | Kopie k von N fertig – bitte Foto entnehmen |
| `AWAIT_OPERATOR` | Druck wird geprüft – bitte Personal rufen |
| `CANCELLED` | Druck abgebrochen |
| copies (N > 1) | Kopie k von N |
| busy rejection (FR-6.10) | Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist |
| `ERROR` while the printer status query reports *printing* (FR-7.27) `[user]` v0.49 | Foto wird gedruckt |

**Printer errors (from CUPS)** — one staff hint per error (FR-7.7) `[user]` v0.19. Basis: P-1 (A4) — after paper and ink errors the printer prints the held photo by itself once the cause is fixed; after an ink-sheet error it needs a power cycle and the photo is lost. Hints marked *to be checked* are for errors not yet seen on the real printer and are corrected when first seen (B-1 or an event).

| Trigger | Guest text | Staff hint |
|---|---|---|
| `Paper Feed (02)`, paper left 0 (FR-8.6) | Papier leer | Papier auffüllen und Anzahl am Handy eingeben – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. |
| `Paper Feed (02)`, paper left > 0 | Papiereinzug gestört | Papier prüfen und neu einlegen, Anzahl am Handy eingeben – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. |
| `Paper Feed (02)`, count unknown `[code]` | Papier leer oder Papiereinzug gestört | Papier prüfen oder auffüllen, Anzahl am Handy eingeben – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. |
| `No Paper (03)` `[code]` P-1: paper tray removed. With the cassette taken out *before* a print the CP1300 reports Paper Feed (02) instead, so the booth shows the 02 text ("Papiereinzug gestört" / "Papier leer" by the count); accepted `[user]` v0.48 (acceptance A-3 print 20) | Papierkassette fehlt | Papierkassette einsetzen – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. |
| `No Ink (07)` `[code]` P-1: ink cassette removed | Farbkassette fehlt | Farbkassette einsetzen – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. |
| `No Paper and Ink (09)` `[code]` | Papier- oder Farbkassette fehlt | Beide Kassetten prüfen und einsetzen – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. |
| `Ink Cassette Empty (06)` `[code]` acceptance A-4 print 24: after the swap the printer printed the held photo by itself | Farbkassette leer | Farbkassette tauschen – der Drucker druckt das Foto danach meist selbst. Dann am Handy bestätigen, ob das Foto da ist. |
| `Unknown Error (0c)` `[code]` P-1: ink sheet torn / slack; `0x0C` is "Ink jam" in upstream Gutenprint, unnamed in Debian 12 | Problem mit der Farbkassette | Drucker aus- und wieder einschalten, Farbkassette entnehmen, Farbfolie straffen oder Kassette tauschen. Erst wenn der Drucker wieder bereit ist: am Handy *Foto fehlt* bestätigen, dann wird neu gedruckt. *(v0.102)* |
| `Paper jam (0b)` `[code]` | Papierstau | Drucker aus- und wieder einschalten, auch wenn die Farbkassette klemmt, und den Anweisungen am Druckerdisplay folgen. Erst wenn der Drucker frei und wieder bereit ist: am Handy *Foto fehlt* bestätigen, dann wird neu gedruckt. *(v0.102; acceptance A-7, 2026-12-14: the held photo is lost, A4 `[code]`)* |
| `Incorrect media for job (0a)` `[code]` R9 | Falsche Papier- oder Farbkassette | Papierkassette und Farbkassette für Postkarten einsetzen, dann am Handy *Behoben – nochmal drucken* bestätigen. *(to be checked)* |
| `Unknown Error (08)` `[code]` — `0x08` is "Incorrect Ink loaded" in upstream Gutenprint; Debian 12 has no text for it. Seen at the 2026-11-22 event | Falsche Farbkassette | Farbkassette für Postkarten einsetzen. Druckt der Drucker danach nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. *(to be checked)* |
| `Incorrect Paper loaded (05)` `[code]` | Falsche Papierkassette | Papierkassette für Postkarten einsetzen. Druckt der Drucker danach nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist. *(to be checked)* |
| printer not connected: `Failure to receive data from printer (libusb error -4 …)` in the job's backend message (FR-9.16; acceptance A-3 print 18) | Drucker nicht verbunden | USB-Kabel und Strom prüfen. Dann am Handy bestätigen, ob das Foto da ist. |
| any other `[code]` | Druckerproblem – bitte Personal rufen | *(raw CUPS message)* |

**Information (not errors)**

| Source | Trigger | Text |
|---|---|---|
| Tracker | stall (FR-5.5) | Drucker reagiert nicht – bitte Personal rufen |
| Tracker | completed before `LAYER_4` (FR-5.4) | Druckstatus unklar – bitte Personal rufen |
| Counter | low (FR-8.2) | Papier fast leer – noch n Blatt / Farbkassette fast leer – noch n Drucke *(printer status page only, FR-7.26)* |
| Counter | zero (FR-8.4) | Papier laut Zähler leer / Farbkassette laut Zähler leer – bitte nachfüllen *(printer status page only, FR-7.26; printing continues)* |

**Photo mail dialog (§8e)** v0.60, approved 2026-12-15 — the guest's mail dialog; the stored-address text only with `mail.send_all_later`.

| Situation | Text |
|---|---|
| Sending (FR-8e.1) | E-Mail wird gesendet … |
| Sent (FR-8e.3) | E-Mail gesendet |
| Address stored (FR-8e.3, `mail.send_all_later`) | E-Mail-Adresse gespeichert |
| No address (FR-8e.4) | Bitte E-Mail-Adresse eingeben |
| Invalid address (FR-8e.4) | Ungültige E-Mail-Adresse – bitte prüfen |
| Too many mails (FR-8e.4; upstream's limit, 10 per minute per browser) | Zu viele E-Mails – bitte in einer Minute noch einmal versuchen |
| Not sent (FR-8e.4, FR-8e.5) | E-Mail konnte nicht gesendet werden – bitte später noch einmal versuchen |

**Operator panel, seen by guests (FR-12c.13, FR-12c.16)** v0.98, approved 2026-12-22

| Situation | Text |
|---|---|
| Booth paused | Gleich geht’s weiter |
| Print refused, "Drucken erlauben" off | Drucken ist gerade nicht möglich |
| Mail refused, "E-Mail aktivieren" off | E-Mail ist gerade nicht möglich |
| Standalone mode, number pad (FR-12d.2, FR-12d.6) v0.99, approved 2026-12-22 | Personal · PIN eingeben · Abbrechen · Löschen · Falsche PIN · Gesperrt – noch n min |
| Standalone mode, staff view (FR-12d.4) v0.99, approved 2026-12-22 | the problem's text and staff hint (with „hier“ for „am Handy“), the decisions and their confirmations as on the phone (Appendix C) · Papier nachgefüllt · Farbkassette gewechselt · Blatt im Papierfach · Drucke auf der Farbkassette · Speichern · Abbrechen · Warteschlange freigeben · Schließen · Nicht möglich |

## Appendix C — Operator texts (German; wording approved `[user]` v0.24)

**Web UI (phone, §12b)** — shows the full Appendix B texts, the raw CUPS message and the evidence list.

| Situation | Text |
|---|---|
| Decision prompt | Foto ist da · Foto fehlt *(for `0x0A`: Behoben – nochmal drucken, FR-5.18)* |
| Decision confirmation | Kopie k von N: Foto ist da – bestätigen? / Kopie k von N: Foto fehlt – nochmal drucken? |
| Decided in another browser (FR-12b.18) | Bereits entschieden: Foto ist da / Foto fehlt |
| Connection lost | Keine Verbindung zur Booth |
| Queue stopped | Druckwarteschlange angehalten |
| Queue release (FR-12b.43) v0.44, approved 2026-11-28 | Warteschlange freigeben · Warteschlange freigeben? Aufträge, die noch in der Warteschlange stehen, werden gelöscht. · Bestätigen · Abbrechen |
| Printer query: printed (FR-5.14) | Drucker hat gedruckt (hh:mm:ss) |
| Printer query: idle, nothing printed | Drucker meldet keinen Druck – Foto vermutlich verloren |
| Printer query: printing | Drucker druckt gerade … |
| Printer query: no answer | Drucker antwortet nicht – neuer Versuch … |
| Automatic decision (FR-6.15) | Automatisch entschieden: Foto ist da – Drucker hat gedruckt (hh:mm:ss) / Foto fehlt – Drucker meldet keinen Druck |
| Auto-resume switch (FR-12b.21) | Automatisch fortsetzen: an / aus |
| FAST_RETURN missing (FR-12b.19) | Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt |
| Power cycle before "Foto fehlt" (FR-12b.22, FR-12b.23) `[user]` v0.32 | Der Drucker hat das Foto vielleicht noch und druckt es nach dem Beheben. Bitte Drucker aus- und wieder einschalten. · Drucker wurde aus- und eingeschaltet – Foto fehlt bestätigen |
| Wait before "Foto fehlt" (FR-12b.40, FR-12b.41) `[user]` 2026-11-28, wording approved 2026-11-28 | Hat der Drucker wirklich nicht gedruckt? Nach dem Beheben druckt er das Foto oft erst nach bis zu 20 Sekunden von selbst. Bitte 20 Sekunden warten. · Abbrechen und warten · Trotzdem senden |
| After "Foto fehlt" (FR-8.10) | Blatt verbraucht? · Ja / Nein *(Ja: Papier −1, bei begonnenem Druck auch Farbe −1)* |
| Page and sections v0.42, approved 2026-11-28 | Drucker · Menü · Druckerabfragen · Aufträge seit dem Start |
| No request v0.42, approved 2026-11-28 | Kein Druckauftrag |
| Last backend message (FR-12b.27) v0.42, approved 2026-11-28 | Letzte Druckermeldung: *(text)* |
| Evidence entries (FR-12b.28) v0.42, approved 2026-11-28; repeats grouped v0.44, approved 2026-11-28 | hh:mm:ss Drucker druckt · hh:mm:ss Drucker bereit (Idle) · hh:mm:ss Druckerfehler: *(text)* · Drucker antwortet nicht hh:mm:ss–hh:mm:ss · hh:mm:ss–hh:mm:ss Drucker druckt · hh:mm:ss–hh:mm:ss Drucker bereit (Idle) · hh:mm:ss–hh:mm:ss Druckerfehler: *(text)* |
| Confirmation buttons; "Behoben" confirmation v0.42, approved 2026-11-28 | Bestätigen · Abbrechen; Kopie k von N: Behoben – nochmal drucken? |
| Decision applied from this page v0.42, approved 2026-11-28 | Entschieden: Foto ist da / Foto fehlt |
| Request list (FR-12b.10) v0.42, approved 2026-11-28 | hh:mm:ss *(photo)*: N bestellt · P gedruckt · F fehlgeschlagen *(· läuft / · abgebrochen)*; hh:mm:ss Kopie k: Foto fehlt (Bedienung / automatisch); Noch keine |
| Counter section (FR-8.9, FR-12b.11) v0.43, approved 2026-11-28 | Papier und Farbe · Papier: n Blatt / unbekannt · Farbkassette: n Drucke *(1 Druck)* / unbekannt |
| Counter entry (FR-8.3, FR-8.11) v0.43, approved 2026-11-28 | Papier nachgefüllt · Farbkassette gewechselt · Blatt im Papierfach · Drucke auf der Farbkassette · Speichern · Abbrechen |
| "Blatt verbraucht?" detail line (FR-8.10) v0.43, approved 2026-11-28 | Kopie k von N, Foto fehlt um hh:mm:ss |
| Counter warnings, singular (FR-8.2) v0.43, approved 2026-11-28 | Farbkassette fast leer – noch 1 Druck *(instead of "1 Drucke")* |
| Mail switch (FR-8c.16) v0.50, approved 2026-12-03 | E-Mail bei Druckerproblemen: an / aus |
| Mail status (FR-8c.18, FR-8c.19) v0.50, approved 2026-12-03 | E-Mail an *(address)* · Zuletzt gesendet: hh:mm:ss · Nicht gesendet: n – neuer Versuch hh:mm:ss · Fehler: *(SMTP error)* · E-Mail nicht eingerichtet – SMTP-Server und Absender im Admin-Panel unter E-Mail eintragen |
| Mail account (FR-8c.32, FR-8c.33) v0.71, approved 2026-12-15 | Versand über Admin-Konto · Versand über Gast-Konto · Versand über Ersatzkonto *(v0.95, FR-8c.36)* · Admin-Mailkonto unvollständig – Versand über Gast-Konto |
| Mail recipient (FR-8c.22) v0.55, approved 2026-12-05; v0.71 shown only, approved 2026-12-15 | E-Mail an *(address)* · E-Mail an *(address)* (Absenderadresse) |
| Admin panel, mail section (FR-8c.28, FR-8c.35) v0.71, approved 2026-12-15 | Konto für Admin-Mails · Separates Mailkonto für Admin-Mails verwenden · Empfänger der Admin-Mails |
| Admin panel, guest backup account (FR-8e.10) v0.94, approved 2026-12-22 | Ersatzkonto für Gast-Mails · Ersatzkonto für Gast-Mails verwenden |
| Panel header (FR-12c.3–12c.7) v0.98, approved 2026-12-22; title v0.103 `[user]` 2026-12-28 | Quick Settings · Übersicht · Drucker · Aufnahme · Teilen · System · an seit h h min min · Alles in Ordnung · Booth zeigt: Startseite / Bildschirmschoner / Countdown läuft / Foto wird aufgenommen / Collage: nächstes Foto / Foto wird verarbeitet / Ergebnisseite / QR-Code / E-Mail-Eingabe / Galerie / Druckanzeige / Pause – „Gleich geht's weiter“ / Fehlermeldung / Andere Seite · Booth-Bildschirm antwortet nicht · Papier/Farbe · Strom · Internet · bereit · druckt · wartet · aus · angehalten · gesperrt · Netz · Akku n % · ok · keins |
| Panel warnings (FR-12c.7, FR-12c.21) v0.98, approved 2026-12-22 | Hinweise · Drucker aus oder nicht verbunden · Kamera nicht verbunden · Akkubetrieb – n % · Kein Internet · Druckdienst antwortet nicht · Upload wartet seit n min · E-Mail wartet seit n min · Wenig Speicherplatz: n GB frei · Booth pausiert |
| Panel, tab Übersicht (FR-12c.16, FR-12c.20) v0.98, approved 2026-12-22 | Booth · Booth pausieren · Pause · Weiter · Gäste sehen „Gleich geht’s weiter“ · Heute · Seit Event-Start · Fotos · Drucke · Letztes Foto · Event-Check · Mit Testfoto (wird gelöscht) · Mit Testdruck (1 Blatt) · Prüfen · Wird geprüft … · Letzte Ereignisse |
| Panel settings (FR-12c.8, FR-12c.12) v0.98, approved 2026-12-22 | Drucken · Drucken erlauben · Drucken von Ergebnisseite erlauben · Drucken von Galerie erlauben · Kopien höchstens · Fotos und Bildschirm · Fotoaufnahme erlauben · Foto-Collage erlauben · Bild mit Rahmen aufnehmen · Countdown Timer · Auslöse-Taste(n) verstecken · Bildschirmschoner aktiv · Ergebnisseite schließen nach · Teilen und Kopien · QR-Codes aktivieren · E-Mail aktivieren · Original-Foto zusätzlich anhängen · FTP Upload einschalten · WebDAV Upload einschalten · USB-Sync aktivieren · Warnschwelle · n s · Wartet auf nächstes Foto · Aktiv seit hh:mm |
| Panel, waiting changes (FR-12c.14, FR-12c.15) v0.98, approved 2026-12-22 | Änderungen warten · Der Booth-Bildschirm antwortet nicht. Die Änderungen gelten sonst erst, wenn er wieder da ist. · Trotzdem anwenden · Änderungen trotzdem anwenden? · Sie gelten dann sofort, auch wenn der Booth-Bildschirm gerade ein Foto zeigt. · Gäste können dann kein Foto und keine Collage mehr starten. · Gäste sehen dann keine Auslöse-Taste mehr. Fotos gehen nur noch mit Buzzer oder Tastatur. |
| Panel, tab Teilen (FR-12c.21) v0.98, approved 2026-12-22 | Wartet · Uploads · E-Mails |
| Panel, tab System (FR-12c.17, FR-12c.24) v0.98, approved 2026-12-22 | Laptop · Speicher frei · n GB · Kamera · Läuft seit · verbunden · nicht verbunden · nicht erreichbar · wird geprüft · nicht lesbar · Alarme · Einstellungen · Zurück auf Event-Start · Zurücksetzen · Stand von hh:mm · Noch kein Event-Start gespeichert · Zurück auf Event-Start? · Alle Einstellungen dieser Seite werden auf den Stand vom Event-Start gesetzt. · Protokoll |
| Panel, alarms (FR-12c.25–12c.28) v0.100, approved 2026-12-22 | Alarmton am Laptop · Push-Nachrichten · Kein Push-Dienst auf dem Laptop eingerichtet · Alarm: … (Push gesendet) |
| Push message (FR-12c.26, FR-12c.27) v0.100, approved 2026-12-22 | title Fotobox; text: the problem as the panel shows it · Druck wartet auf Entscheidung · Druckwarteschlange angehalten · Papier fast leer – noch n Blatt · Farbkassette fast leer – noch n Druck(e) · Papier / Farbkassette laut Zähler leer · Stromausfall · Booth-Bildschirm antwortet nicht · Kamera nicht verbunden |
| Panel actions (FR-12c.18, FR-12c.19) v0.98, approved 2026-12-22 | Hilfe bei Störungen · Booth-Seite neu laden · Druckdienst neu starten · Neustart · Herunterfahren · Booth-Seite neu laden? · Ein laufendes Foto wird abgebrochen. Dauert wenige Sekunden. · Druckdienst neu starten? · Dauert wenige Sekunden. Ein wartender Druck bleibt erhalten. · Laptop neu starten? · Die Fotobox ist einige Minuten nicht nutzbar. · Laptop herunterfahren? · Danach nur am Gerät wieder einschaltbar. · Nicht möglich: gerade wird gedruckt · Druckdienst nicht erreichbar · Kein Befehl eingerichtet (Admin-Panel, Befehle) · Der Befehl ist fehlgeschlagen · Nicht möglich |
| Standalone mode on the panel (FR-12d.1, FR-12d.3, FR-12d.9) v0.99, approved 2026-12-22 | Standalone-Modus · Erst im Admin-Panel unter Login die Personal-PIN setzen (6 Ziffern) · PIN richtig · Falsche PIN · PIN-Eingabe gesperrt · Papier nachgefüllt: n · Farbkassette gewechselt: n · Entschieden: Foto ist da / Foto fehlt / Behoben – nochmal drucken · Warteschlange freigegeben · Booth-Bildschirm |
| Admin panel, staff PIN (FR-12d.3) v0.99, approved 2026-12-22 | Personal-PIN · Die Personal-PIN muss aus genau 6 Ziffern bestehen — translation keys `authentication:login_staff_pin`, `authentication:staff_pin_digits`; help `manual:authentication:login_staff_pin` |
| Low threshold (FR-8.18, FR-8.19) v0.59, approved 2026-12-15 | Warnung „fast leer“ ab n (Papier und Farbe) · Ändern · Warnung „fast leer“ ab (2 bis 60) · Speichern · Abbrechen · Ungültiger Wert – bitte 2 bis 60 eingeben |
| Supply mail switches (FR-8c.25, FR-8c.26) v0.59, approved 2026-12-15 | E-Mail bei fast leer: an / aus · E-Mail bei letztem Blatt / Druck: an / aus |
| Admin panel switches (FR-7.30, FR-7.31, FR-8e.7, FR-8e.8) v0.60, approved 2026-12-15 | Nach dem Druck zur Fotoansicht zurückkehren · Drucken-Knopf nach dem Druck ausblenden · Nach dem Senden auf der Fotoansicht bleiben |
| Mail button switch (FR-8e.8) v0.63, approved v0.64 | E-Mail-Knopf nach dem Senden ausblenden |
| Admin panel QR settings (FR-8g.1–8g.3, FR-8g.8) v0.77, approved 2026-12-16 | QR-Knopf anzeigen · Web-Login anzeigen · Bezeichnung Benutzername *(default: Benutzer)* · Benutzername · Bezeichnung Passwort *(default: Passwort)* · Passwort |
| Naming help text (FR-8h.7) v0.73 (branch), v0.82, approved 2026-12-18 | Datumsnamen sind erratbar: Fotos mit Online-Link (QR-Code) können damit von Fremden gefunden werden. Bei Upload „Zufällig“ wählen. |
| Naming warning (FR-8h.9) v0.73 (branch), v0.82, approved 2026-12-18 | Achtung: Hochgeladene Fotos haben erratbare Namen und können von Fremden gefunden werden. Dateibenennung auf „Zufällig“ stellen. |
| Naming option labels (FR-8h.7) v0.85, approved 2026-12-18 `[user]` | „Datum und Uhrzeit“ (date names), „Zufällig“ (random names) |
| Naming help text, English (FR-8h.7, en.json) v0.85, approved 2026-12-18 `[user]` | Date names can be guessed: strangers can find photos with an online link (QR code) by them. With an upload, choose "Random" („Zufällig“). |
| WebDAV address refused (NFR-15.16) v0.72 (branch), v0.82, approved 2026-12-18 | WebDAV-Adresse muss mit https:// beginnen · en (v0.85, approved 2026-12-18 `[user]`): WebDAV address must start with https:// — translation key `webdav:https_required`, like the Webseite check (FR-8f.16) |
| Power cut message (FR-16b.17, FR-16b.18) v0.91, approved 2026-12-19 `[user]` | Full screen, red: **Stromausfall** · Bitte Stromversorgung wiederherstellen · Die Fotobox schaltet sich in *N* min aus (*N* rounded up; under 1 min: „in weniger als 1 min“; below POWER_LOW: „Akku fast leer – die Fotobox schaltet sich jetzt aus“) · Akku: *N* % — German only (the kiosk runs in German) |
| WebDAV folder setting (FR-8f.1) v0.88, approved 2026-12-19 `[user]` | Label: Ordner · help: Pfad unterhalb der Server-URL, in den die Fotos hochgeladen werden, z. B. 2026/hochzeit-anna. Leer: direkt in den Ordner der Server-URL. Fehlende Ordner werden angelegt. · en: Folder · Path below the server URL the photos are uploaded to, e.g. 2026/wedding-anna. Empty: straight into the server URL's folder. Missing folders are created. — translation keys `webdav:path`, `manual:webdav:path` |
| WebDAV QR switch and delete help (FR-8f.7, FR-8f.9) v0.88, approved 2026-12-19 `[user]` | QR: Wenn aktiviert, zeigt der QR-Code auf das hochgeladene Bild: Webseite, Ordner und Dateiname (siehe Webseite). · Delete: Wenn aktiviert, wird das Bild auf dem WebDAV-Server gelöscht, wenn es in der Photobooth gelöscht wird. · en: If enabled, the QR code points to the uploaded picture: website, folder and file name (see website). · If enabled, the picture is deleted on the WebDAV server when it is deleted on the Photobooth. — translation keys `manual:webdav:useForQr`, `manual:webdav:delete` |
| WebDAV Webseite help (FR-8f.7) v0.88, approved 2026-12-19 `[user]` | Die Adresse, unter der die Fotos aus dem Internet geladen werden (beginnt mit https://), z. B. https://example.de/photo.php?f= . Ordner und Dateiname des Fotos werden angehängt: https://example.de/photo.php?f=2026/hochzeit-anna/<Datei>.jpg · en: The address the photos are loaded from on the internet (starts with https://), e.g. https://example.de/photo.php?f= . The folder and the photo's file name are appended: https://example.de/photo.php?f=2026/wedding-anna/<file>.jpg — translation key `manual:webdav:website` |
| Webseite refused (FR-8f.16) v0.84, approved 2026-12-18 | Webseite muss mit https:// beginnen · en (v0.84, approved 2026-12-18 `[user]`): Website must start with https:// — translation key `website_https_required` (FTP and WebDAV), like the WebDAV-address check (NFR-15.16) |
| Login lines under the QR code (FR-8g.4) v0.77, approved 2026-12-16 | *label*: *value* (default labels: Benutzer · Passwort) |
| QR not available (FR-8g.15) v0.78, approved 2026-12-16 | QR-Code nicht verfügbar |

**Mail alerts (§8c)** v0.50, approved 2026-12-03. Subject `Photobooth: ` followed by the text below; the body lists the lines below in this order, a line only when its value exists. A late alert (FR-8c.21, v0.52, approved 2026-12-03; text approved 2026-12-03) starts with the line: Gesendet verspätet um hh:mm:ss

| Alert | Subject text | Body |
|---|---|---|
| Printer error (FR-8c.1) | the Appendix B guest text (`02` by the count at the error, FR-8.6) | *(guest text)* · Was tun: *(staff hint)* · Druckermeldung: *(raw CUPS message)* · Foto: *(photo)*, Kopie k von N · Zeit: dd.mm.yyyy hh:mm:ss · Papier: n Blatt / unbekannt · Farbkassette: n Drucke / unbekannt · Entscheiden auf der Druckerseite (Menü → Drucker). |
| Copy in `AWAIT_OPERATOR` (FR-8c.2) | the Appendix B text of the state (stall, status unclear, `AWAIT_OPERATOR`) | the same lines without hint and raw message |
| Queue stopped, no request (FR-8c.3) | Druckwarteschlange angehalten – *(guest text)* | *(guest text)* · Druckermeldung: *(raw)* · Kein Druckauftrag betroffen. Drucker prüfen, dann auf der Druckerseite „Warteschlange freigeben“. · Zeit · counts |
| Counter low / empty (FR-8c.4, FR-8c.5) | the FR-8.2 / FR-8.4 text (Appendix B, Information) | that text · Zeit · counts · Nach dem Nachfüllen die Anzahl auf der Druckerseite eingeben. |
| Counter last (FR-8c.24) v0.59, approved 2026-12-15 | Papier – nur noch 1 Blatt / Farbkassette – nur noch 1 Druck | the same lines as low / empty |

The panel texts (old Appendix C, first table) were removed with the panel in v0.16.

## Appendix D — Lifecycle metadata

```yaml
document_status: draft
fsd_version: 0.103
repository: starkerflamingo32/photobooth (branch booth)
baseline_commit: e8c2cbd3
applicable_firmware_version: n/a (no ESP32 unit since v0.16)
predecessor: fsd-esp32-v0.15.md (v0.15, setup with ESP32 unit; frozen 2026-11-27)
author: booth owner, with Claude
reviewers: []
approval_status: not approved
created: 2026-11-23
last_updated: 2026-12-22
change_history:
  - >-
      2026-11-23 v0.1: first draft (truthful print status, CUPS + ESP32 sensor unit)
  - >-
      2026-11-24 v0.2: custom print stack; exactly-once goal; one print at a time incl. gallery (server-enforced);
      CUPS errors only, IR observations as information; operator panel (rotary encoder + I²C OLED);
      one CUPS job per copy; FAST_RETURN=0; no sensor-less fallback booth; bench session B-1;
      print limit and auto-print out of scope until tested in the virtual test setup
  - >-
      2026-11-24 v0.3: OD7 decided — the print screen stays up until the request is finished, no early exit (FR-7.14);
      FR-6.2 narrowed to printer errors with no request running; start screen right after the print screen closes
      (FR-7.15); upstream copies dialog reused for choosing copies (FR-7.16); gallery reprints stay allowed (FR-7.17);
      screen after a cancelled print added to OD6
  - >-
      2026-11-25 v0.4: operator web UI on a phone on the booth Wi-Fi as the main operator interface (§12b);
      operator panel reduced to a minimal fallback (§12); first-decision-wins between phone and panel (FR-10.8);
      printing independent of Wi-Fi (NFR-13.3); security requirements for the booth Wi-Fi and web UI (§15);
      OD9 (web UI login) added; OD1 gains the web UI option; R10–R12 added; acceptance items 6–7 added
  - >-
      2026-11-25 v0.5: OD9 decided — the web UI reuses the upstream admin login (48 h sessions); a "Drucker" button
      in the upstream login menu opens the printer status page (FR-12b.13); no self-logout on that page (FR-12b.14)
  - >-
      2026-11-25 v0.6: tests live in the fork (§17.0); virtual test setup detailed (simulated SELPHY backend, simulated
      ESP32, scenario files) and browser test setup with guest/admin/operator browsers (§17.1, new e2e tier);
      GitHub Actions plan rewritten (§17.2); upstream print-limit characterisation added (§17.5, L-Q1…L-Q10, S1…S9); R13
  - >-
      2026-11-25 v0.7: no fixed print limit (booth not rented out); upstream limit off (FR-8.8); paper/ink counters
      rewritten as Must and moved into Phase 2 (§8), counting at DONE, block at zero, empty tray vs misfeed (FR-8.6);
      Phase 5 removed; §17.5 reduced to the event failure, limit=0 check, auto-print and rate limit (L-Q1…L-Q4,
      S1…S5); OD10 added; baseline corrected to upstream dev 49b09a94
  - >-
      2026-11-25 v0.8: OD10 decided — after "Foto fehlt" the phone asks "Blatt verbraucht?" (FR-8.10); A7 added;
      B-Q4 extended (ink use after a jam)
  - >-
      2026-11-25 v0.9: sensor hardware (§11.2: rear through-beam ~1–2 cm behind the slot, front reflective sensor over a
      reflector on the tray, analog receivers on ESP32 ADC1); A8 paper path (out back and front each pass, fully
      retracting); front protrusion / front eject / output cleared events; firmware requirements FR-11.7…11.15,
      NFR-11.16; OD11 decided as A: a copy is sent only with the output clear (`WAIT_OUTPUT`, FR-5.16), print screen
      waits between copies (FR-7.19), "Fertig" for T_take_hint after the last copy (FR-7.18), "Bitte zuerst das Foto
      aus dem Drucker nehmen" before a new request (FR-7.20); B-Q7; new Appendix A values
  - >-
      2026-11-25 v0.10: sensors are HW-201 modules at 3.3 V with an added analog wire; rear module rebuilt as a
      through-beam barrier (IR LED on wires below the paper); §11.2 rewritten; FR-11.9 LED-off subtraction now May
      (rear only); FR-11.17 flash immunity, FR-11.18 digital/analog cross-check added; state from the analog reading
  - >-
      2026-11-25 v0.11: FR-11.18 removed (digital OUT not used, little value); weak pull-down on each ADC pin so a
      broken analog wire shows as a sensor fault (FR-11.12)
  - >-
      2026-11-25 v0.12: ESP32 board is an ESP32-C6 mini: ADC1 on GPIO0–6, 12-bit, 12 dB attenuation, calibration;
      classic-ESP32 pin references (GPIO 32–39, ADC2 / Wi-Fi) removed
  - >-
      2026-11-26 v0.13: pre-bench run P-1 on the real SELPHY (§17.3.1): fast return on confirmed (completed 10.4 s, eject
      ~58 s); FAST_RETURN=0 keeps the backend attached (completed ~2.6 s after the eject), 1 of 5 clean prints for R7;
      SetEnv must be in cups-files.conf (§4.3, NFR-13.2); A6 confirmed; CUPS stage messages recorded (§9.1, OD1);
      preliminary pass timings in Appendix A
  - >-
      2026-11-26 v0.14: P-1 error runs (§17.3.1): empty tray → Paper Feed (02), tray removed → No Paper (03),
      cassette removed → No Ink (07); printer prints the held photo by itself after the fix (A4 contradicted for
      paper/ink; FR-7.7 and Appendix B hints under review); duplicate on cupsenable confirmed (R3, B-Q5); standalone
      printer status query sees the held print while CUPS is blind, with ~17 s hangs (R14, OD1); jam still open
  - >-
      2026-11-26 v0.15: P-1 job 123: hand-held "jam" tore the ink sheet → Unknown Error (0c) during printing reached
      CUPS (R2 settled for FAST_RETURN=0); power cycle loses the held photo, resend correct; resend into a missing
      tray → No Paper (03), then auto-print; A4 wrong both ways; per-error staff hints proposed (Appendix B);
      R15 (no hand-provoked jams), B-1 print 5 changed; B-Q6 not seen
  - >-
      2026-11-27 v0.16: ESP32 unit removed completely [user] — the laptop gets the status from CUPS and the printer
      (v0.15 frozen as fsd-esp32-v0.15.md). Stages from backend messages (FR-5.2), DONE from Print complete after
      LAYER_4 (FR-5.3), completed before LAYER_4 → AWAIT_OPERATOR (FR-5.4); printer status query while the queue is
      stopped as evidence (FR-9.7…9.9, FR-5.14); §10, §11, §12 removed; phone is the only operator interface
      (decisions FR-12b.17/18, fallback OD12); OD11 reopened (WAIT_OUTPUT gone), OD13 auto-reconcile added;
      OD1, OD2, OD8 removed; R4, R6 removed, R16, R17 added; NFR-13.4 FAST_RETURN check, NFR-15.4 root rule;
      B-1 without unit (B-Q7 removed, B-Q8, B-Q9 added); Appendix A/B/C cut down to the sensor-free setup
  - >-
      2026-11-27 v0.17: OD11 decided — a photo left on the tray does not disturb the next print; take-photo message
      for T_take_hint between copies, then the next copy (FR-7.19), FR-7.20 and R16 removed, B-Q8 answered;
      OD12 decided — fallback is the printer status page on the booth laptop via admin login and menu, no hidden
      gesture (FR-12b.20); NFR-15.4 — needed root commands run without a password, approved; printer query
      reliability tested at a real event (§17.6 E-1, E-Q1 replaces B-Q9, Phase 5), OD13 decided from it
  - >-
      2026-11-27 v0.18: OD13 proposal — middle option after E-1: the booth decides by itself only on clean printer
      query evidence (printing → Idle without a hang; Idle after a power cycle without printing), the operator
      decides everything else; automatic decisions logged and shown on the phone with their reason
  - >-
      2026-11-27 v0.19: OD13 made a planned decision point (does not block "defined"); review block 1 — FR-5.2,
      5.3, 5.4, 5.6, 5.14, FR-9.7…9.10 approved; FEEDING stage ("Papier wird eingezogen") added to FR-5.2
  - >-
      2026-11-27 v0.20: review block 2 — FR-7.7 per-error staff hints approved; Appendix B hints rewritten: paper/ink
      errors "printer prints by itself" with the print button as fallback after a minute; 06 and 0b to be checked;
      0b follows the printer display (power cycle), no "remove paper" step
  - >-
      2026-11-27 v0.21: review block 3 — OD3 (defaults 18 sheets / 56 prints), OD4 (restore print screen, FR-7.12),
      OD5 (busy notice, FR-6.10) decided; FR-8.4 changed to warn only: a count of 0 no longer blocks printing
      (FR-6.12 narrowed)
  - >-
      2026-11-27 v0.22: review block 4 — T_take_hint 3 s, LOW_THRESHOLD 3, T_ui 2 s, T_resume 5 s
  - >-
      2026-11-27 v0.23: review block 5 — FR-7.9, 8.9, 12b.7, 12b.10, 12b.12, 12b.15, 12b.19, NFR-13.4, FR-14.2
      approved; no requirement left `proposed`
  - >-
      2026-11-27 v0.24: review block 6 — Appendix B and C wording approved; header "Load defined" updated
  - >-
      2026-11-27 v0.25: 0x0A identified from the Gutenprint source (Debian 12 and upstream) as "Incorrect media for job";
      OD6 decided — 0x0A is a printer error, copy resent after the fix (FR-5.18); R9, B-Q6 updated; Appendix B
      rows for 0a, 08 ("Incorrect Ink loaded" upstream, seen at the 2026-11-22 event) and 05; 0c is "Ink jam" upstream
  - >-
      2026-11-27 v0.26: OD13 decided — auto-resume (middle option) in force now (FR-6.15), switch "Automatisch
      fortsetzen" on the printer page, default on (FR-12b.21); E-1 now checks auto-resume and sets the default
  - >-
      2026-11-27 v0.27: review of the simple open items — T_printer_poll 1 s, T_query_hang 20 s; A2, A3, booth router
      (same LTE router), §15 threat model confirmed [user]; NFR-15.4 root commands in one sudoers drop-in file;
      R15: no provoked jam at all, B-1 print 5 is a third normal print; real jam → power cycle cancels the held job
      (A4); B-1 runs now, ahead of Phase 1; §17.5 no longer blocks Load defined
  - >-
      2026-11-27 v0.28: B-1 run (§17.3.2): Appendix A filled [user] — stall limits 40/20/20 s, T_cups_poll 2 s,
      T_query_hang 25 s (hangs 18 s); R7 at 4 of 5 clean prints, accepted; new §8b Print Image (FR-8b.1–8b.3,
      prescale to the 1248 x 1871 CUPS raster, algorithm normative) [user]; R18: a held job cannot be cancelled
      from CUPS (duplicate in B-1 job 126), mitigation proposed
  - >-
      2026-11-27 v0.29: R18 mitigation approved [user] — power cycle before a manual "Foto fehlt" unless the printer
      is Idle without an error (FR-12b.22); operator text proposed (Appendix C)
  - >-
      2026-11-27 v0.30: /define audit of v0.27–v0.29 (evolve-mode, requirement-quality): FR-12b.22 split into
      FR-12b.22–12b.24 (atomic); FR-8b.1 states the result only, FR-8b.2 no longer repeats FR-8b.3; FR-8b.3 input
      is upstream's print image [user]; FR-8b.4 fallback to the upstream path on failure [user], T_prepare 10 s
      proposed; FR-7.21 preparation shown as the SENT text [user]; §8b tolerances approved; §8b purpose
      present-state; §17.0 unit tier lists §8b
  - >-
      2026-11-27 v0.31: T_prepare 10 s approved [user]
  - >-
      2026-11-27 v0.32: Appendix C power-cycle text approved [user]; nothing proposed left
  - >-
      2026-11-27 v0.33: contracts for the 20 Must/Should without one (NFR-13.2, FR-7.2, 7.3, 7.9, 7.12, 7.13, 8.9, 12b.1, 12b.9,
      12b.10, 12b.11, 12b.15, 12b.19, 14.1, 14.2, NFR-13.1, 15.1–15.4); FR-12b.9 touch targets ≥ 48×48 CSS px at 360 px
      width [user]; FR-12b.10 list covers requests since booth service start [user]; NFR-15.1 narrowed to WPA2/WPA3 and
      no guest exposure of the password, staff-only knowledge moved to the user manual [user]
  - >-
      2026-11-27 v0.34: three planes installed (docs/00-Overview.md, docs/Method/, docs/UserDocumentation/);
      §16 moved to the user manual, §17.0 'where tests live', §17.1, §17.1.1, §17.2 moved to
      Method/project/test-infrastructure.md, pointers left under the same numbers; phase 3 has no phase dependency
  - >-
      2026-11-27 v0.35: FR-7.15 start screen within T_ui [user]; FR-9.7 / T_printer_poll: 1 s ± 10 % from the end of
      one query to the start of the next [user]
  - >-
      2026-11-27 v0.36: gate fixes — 24 compound requirements split, original IDs keep their first obligation,
      35 new IDs (FR-5.19–5.21, 6.16–6.17, 7.22, 8.11–8.17, 8b.5, 9.11–9.14, 12b.25–12b.39, NFR-15.5–15.6), contracts
      split to match; FR-5.14 and FR-5.18 UI parts point to FR-12b.28 / FR-12b.4 instead of restating them;
      FR-6.17 busy notice for T_busy_notice 3 s [user]; provenance added to FR-7.2, 7.9, 8.9, 9.1, 9.5, 12b.6,
      12b.7, 12b.15, 14.1; "shall" wording for FR-7.9, 12b.9, NFR-13.1, 15.4; state model: E15 "Behoben" column,
      "—" defined, auto-resume as a source of E10/E11; Phase 4 includes installing the stack on the laptop and
      depends on Phases 2 and 3; §17.4 items 10–13 for the bench-tier contracts
  - >-
      2026-11-27 v0.37: test plan pointer goes to the Method (own format; harness skills not used) [user]
  - >-
      2026-11-27 v0.38: Phase 1 status; §17.5.1 preliminary characterisation runs V-1 on booth (L-Q2…L-Q4 preliminary, L-Q1 for 76d76e36^ open)
  - >-
      2026-11-28 v0.39: Phase 1 done (suites green in GitHub Actions); §17.5.1 replaced by runs V-2 in Actions against
      49b09a94, 76d76e36^ and booth: L-Q1…L-Q4 answered (event failure reproduced on 76d76e36^, fixed by #1667);
      photobooth-setup de216d07 sets FAST_RETURN=0 in cups-files.conf (NFR-13.2, T-13-a)
  - >-
      2026-11-28 v0.40: §2.3 decided — booth-printd (PHP service) and polling [user]; NFR-15.4 names cupsenable /
      cupsdisable [user]; FR-12b.40–12b.42 wait prompt before "Foto fehlt" while the printer is Idle but has not
      printed since the error [user], T_selfprint_wait 20 s [user], Appendix C text proposed
  - >-
      2026-11-28 v0.41: Appendix C wait-prompt text approved [user]; FR-7.16 how the copies reach the print stack
      (decided by the implementation); FR-7.6 contract example `Unknown Error (0d)`, since `08` is a known error in
      Appendix B
  - >-
      2026-11-28 v0.42: Appendix C texts of the printer status page that §12b did not name, proposed (increment 3);
      FR-12b.2 access follows upstream's admin panel rule (login required only while upstream's login is enabled)
  - >-
      2026-11-28 v0.43: Appendix C texts of the counter section, entry and "Blatt verbraucht?" detail, and the
      singular "noch 1 Druck" in the FR-8.2 ink warning; proposed (increment 4) and approved [user]
  - >-
      2026-11-28 v0.44: queue release when the queue is stopped and no copy waits (after a crash): FR-6.18,
      FR-12b.43, FR-6.11 allows it [user]; Appendix C texts approved;
      NFR-15.4 adds `cancel -a selphy` (needed by FR-6.18); FR-9.15 + T_backend_gone: no query until a
      backend ended by a stop has gone; NFR-15.4 adds `cat /etc/cups/cups-files.conf` and NFR-13.4
      says where the check reads the file (laptop: that line; Docker: the cups service's copy on a shared volume);
      FR-12b.28 groups repeated query results; all v0.44 changes approved [user] 2026-11-28
  - >-
      2026-11-29 v0.45: NFR-13.5 fixed print stack versions: the event laptop's CUPS 2.4.2-3+deb12u9,
      cups-filters and Gutenprint (u10 first chosen, then replaced the same day) [user], from a fixed
      snapshot.debian.org timestamp, held; NFR-15.4 sudoers drop-in installed by
      hand by the owner [user]; NFR-15.7 CUPS on the laptop reachable from the laptop only (web interface
      closed; staff use the printer page) [user]
  - >-
      2026-11-29 v0.46: from Phase 4 acceptance run A-1 on the event laptop: FR-9.8 a reported printer
      state counts whatever the query's exit code (laptop: Idle, `Media type: None`, exit 1, so
      auto-resume never fired); FR-14.1 logs each query's lines and exit code; FR-7.23 no upstream
      page reload under the open print screen (`time_to_live` 60 s flashed the start screen);
      NFR-15.8 the laptop's web server hands out no config, backups, source, git or listings
      [derived]; FR-8.6 the `Paper Feed (02)` text keeps the count of the error; FR-7.24 a booth page
      reloads on the idle start screen after settings are saved [user]; owner approved the fixes 2026-11-29
  - >-
      2026-11-30 v0.47: FR-6.15 (a) a query hang while the printer prints no longer blocks the automatic
      "Foto ist da"; only the printer being unreachable after *printing* does (acceptance run A-2,
      F-A2-1: the real SELPHY's query hangs ~17 s at layer changes, R14, so (a) never fired) [user]
      approved 2026-11-30
  - >-
      2026-12-01 v0.48: FR-9.16 a backend message with `libusb error -4` (USB device gone) is the printer
      error *not connected*, Appendix B "Drucker nicht verbunden" with the hint "USB-Kabel und Strom prüfen.
      Dann am Handy bestätigen, ob das Foto da ist." (trigger was assumed), and the booth stops the queue
      until the decision (CUPS retry-job would resend the job); FR-6.15 (c) the operator always
      decides it (acceptance run A-3 print 18, F-A3-1: cable pulled mid-print, the SELPHY finished the photo
      by itself, the booth showed the stall text) [user] approved 2026-12-01
      Appendix B note: a paper cassette removed before a print is reported as Paper Feed (02), not No
      Paper (03), so the 02 text shows — accepted [user] 2026-12-01 (A-3 print 20)
      NFR-15.4: upstream Photobooth's fixed sudo lines (shutdown/restart, go2rtc start/stop) are allowed
      besides the print-stack drop-in — kept [user] 2026-12-01 (A-3, T-15-f)
      §17.4: items 10, 12, 13 (event router + photo hosting) stay planned but are non-blocking [user]
  - >-
      2026-12-01 v0.49: print screen for the guest only [user] 2026-12-01: FR-7.25 one background for
      every state (no red error, no green "Fertig"); FR-7.26 no staff hint, raw CUPS line or counter
      notice on the booth (FR-7.6, FR-7.13, FR-8.2, FR-8.4 changed to the printer status page; Appendix C
      "Für das Personal" label removed); FR-7.27 "Foto wird gedruckt" while a copy is in ERROR and the
      printer query reports printing (tracker and phone unchanged; not in AWAIT_OPERATOR); FR-7.28 loading
      circle while printing; FR-7.29 animated check mark with the final "Fertig"
  - >-
      2026-12-03 v0.50: §8c mail alerts [user] 2026-12-03: one mail per printer error, copy waiting for the
      operator, queue stopped without a request, counter low and counter empty (FR-8c.1–8c.7), through the
      admin panel's SMTP settings to the booth's own address (FR-8c.8), never delaying printing, with timeout,
      retry, expiry, outbox limit and restart survival (FR-8c.9–8c.14), logged (FR-8c.15), switch and status on
      the printer page (FR-8c.16–8c.19); T_mail_send, T_mail_retry, T_mail_keep, MAIL_OUTBOX_MAX and the
      Appendix C mail texts proposed; OD14 (mail when the problem is over) open; §17.4 item 14
  - >-
      2026-12-03 v0.51: FR-8c.1–8c.19 approved [user]; T_mail_send, T_mail_retry, T_mail_keep,
      MAIL_OUTBOX_MAX and the Appendix C mail texts still proposed; OD14 still open
  - >-
      2026-12-03 v0.52: only current mails [user]: T_mail_send 20 s, T_mail_retry 30 s, T_mail_keep 15 min,
      MAIL_OUTBOX_MAX 10 approved [user]; FR-8c.20 (drop a waiting alert once its problem is over) and
      FR-8c.21 ("Gesendet verspätet um" line) proposed
  - >-
      2026-12-03 v0.53: Appendix C mail and printer page texts approved [user]; OD14 decided [user]: no mail
      when a mailed problem is over
  - >-
      2026-12-03 v0.54: FR-8c.20 and FR-8c.21 approved [user]; §8c merged into branch booth for event 1
  - >-
      2026-12-04 v0.55: separate alert recipient [user] 2026-12-04: FR-8c.8 amended (to the recipient set on
      the printer page, else the sender address), FR-8c.22 (entry on the printer page), FR-8c.23 (kept,
      applies to waiting alerts, logged), Appendix C recipient texts; all proposed
  - >-
      2026-12-05 v0.56: FR-8c.8 (amended), FR-8c.22, FR-8c.23 and the Appendix C recipient texts approved
      [user]; no requirement left proposed
  - >-
      2026-12-14 v0.57: §8d photo mail attachments [user] 2026-12-10/14: framed photo plus the original
      `<name>-original.<ext>` (FR-8d.1), framed only when the original is missing (FR-8d.2), admin switch
      `mail.attach_original` on by default (FR-8d.3), every recipient (FR-8d.4); all proposed; §1.4 non-goal narrowed
  - >-
      2026-12-14 v0.58: FR-8d.1–8d.4, the admin label "Original-Foto zusätzlich anhängen" and the §1.4 change
      approved [user]; no requirement left proposed
  - >-
      2026-12-15 v0.59: event 1 (photobooth-setup event-1-findings.md §4, §5) [user] 2026-12-15: LOW_THRESHOLD
      an operator setting, one value for paper and ink, at least 2 (FR-8.18–8.22; upper bound 99 proposed);
      last alert at 1 (FR-8c.24) with FR-8c.4 narrowed to 2…LOW_THRESHOLD; switches for the low and the last
      alert, mail only, the printer page warnings stay (FR-8c.25–8c.27); a settings section, closed on every
      page load (FR-12b.44, 12b.45); Appendix A and C texts; all proposed
  - >-
      2026-12-15 v0.60: guest mail dialog [user] 2026-12-15 (acceptance E-1, F-E1-2: no feedback while sending,
      guests tapped 7–9 times): a layer with the loading circle while sending, one send at a time, everything locked
      incl. close, the check mark and "E-Mail gesendet" for T_mail_done, then the dialog closes; German answers for
      each cause; T_mail_wait; the mail does not hold the page's session (FR-8e.1–8e.9, §8e); admin switches for the
      view after a mail (photo view / start screen) and after a print (FR-7.30, FR-7.15 and FR-7.22 amended), and
      for hiding the print button after each (FR-7.31, FR-8e.8); FR-7.24 contract row for upstream's mail dialog
      (a div, not a <dialog>) and the gallery; §1.4 widened; Appendix A, B and C texts; all proposed
  - >-
      2026-12-15 v0.61: owner decisions [user] 2026-12-15: LOW_THRESHOLD upper bound 60 (was 99 proposed;
      FR-8.18, FR-8.19, Appendix A, C); T_mail_wait 30 s approved (Appendix A); the too-many-mails text
      "… bitte in einer Minute noch einmal versuchen" (was "in ein paar Minuten"; upstream's window is at most
      60 s; Appendix B, FR-8e.4 contract). Requirements of v0.59 and v0.60 stay proposed until their Appendix B
      and C texts are approved
  - >-
      2026-12-15 v0.62: all Appendix B and C texts of v0.59 and v0.60 and every requirement of v0.59–v0.61
      (FR-7.15, 7.22, 7.30, 7.31, FR-8.18–8.22, FR-8c.4, 8c.24–8c.27, FR-8e.1–8e.9, FR-12b.44, 12b.45) approved
      [user] 2026-12-15; no requirement left proposed
  - >-
      2026-12-15 v0.63: FR-8e.8 [user] 2026-12-15: after a sent mail the switch hides the photo view's mail button
      (`mail.hide_mail_button`, on by default; the owner's choice), not its print button; FR-8e.7 and FR-8e.8
      contract rows follow; Appendix C label "E-Mail-Knopf nach dem Senden ausblenden" proposed
  - >-
      2026-12-15 v0.64: Appendix C label "E-Mail-Knopf nach dem Senden ausblenden" approved [user] 2026-12-15;
      nothing proposed left
  - >-
      2026-12-15 v0.65: photo mail sends mail copies (laptop test of v0.58: a send took about three times as long):
      FR-8d.5 [user] 2026-12-15 (long side at most 3000 px, never enlarged, JPEG quality 85), FR-8d.6 fallback to
      the stored file; FR-8d.1 amended (no longer byte-identical); §8d.1 purpose; all proposed
      Same day, owner review [user] 2026-12-15: FR-8d.1, 8d.5, 8d.6 approved with the change that a picture of
      3000 px or less is attached as stored (not saved again at quality 85: it saves almost nothing); new FR-8d.7
      (copies made in advance, from the mail dialog's opening) and FR-8d.8 (lowest priority, UI responsive):
      owner's wish; later the same day [user]: the original is re-saved at quality 85 too (camera files are about
      quality 98; laptop: 2.52 MB → 0.65 MB), stored files untouched; FR-8d.7 with keep time 15 min and reuse approved [user] 2026-12-15; FR-8d.8 lowest priority approved [user] 2026-12-15;
      nothing proposed left
  - >-
      2026-12-15 v0.66: §16b laptop modes (event mode, dev mode; owner wish and answers [user] 2026-12-15):
      FR-16b.1–16b.15, all proposed; approved the same day [user] with changes: FR-16b.7 (go2rtc only on
      the loopback address) dropped; FR-16b.13 the alert switch defaults to off in dev mode, switchable by hand;
      FR-16b.15 also copies the stored address list
  - >-
      2026-12-15 v0.67: §17 evidence per scenario: browser traces and screenshots; browser video off by default, also
      in CI [user] 2026-12-15 (never used; recording starves the booth's timers on small machines). Wording only;
      the run records of §17 (artifacts with videos) stay as they were
  - >-
      2026-12-15 v0.68: §8f WebDAV photo upload (written 2026-12-14 as §8e / v0.59 on branch claude/blissful-wright-eyp85w,
      renumbered §8f, FR-8f, NFR-8f, T-8f because v0.60 gave §8e to the photo mail dialog) [user] 2026-12-14: own admin section (FR-8f.1), upload of photo and
      thumbnail (FR-8f.2) independent of FTP (FR-8f.3), failure does not stop the photo (FR-8f.4) with
      T_webdav_connect 5 s / T_webdav_stall 15 s (FR-8f.5), test connection (FR-8f.6), QR code (FR-8f.7) from
      FTP or WebDAV only (FR-8f.8), delete (FR-8f.9), gallery webpage (FR-8f.10), login kept from guest pages
      (NFR-8f.11); all proposed; §1.4 non-goal narrowed
  - >-
      2026-12-15 v0.69: FR-8f.1–8f.10 and NFR-8f.11 approved as written [user] 2026-12-15; FR-8f.12 (switch for the
      gallery webpage on the WebDAV server: label, off by default, off = no page written) proposed [user] 2026-12-15
  - >-
      2026-12-15 v0.70: FR-8f.12 approved as written [user] 2026-12-15; no §8f requirement left proposed
  - >-
      2026-12-15 v0.71: own SMTP account for admin mails [user] 2026-12-15 (spread the sending over two accounts; the guest
      account is the backup): block "Konto für Admin-Mails" with the switch "Separates Mailkonto für Admin-Mails
      verwenden" (FR-8c.28), first attempt through the admin account (FR-8c.29), switch off = guest account
      (FR-8c.30, approved), on failure at once through the guest account, then alternating (FR-8c.31), incomplete
      admin account = guest account (FR-8c.32), status names the account (FR-8c.33, approved), login kept from guest
      pages and logs (NFR-8c.34, approved); recipient of admin mails in the admin panel (FR-8c.35), taken over from
      the printer page once (FR-8c.36); printer page shows the recipient only (FR-8c.22, FR-8c.23 replaced,
      FR-8c.8 recipient amended); Appendix C rows; the rest proposed
  - >-
      2026-12-15 v0.72: FR-8c.8 (amended), FR-8c.22, 8c.23, 8c.28, 8c.29, 8c.31, 8c.32, 8c.35, 8c.36 and the v0.71
      Appendix C rows approved as written [user] 2026-12-15; no requirement left proposed
  - >-
      2026-12-15 v0.73: FR-8c.36 (takeover of the printer-page recipient) dropped [user] 2026-12-15 (it only
      matters once; the recipient is entered in the admin panel after the update)
  - >-
      2026-12-16 v0.74: contract row FR-8c.8 (T-8c-y) sets the recipient in the admin panel (`mail.admin_to`)
      instead of the printer page's endpoint, which v0.71 removed [derived] FR-8c.35; no requirement changed
  - >-
      2026-12-16 v0.75: printer status page dark mode — FR-12b.46–12b.48, NFR-12b.49 and the palette table PROPOSED
      (system setting, no toggle [user] 2026-12-15; neutral dark greys [user] 2026-12-16; red #f87171 and dark text on
      coloured fills proposed for contrast)
  - >-
      2026-12-16 v0.76: FR-12b.46–12b.48, NFR-12b.49 and the palette approved [user] 2026-12-16, with red #f87171, dark
      text on coloured fills and the light muted grey #656d7a (was 4.39 : 1); tinted box colours added to the table
  - >-
      2026-12-16 v0.77: §8g QR code, taken over from branch claude/brave-curie-pxz9dh (written and approved there
      as §8f, v0.67–v0.68 [user] 2026-12-16; renumbered §8g, FR-8g, because §8f is the WebDAV upload): switch for the
      QR button on the photo view and chroma page (off by default); web login (user name, password, labels) under the
      small result QR and in the enlarged QR window behind one switch (off by default), never used by the booth;
      FR-8g.1–8g.8 and the Appendix C rows approved as written there; §15 accepted risk (login stored and shown as
      plain text). The QR's content stays as FR-8f.7/8f.8 (FTP or WebDAV)
  - >-
      2026-12-16 v0.78: §8g.4 QR code while the photo uploads [user] 2026-12-16: uploads no longer hold the processing
      screen (FR-8g.9) and run to their end in order (FR-8g.10); blurred non-scannable dummy QR with the loading
      circle until the QR's upload is done (FR-8g.11, 8g.12), then a fade to the real QR (FR-8g.13, T_qr_fade 0.5 s);
      on failure the box fades out (FR-8g.14) and the enlarged window shows "QR-Code nicht verfügbar" and closes
      after T_qr_fail_close 5 s (FR-8g.15); FTP failure no longer ends the photo (FR-8g.16, upstream behaviour
      changed); print and mail never wait (FR-8g.17); FR-8f.5 contract row follows; Appendix A, C rows; §1.4;
      all proposed; accepted risk: an upload lost to a reboot or power loss [user] 2026-12-16
  - >-
      2026-12-16 v0.79: FR-8g.9–8g.17, T_qr_fade 0.5 s, T_qr_fail_close 5 s and "QR-Code nicht verfügbar" approved
      [user] 2026-12-16; nothing proposed left
  - >-
      2026-12-16 v0.80: FR-8f.2 ("before its result screen shows") and FR-8f.5's text follow the approved FR-8g.9:
      the WebDAV upload runs after the photo, in the background; the FR-8f.2 contract waits for the upload's end
      and drops "result screen before the upload". Wording only, derived from FR-8g.9 (found while building §8g.4)
  - >-
      2026-12-17 v0.81: NFR-15.8 also keeps `data/booth-upload` (the §8g.4 upload queue: photo copies, also of
      photos deleted before their upload, and per-photo state) from the web server; contract rows: the integration
      test takes a photo and expects 403 for its queue files, the bench row adds `/data/booth-upload/seq`. [user]
      2026-12-17 (found before deployment: photobooth-setup's web server rules only covered `data/booth-print`,
      the queue's state file of a new photo answered 200)
  - >-
      2026-12-18 v0.82: taken over from branch claude/brave-curie-pxz9dh (its v0.69–v0.75, all approved there
      [user] 2026-12-18), renumbered to fit booth: security review of staying on pinned versions — §15 threat
      model (what stays reachable), NFR-15.9 Bluetooth off at events, NFR-15.11 router firmware, NFR-15.12 no
      passwords or PINs in the configuration sent to pages (approved on condition of a thorough laptop test:
      bench row, §17.4 item 15), NFR-15.13 SFTP uploads at events; NFR-15.10 (security updates before each event)
      dropped by the owner, ID not reused; R19, R20. WebDAV only encrypted: NFR-15.14 HTTPS only (also after
      redirects), NFR-15.15 certificate and host name always checked, NFR-15.16 admin panel saves only https://
      addresses. Photo file names from a secure random source: the branch's §8g is §8h here (FR-8h.1–8h.10, its
      FR-8g.*), Appendix C texts. Fitted to booth [derived]: the branch's "§8f" (QR code) is §8g; the branch
      wrote that no WebDAV feature exists, but booth has it (§8f): NFR-15.14 names it and its connection test
      (FR-8f.6), a refused QR upload ends the QR as FR-8g.14; FR-8h.9 warns next to each upload switch that is
      on, FTP or WebDAV; NFR-15.12 also lists webdav.password and mail.admin_password (already kept from pages
      by NFR-8f.11 and NFR-8c.34)
  - >-
      2026-12-18 v0.83: chroma photo and video left out of FR-8h.6 and its contract [user] 2026-12-18 (not used at
      the booth, like filters); FR-8h.11 (new): chroma keying, video and filters off at events, reported by
      photobooth-setup's install check [user] 2026-12-18 ("block them or similar"); §1.4 non-goal
  - >-
      2026-12-18 v0.84: Appendix C Webseite refusal in English "Website must start with https://" approved [user];
      translation key website_https_required (de/en), handled like the WebDAV-address check
  - >-
      2026-12-18 v0.84: bench test of v0.81 on the laptop [user] 2026-12-18 (v0.83 is on branch secure-names,
      merged later): with the gallery page off the photo goes straight into the storage folder, without
      images/, thumbs/ or a thumbnail (FR-8f.2, FR-8f.12); delete finds both layouts (FR-8f.9); the same for
      FTP/SFTP (FR-8f.13); empty folder, title, base folder left out, never n-a, none set = /<f> (FR-8f.14);
      QR from an upload with the gallery page off = Webseite + <f> exactly (FR-8f.7), never with the booth's
      host in front (FR-8f.15; upstream made a Webseite without scheme into http://localhost/...); the panel
      saves a changed Webseite only with https:// (FR-8f.16, "Webseite muss mit https:// beginnen"); the QR
      placeholder shows the print screen's circle, not upstream's spinner icon (a gear) (FR-8g.11)
  - >-
      2026-12-18 v0.85: Appendix C English naming help sentence and the WebDAV-address refusal texts (de/en, translation key) approved [user]
  - >-
      2026-12-18 v0.85: Appendix C naming option labels „Datum und Uhrzeit“ / „Zufällig“ approved [user]
  - >-
      2026-12-18 v0.85: FR-16b.16 [derived] NFR-15.9: event mode switches Bluetooth off, dev restores, the
      self-check reports it (photobooth-setup booth-mode)
  - >-
      2026-12-18 v0.86: open decisions OD15 (QR address with WebDAV Basisordner/Ordner/Titel) and OD16
      (dev mode sets defined values, not the recorded earlier ones), from the laptop bench [user]
  - >-
      2026-12-19 v0.87: FR-16b.6 (installs refuse in event mode) dropped [user] 2026-12-19: installing no longer
      needs a mode switch; FR-16b.14 (g) and the T-16b-e contract without it
  - >-
      2026-12-19 v0.88: OD15 decided [user] 2026-12-19: WebDAV section with one folder field "Ordner"
      (`webdav.path`, levels as slugs, empty = server URL) instead of Basisordner/Ordner/Titel; QR = Webseite +
      folder + <f>, one "/" added only after a Webseite ending in neither "/" nor "=" (FR-8f.7); no WebDAV
      gallery page, URL template or thumbnail (FR-8f.1, FR-8f.2, FR-8f.10; FR-8f.12 dropped); delete one path
      (FR-8f.9); FTP unchanged, its rules now in FR-8f.13; FR-8f.14 for WebDAV levels; old values dropped.
      Appendix C: Ordner label/help, WebDAV Webseite, QR switch and delete help; all approved [user] 2026-12-19
  - >-
      2026-12-19 v0.89: verification rows (no requirement changed) for the loglevel status test (FR-16b.14, integration)
      and the install script tests of photobooth-setup (FR-16b.1/16b.2, FR-16b.11, NFR-15.4/15.7/15.8, NFR-13.5,
      FR-6.11, FR-8h.11; unit, setup ci/test-install-scripts.sh) [user] approved 2026-12-19 (goal point 3)
  - >-
      2026-12-19 v0.90: OD16 decided [user] 2026-12-19: fixed values per mode, no record and restore (FR-16b.1);
      data saver to fixed values, LTE router (Archer MR200) always metered (FR-16b.4); dev power profile balanced,
      suspend 15 min on battery / never on mains for kiosk user and login screen (FR-16b.8); dev blanking 1 min
      (FR-16b.9); alert switch on in event mode (FR-16b.13); Bluetooth off in both modes through
      /sys/class/rfkill (FR-16b.16); contracts FR-16b.1 (bench, unit), FR-16b.13, FR-16b.16, NFR-15.9 bench
      (sysfs instead of the missing rfkill command); approved [user] 2026-12-19 with one change: event mode
      also suspends after 15 min on battery (FR-16b.8); LTE router connection TP-Link_5G (LAPTOP.md)
  - >-
      2026-12-19 v0.91: power cut in event mode [user] 2026-12-19: red full-screen message on the kiosk's booth
      pages after T_power_ignore 2 min on battery, gone when mains returns (FR-16b.17); shutdown T_power_shutdown
      15 min after the start of the cut or at once below POWER_LOW 20 % (FR-16b.18); power watch service
      booth-power (FR-16b.19, T_power_poll 30 s); event mode no longer suspends on battery (FR-16b.8);
      self-check (g) covers the power watch (FR-16b.14); Appendix C power cut message; approved [user]
      2026-12-19 with: the message also covers the guest print screen, T_power_poll 30 s
  - >-
      2026-12-19 v0.92: T_power_poll 10 s (was 30 s) [user] 2026-12-19 after the laptop bench (the red message
      stayed too long after plugging back in); FR-16b.9 wording: a key wakes the blanked screen, a touch does not on
      the Acer (accepted [user] 2026-12-19); approved
  - >-
      2026-12-21 v0.93: the real paper jam of acceptance A-7 (2026-12-14) recorded where the FSD still called it
      open (R15, A4, A7, §17.3.1, §17.3.2 B-Q4, Appendix B `0b` hint); new risk R21 = finding F-A7-2 (automatic
      resend right after the power cycle blocks clearing a jam), mitigation proposed, not built; A7 for a paper jam
      settled: one ink panel set [user] 2026-12-21; approved [user] 2026-12-21
  - >-
      2026-12-22 v0.94: backup account for the guest photo mails [user] 2026-12-22: tried at once when the main
      account fails (FR-8e.10, FR-8e.11), not after an unanswered whole mail (FR-8e.12), time limits T_mail_connect
      8 s and T_mail_failover 15 s (FR-8e.13), main account first on every send (FR-8e.14), failures logged with the
      server's answer on every log level (FR-8e.15), login kept from pages and logs (NFR-8e.16)
  - >-
      2026-12-22 v0.95: v0.94 revised and approved [user] 2026-12-22: no backup for a refused guest address and
      none taking over without internet (FR-8e.11), the main account pauses T_mail_pause 15 min after a switch
      instead of being tried on every mail (FR-8e.14), admin mails use the backup account last (FR-8c.36)
  - >-
      2026-12-22 v0.96 (PROPOSED): operator panel for the phone (§12c, FR-12c.1-12c.28) and standalone mode at the
      booth screen (§12d, FR-12d.1-12d.9), six Appendix A values; asked for by the owner [user] 2026-12-22, texts
      and values await approval
  - >-
      2026-12-22 v0.97: §12c, §12d and their Appendix A values approved [user] 2026-12-22, with one change: the
      standalone switch is on the Übersicht tab, section "Booth" (FR-12d.1); "Drucken von Galerie erlauben" added to
      the Drucker tab, and the panel is built at once, before the laptop runs v0.95 [user] 2026-12-22
  - >-
      2026-12-22 v0.98: operator panel built (§12c): FR-7.24, FR-12b.12, FR-12b.44, FR-12b.45, FR-12b.47, FR-8.18,
      FR-8c.25 changed as §12c.1 said (settings section replaced by the tabs), page address and tab addresses
      named; panel texts in Appendix B and C, proposed
  - >-
      2026-12-22 v0.99: standalone mode built (§12d): FR-12b.20 and OD12 changed as §12d.1 said; the stopped queue
      without a waiting copy gets its button on the start screen (FR-12d.2), proposed; theme colours at the booth screen
      (FR-12d.10) [user] 2026-12-22; texts in Appendix B and C, proposed
  - >-
      2026-12-22 v0.100: alarm sound and push messages built (FR-12c.25-12c.28): their switches on the System tab,
      T_alarm_forget, T_alarm_persist, T_alarm_boot and texts proposed; contract of FR-12c.26 names T_alarm_forget
      instead of 5 min and covers the switches
  - >-
      2026-12-22 v0.101: everything proposed in v0.98-v0.100 approved as written [user] 2026-12-22: texts in
      Appendix B and C, T_alarm_forget 30 s, T_alarm_persist 10 s, T_alarm_boot 180 s, the „Personal“ button on the
      start screen (FR-12d.2); R21 decided: no automatic resend after a jam or a torn ink sheet (built in v0.102)
  - >-
      2026-12-22 v0.102: after `Paper jam (0b)` and `Unknown Error (0c)` auto-resume never applies "Foto fehlt" by
      itself; the operator does once the printer is clear (FR-6.15 (b), R21, finding F-A7-2) [user] 2026-12-22; their
      Appendix B hints reworded to match, wording approved [user] 2026-12-22
  - >-
      2026-12-28 v0.103: the operator panel is its own page "Quick Settings" at /quick-settings/ with its own menu
      button, and the printer status page is back at /printer/ with its section "Einstellungen" [user] 2026-12-28:
      FR-12c.1, FR-12b.12, FR-12b.44, FR-12b.45, FR-8.18, FR-8c.25 changed, FR-12c.29 added; FR-12c.30 (same
      printer functions on both pages) added, approved [user] 2026-12-28
superseded_requirements:
  # v0.95
  - >-
      FR-8e.11 v0.94 (backup after any failure), FR-8e.14 v0.94 (main account first on every send) [user] 2026-12-22
  # v0.91
  - >-
      FR-16b.8 v0.90 (suspend after 15 min on battery in both modes) — event mode never suspends, the power
      watch shuts down instead (FR-16b.18) [user] 2026-12-19
  # v0.90
  - >-
      FR-16b.1, FR-16b.4, FR-16b.8, FR-16b.9, FR-16b.13, FR-16b.16 v0.85 (record and restore; data saver as the
      script's own undo; dev restores power profile and suspend; dev blanking 5 min; event restores the alert switch
      from before dev; dev restores Bluetooth) — fixed values per mode (OD16) [user] 2026-12-19
  # v0.88
  - >-
      FR-8f.12 v0.70 (switch `webdav.create_webpage` "Eine Webseite im WebDAV-Ordner erstellen", off by default;
      off = no page) — dropped with the setting; FR-8f.10 now says the WebDAV upload writes no page [user] 2026-12-19
  - >-
      FR-8f.1, FR-8f.2, FR-8f.7, FR-8f.9, FR-8f.10, FR-8f.13, FR-8f.14 v0.84 (WebDAV with Basisordner/Ordner/Titel,
      URL template, gallery page; FTP rules shared) — rewritten for one WebDAV folder field (OD15) [user] 2026-12-19
  # v0.87
  - >-
      FR-16b.6 v0.66 (install-booth.sh / install-kiosk*.sh refuse in event mode, "Event-Modus aktiv – zuerst
      `sudo booth-mode dev`") — dropped, no replacement [user] 2026-12-19
  # v0.73
  - >-
      FR-8c.36 v0.71 (printer-page recipient taken over into `mail.admin_to` once) — dropped, no replacement [user]
  # v0.71
  - >-
      FR-8c.22 v0.55 (recipient entry "Empfänger ändern" on the printer status page) — FR-8c.22 v0.71 (shown only;
      set in the admin panel, FR-8c.35)
  - >-
      FR-8c.23 v0.55 (recipient kept by booth-printd, change logged with the browser) — FR-8c.23 v0.71
  # v0.65
  - >-
      FR-8d.1 v0.57 (attachments byte-identical to the stored files) — FR-8d.1 v0.65 (mail copies, FR-8d.5)
  # v0.63
  - >-
      FR-8e.8 v0.60 (`mail.hide_print_button`, off: no print button after a mail) — FR-8e.8 v0.63
      (`mail.hide_mail_button`, on: no mail button after a mail)
  # v0.60
  - >-
      FR-7.15 v0.3 (always the start screen after "Fertig") — FR-7.15 v0.60 (unless FR-7.30)
  - >-
      FR-7.22 v0.36 (the result view never again) — FR-7.22 v0.60 (once by FR-7.30, print button per FR-7.31)
  # v0.59
  - >-
      FR-8c.4 v0.50 (low alert down to 1) — FR-8c.4 v0.59 (low alert 2…LOW_THRESHOLD; at 1 the last alert, FR-8c.24)
  # v0.55
  - >-
      FR-8c.8 v0.50 (from and to the sender address) — FR-8c.8 v0.55 (to the recipient, else the sender address)
  # v0.49
  - >-
      FR-7.6 v0.48 (raw CUPS message small on the print screen) — printer status page only
  - >-
      FR-7.13 v0.48 (staff hint on the print screen) — printer status page only
  - >-
      FR-8.2, FR-8.4 v0.48 (counter staff notice on the print screen) — printer status page only
  - >-
      Appendix C "Für das Personal: (hint)" label — no staff text on the print screen
  # v0.30
  - >-
      FR-12b.22 v0.29 (prompt, apply-after-confirm and logging in one) — FR-12b.22, 12b.23, 12b.24
  - >-
      FR-8b.1 v0.28 (incl. lossless, ppi=300 and option list) — result only; means in §8b.1
  # v0.28
  - >-
      T_query_hang 20 s (v0.27) — 25 s; print path `lp -o landscape -o fit-to-page <camera JPEG>` — §8b
  # v0.27
  - >-
      R15 mitigation v0.15 and B-1 print 5 v0.15 (spent cassette or real jam) — no provoked jam; print 5 normal
  # v0.26
  - >-
      OD13 v0.18–v0.25 (evidence only until E-1, middle option as proposed result) — auto-resume in force now with a switch (FR-6.15, FR-12b.21)
  # v0.21
  - >-
      FR-8.4 v0.20 (count 0 blocks new prints and holds the next copy) — warning only (FR-8.4 v0.21)
  # v0.20
  - >-
      FR-7.7 v0.16 (one rule: press the print button, confirm on the phone) — per-error hints (FR-7.7 v0.20)
  # v0.17
  - >-
      FR-7.20 v0.16 (remind the guest to take an earlier photo before a new request) — not needed, photo on the tray does no harm
  - >-
      FR-7.19 v0.16 (mechanism open) — fixed time T_take_hint
  - >-
      R16 (photo left on the tray) — does no harm (A8)
  - >-
      B-Q8, B-Q9 — answered by the owner / moved to E-Q1 (§17.6)
  - >-
      OD11, OD12 — decided (FR-7.19, FR-12b.20)
  # v0.16 — ESP32 unit removed (full text in fsd-esp32-v0.15.md)
  - >-
      §10 Unit Interface FR-10.1, 10.2, 10.3, 10.5, 10.6, 10.9 — no unit
  - >-
      FR-10.7, FR-10.8 — continue as FR-12b.17, FR-12b.18 (decisions from browsers only)
  - >-
      §11 ESP32 Sensor Unit, all FR-11.x / NFR-11.16 — no unit
  - >-
      §12 Operator Panel, all FR-12.x — no panel; fallback OD12
  - >-
      FR-5.2, FR-5.3 v0.15 (stages / DONE from rear passes and front eject) — from backend messages (v0.16 FR-5.2, FR-5.3)
  - >-
      FR-5.4, FR-5.6 v0.15 (no CUPS event sets DONE) — CUPS sets DONE only after LAYER_4 (v0.16 FR-5.3, FR-5.4)
  - >-
      FR-5.10 (IR report is information) — no IR
  - >-
      FR-5.14 v0.15 (IR evidence) — evidence from backend messages and the printer query (v0.16 FR-5.14)
  - >-
      FR-5.16 (send only with the output clear, WAIT_OUTPUT) — no output sensor; OD11 reopened
  - >-
      FR-5.17 (front protrusion never DONE) — no front sensor
  - >-
      FR-6.13 (IR information never blocks) — no IR
  - >-
      FR-6.14 (occupied output does not reject) — no output sensor
  - >-
      FR-7.8 ("Sensor offline") — no unit
  - >-
      FR-7.11 (IR information styling) — no IR
  - >-
      FR-7.20 v0.15 (must wait for photo taken) — Should, depends on OD11
  - >-
      FR-12b.5 (web UI works while the unit is offline) — no unit
  - >-
      FR-12b.8 (decision made on the panel shown) — FR-12b.18
  - >-
      FR-12b.16 (output state on the phone) — no output sensor
  - >-
      OD1 (unit offline), OD2 (IR events without a job), OD8 (panel while booth unreachable) — no unit/panel
  - >-
      R4 (IR misreads), R6 (ESP32 on the shared USB hub) — no unit
  - >-
      B-Q7 (front sensor) — no unit
  # earlier
  - >-
      FR-11.18 v0.10 (digital OUT / analog cross-check) — removed; broken wire caught by a pull-down and FR-11.12
  - >-
      FR-11.9 v0.9 (Must: LED-off/LED-on subtraction for both sensors) — May, rear only; HW-201 LEDs are always on (FR-11.17)
  - >-
      FR-8.1–8.4 v0.6 (Should/May, later phase) — rewritten as §8.2 v0.7
  - >-
      Phase 5 (supply counters / print limit) — counters in Phase 2, no print limit
  - >-
      §17.5 v0.6 L-Q1…L-Q10, S1…S9 — reduced to L-Q1…L-Q4, S1…S5
  - >-
      FR-12.1 v0.3 (panel shows the full CUPS error text) — short text on the panel, full text on the web UI (FR-12b.3)
  - >-
      FR-12.2 v0.3 (panel must show IR information) — now May (FR-12.8); IR information shown on the web UI
  - >-
      FR-6.2 v0.2 (photos keep working while a print runs) — print screen stays up (FR-7.14)
  - >-
      FR-5.7 (fallback HANDED_OVER) — no booth without ESP32 unit (itself superseded by v0.16)
  - >-
      FR-5.8 (queue position) — no print queue (FR-6.1)
  - >-
      FR-6.3 (keep queued jobs) — no print queue
  - >-
      FR-6.5 (unit disconnect never blocks) — replaced by OD1
  - >-
      FR-6.6 (sensor error blocks) — IR reports are information (FR-5.10, FR-6.13)
  - >-
      FR-6.7 (accept prints while printing) — one print at a time (FR-6.1)
  - >-
      FR-7.7 v0.1 ("do not press the printer button") — pressing it is the only fix (A4)
  - >-
      FR-10.3 v0.1, FR-10.4 (CUPS-only fallback stages) — replaced by OD1
  - >-
      NFR-12.2 (some mechanism re-enables the queue) — booth reconciliation (FR-6.4, FR-6.11)
  - >-
      FR-13.x → FR-14.x (renumbered with the new §12)
open_decisions: none open
related_test_baseline: P-1 2026-11-26 (pre-bench, §17.3.1); B-1 2026-11-27 (jobs 125–129, §17.3.2); V-2 2026-11-28 (§17.5 on 49b09a94, 76d76e36^ and booth in GitHub Actions, runs 46137659133 and 46139977667, §17.5.1); E-1 first event (acceptance.md → E-1; E-Q1 answered in part, repeat at the next event)
```

## Related

- `fsd-esp32-v0.15.md` — this FSD's previous version, with the ESP32 sensor unit and operator panel (frozen)
- photobooth-setup: `event-2026-11-22-findings.md`, `paper-ink-counter.md`, `native/setup-printer.sh`, `native/selphy-autoresume.sh`, `cups/entrypoint.sh`
- This fork: `api/print.php`, `src/Service/PrintManagerService.php` (current print path, for reference only); `api/printLimit.php`, `api/printDB.php`, `api/admin.php`, `assets/js/core.js`, `assets/js/tools.js` (print limit, auto-print; §17.5); `login/menu.php`, `lib/boot.php` (§12b); `testing/`, `testing/bench/cups-poll-test.sh`, `.github/workflows/` (tests, §17)
- Gutenprint source: `src/cups/backend_common.c` (`FAST_RETURN`), `src/cups/backend_canonselphyneo.c` (CP1300 status loop)
