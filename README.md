# Photobooth for the Canon SELPHY CP1300 — booth fork

Fork of [PhotoboothProject/photobooth](https://github.com/PhotoboothProject/photobooth) for one specific photo
booth: a DSLR and a Canon SELPHY CP1300 on an event laptop, run by staff with a phone. The fork adds a
**print stack** so that every requested photo is printed exactly once, only one print runs at a time, and the screen
tells guests and staff what the printer is really doing. Everything else (taking photos, filters, collages, gallery,
QR codes, admin panel) is upstream Photobooth, unchanged.

The work lives on the **`booth`** branch. Upstream `dev` (49b09a94) is merged in; the fork's changes are additions
under the paths below.

## Why

With upstream Photobooth and plain CUPS, a print counts as done as soon as CUPS has the job. The SELPHY's
Gutenprint backend leaves early, so paper and ink errors never reach the booth: guests see "success" while the
queue is stopped, and re-enabling the queue can print a photo twice. The full problem statement is in the FSD
(§1.1).

## What the fork adds

- **Print service `booth-printd`** (`bin/booth-printd`, `src/Booth/Print/`): a long-running PHP process next to the
  web server. It sends each copy to CUPS, follows it through the printer's stages (feeding, yellow, magenta, cyan,
  laminate), gates new print requests while one runs, and after a printer error reconciles the held CUPS job with
  the staff's decision, so no photo is lost or duplicated, also across restarts.
- **Guest print screen** (`assets/js/booth-print.js`): only what the guest needs — the real stage, the copy count,
  a loading circle while it prints, a drawn check mark at "Fertig", and a short German text for every printer
  error. Staff hints, raw printer messages and counter warnings are on the printer status page.
- **Printer status page for staff** (`/printer/`, `assets/js/booth-printer.js`, admin login): the current copy,
  the printer's own status answers as evidence, the decisions "Foto ist da" / "Foto fehlt" / "Behoben – nochmal
  drucken", automatic resume on clean evidence, queue release, paper and ink counters, and the list of requests.
- **Quick Settings for staff** (`/quick-settings/`, `assets/js/booth-panel.js`, admin login): the same printer
  functions plus the state of the booth and the settings needed during an event, in five tabs for the phone.
- **Print image** (`bin/booth-print-image`): every photo is prepared at the SELPHY's native 1248 × 1871 px at
  300 dpi before it is sent.
- **Log** of every print event with time, job, copy and source, for counting after an event.

German is the only language of the booth's own texts.

## Status

| Phase | | |
|---|---|---|
| 1 | Virtual test setup: simulated SELPHY, browser roles, CI | done |
| 2 | Print stack, guest print screen, staff page, counters, print image | done (tested in simulation) |
| 3 | Bench session on the real printer | done |
| 4 | Install on the event laptop, acceptance on the real booth | done — installed 2026-11-29, acceptance runs A-1 to A-6 until 2026-12-05 |
| 5 | First event with the print stack | next |

The event laptop runs FSD v0.56 (with mail alerts about printer problems, to a recipient set on the printer page).
Of the FSD's 170 Must/Should requirements, 165 have passing tests (unit,
integration, e2e and real-printer checks) and none fail. Still open, by the owner's decision not blocking the
first event: the checks that need the event router and the photo hosting (booth Wi-Fi security, QR codes, no
access from the internet), one CI set-up test, and the check mark's animation on the laptop, which looks more like
a jump than a drawing (finding F-A4-2, after event 1). Details: the
[acceptance record](docs/Method/project/acceptance.md) and the test plan.

## Documentation

The fork's documentation has three planes; [`docs/00-Overview.md`](docs/00-Overview.md) explains them.

| Question | Document |
|---|---|
| What must be true? | [`docs/Functionality/fsd.md`](docs/Functionality/fsd.md): requirements, state model, verification contracts, German texts (Appendices B, C) |
| How is it built and tested? | [`docs/Method/`](docs/Method/): workflow, standards, [booth code](docs/Method/project/booth.md), [test infrastructure](docs/Method/project/test-infrastructure.md) |
| How do I run it at an event? | [`docs/UserDocumentation/User-Manual.md`](docs/UserDocumentation/User-Manual.md) |
| How do I keep the laptop up to date? | [`docs/UserDocumentation/Laptop-Updates.md`](docs/UserDocumentation/Laptop-Updates.md) (the print stack is pinned) |
| What happened on the real booth? | [`docs/Method/project/acceptance.md`](docs/Method/project/acceptance.md): acceptance runs and findings |

The rest of `docs/` is upstream's own documentation, left as upstream ships it.

## Tests

- **Unit:** PHPUnit for `src/Booth/` (`tests/Unit/Booth/`), Python for the print image (`testing/unit/`).
- **Integration and end-to-end:** a Docker test stack with real CUPS, a simulated SELPHY backend and Playwright
  browser roles for the booth screen and staff phones: `testing/run.sh test integration`, `testing/run.sh test e2e`.
- **Test plan:** [`testing/test-plan.yaml`](testing/test-plan.yaml), one entry per FSD contract, with status from
  real runs (`testing/tools/test_plan.py`).
- **CI:** `.github/workflows/ci.yml` (lint, static analysis, unit tests) and `e2e.yml` (integration and e2e suites)
  on every push to `booth` (and by hand on other branches).

The test stack builds on the booth's deployment repository, `photobooth-setup` (private), at the commit pinned in
`testing/setup-ref`; CI reads it with the `PHOTOBOOTH_SETUP_TOKEN` secret.

## Deployment

Not through upstream's installer. `photobooth-setup` installs this fork: as a Docker stack for development (the
print service runs next to the web server in the Photobooth container) and natively on the event laptop with
`native/install-booth.sh` — the fork at a pinned commit, the print service as a systemd unit with its fixed sudo
lines, the web server rules, and CUPS, cups-filters and Gutenprint at pinned versions (FSD NFR-13.5). The laptop's
kiosk, touchscreen lock and data saver are also in `photobooth-setup`.

## Upstream Photobooth

Photobooth is a web interface for photo booths on Linux and Windows, started by Andre Rinas and continued by
Andreas Blaesius and the community. Its features, supported cameras, installation and FAQ are documented at
[photoboothproject.github.io](https://photoboothproject.github.io) and in the
[upstream README](https://github.com/PhotoboothProject/photobooth#readme). Questions about upstream features
belong there, not in this fork.

### Security

Photobooth is not hardened against any kind of _targeted_ attacks.
It uses user defined commands for tasks like taking photos and is allowed to replace its own files for easy updating.
Because of this it's not advised to operate Photobooth in an untrusted network and
**you should absolutely not make Photobooth accessible through the internet without heavy modifications!**

### License

Photobooth source is licensed under the MIT license.

Once build, Photobooth incorporates several parts and optimizations that are covered by a different license which could apply to Photobooth as well.
All dependencies include their respective LICENSE files.

### Upstream contributors

-   [dimsemenov](https://github.com/dimsemenov/photoswipe)
-   [t0k4rt](https://github.com/t0k4rt/phpqrcode)
-   [nihilor](https://github.com/nihilor/photobooth)
-   [vrs01](https://github.com/vrs01)
-   [F4bsi](https://github.com/F4bsi)
-   [got-x](https://github.com/got-x)
-   [RaphaelKunis](https://github.com/RaphaelKunis)
-   [andi34](https://github.com/andi34)
-   [Norman-Sch](https://github.com/Norman-Sch)
-   [marcogracklauer](https://github.com/marcogracklauer)
-   [dnks23](https://github.com/dnks23)
-   [tobiashaas](https://github.com/tobiashaas)
-   Martin Kaiser-Kaplaner
-   [MoJou90](https://github.com/MoJou90)
-   [Reinhard Reberning](https://www.reinhard-rebernig.at/website/websites/fotokasterl)
-   [Steffen Musch](https://github.com/Nie-Oh)
-   [flighter18](https://github.com/flighter18)
-   [thymon13](https://github.com/thymon13)
-   [vdubuk](https://github.com/vdubuk)
-   [msmedien](https://github.com/msmedien)
-   [sualko](https://github.com/sualko)
-   [rawbertp](https://github.com/rawbertp)
-   [jacques42](https://github.com/jacques42)
-   [poldixd](https://github.com/poldixd)
-   [TheVaan](https://github.com/TheVaan)
-   [Andreas Remdt](https://andreasremdt.com)
-   [philippselle](https://github.com/philippselle)
-   [Natalie Stroud](https://github.com/stroudn1)
-   [jarettrude](https://github.com/jarettrude)
-   [alzo425](https://github.com/alzo425)
-   [KH404](https://github.com/KH404)
-   [joiyco](https://github.com/joiyco)
-   [EccoB](https://github.com/EccoB)
-   [couz74](https://github.com/couz74)
-   [thatonedude3470](https://github.com/thatonedude3470)
-   [Christian Tarne](https://github.com/Metropo)
-   [DeNeD1](https://github.com/DeNeD1)
-   [DIY89](https://github.com/DIY89)
-   [mhellmeier](https://github.com/mhellmeier)
-   [Uwe Pieper](https://github.com/up-87)
-   [s-dinda](https://github.com/s-dinda)
-   [Moarqi](https://github.com/Moarqi)
-   [kreativmonkey](https://github.com/kreativmonkey)
-   [Khaos66](https://github.com/Khaos66)
-   [DJ DT-Sommer](https://dt-sommer.jimdofree.com)
-   [ledsi](https://github.com/ledsi)
-   [vucubcaquix](https://github.com/vucubcaquix)
-   [Spike-78](https://github.com/Spike-78)
-   [Mathias Fiege](https://www.webpension.de/)
-   [Guillaume Roure](https://github.com/Ippephyx)
-   [Francesco Miccolis](https://github.com/fmiccolis)
