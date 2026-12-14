# Keeping the booth laptop up to date

How to update the software on the event laptop (Acer Switch 3, Debian 12) without breaking the booth. Human
procedure, present state (2026-12-02). Part of the [User Manual](User-Manual.md).

The short version: **update on purpose, by hand, at home, well before an event — never the printing packages.**

## 1. Why updates are manual on this laptop

Automatic updates are switched off on purpose:

- **Data saver** (`~/toggle-datasaver-mode.sh` of `photobooth_admin`) is on. While it is on, the background
  download timers (`apt-daily`, `apt-daily-upgrade`, `fwupd-refresh`) are off, the update services `packagekit`
  and `fwupd` are masked, and the "Software" app does not start in the kiosk account. Nothing downloads or
  installs by itself, at an event or anywhere else.
- **The printing packages are pinned** (FSD NFR-13.5, see §6): an update must never replace them.

So the laptop only changes when you change it. That is safe at events, but it means you have to update it
yourself now and then, mainly for security fixes.

## 2. What is on the laptop and how each part is updated

| Part | Where it comes from | Pinned? | How to update |
|---|---|---|---|
| Debian 12 system, kernel, Chromium, Apache, Python, … | Debian (`bookworm`, `bookworm-security`, `bookworm-updates`) | no | `apt` by hand (§4) |
| **CUPS, cups-filters, Gutenprint** (the print stack) | snapshot.debian.org `20261129T132423Z` | **yes — held** | **not at all** — only through an FSD change (§6) |
| PHP | packages.sury.org | no | comes with `apt` (§4); check the booth afterwards |
| Node.js 20 | deb.nodesource.com | no | comes with `apt`; only used when Photobooth is rebuilt |
| Photobooth (the booth fork) | GitHub fork, commit fixed in photobooth-setup (`BOOTH_REF`) | yes — one commit | `install-booth.sh` (§5) |
| Kiosk, touch lock, volume button | photobooth-setup `native/kiosk/` | with the setup repo | copy + install scripts (§5) |
| Data saver script | photobooth-setup `native/datasaver/` | with the setup repo | copy to `~/` (§5) |
| Firmware (BIOS, touchpad, …) | fwupd / LVFS | — | rarely, by hand (§7) |

## 3. When to update

- **Not in the last days before an event.** Give yourself time for a test print and a fix if something breaks.
- **At home**, on the home Wi-Fi or a cable, not on the LTE router (data volume) and not on weak Wi-Fi
  (a failed download in the middle of an install costs time).
- **Debian updates:** about once a month, and once before the event season.
- **Booth software:** when a new fork commit has passed the full GitHub test run and photobooth-setup points to it.
- One kind of update at a time (first Debian, test; then the booth software, test). If something breaks, you
  know which one did it.

## 4. Debian updates (security fixes)

Log in as `photobooth_admin` (ssh `photobooth`, or on the laptop). Data saver can stay on: `apt` in a terminal
works with it.

```sh
sudo apt update
apt list --upgradable                    # what would change
apt-mark showhold                        # the pinned print stack: must list cups*, libcups2, cups-filters*, gutenprint
sudo apt upgrade
```

- `apt upgrade` skips held packages and says so ("The following packages have been kept back" or held). **That
  is correct. Never run `apt-mark unhold` on them** and never install a CUPS, cups-filters or Gutenprint version
  by name.
- If apt wants to **remove** any of `cups`, `cups-daemon`, `printer-driver-gutenprint`, `libcups2` or anything
  with `cups` in its name: answer **n** and stop. Ask before going on.
- A new kernel (`linux-image-6.1.0-…`) or new `libc6`/`systemd` needs a **reboot**.
- Old kernels pile up (five on the laptop on 2026-12-02). After a successful reboot into the new kernel:
  `sudo apt autoremove` (keeps the running one and one fallback).

Then do the checks in §8.

**Chromium** is updated with the rest. The touch lock recognises the booth window by Chromium's window title
(`Photobooth - Chromium`). If a new Chromium names its window differently, the touchscreen stays locked on the
booth page. Check it after every Chromium update (§8). If it is locked: the volume-up button unlocks it for
3 minutes, and over ssh `sudo booth-touch hold 600` unlocks it for 10 minutes; then tell the developer.

**PHP** (from sury.org) can move to a newer minor version with `apt upgrade`. Photobooth usually does not mind,
but check the booth page, a photo and a print afterwards.

## 5. Booth software updates (Photobooth fork, kiosk, data saver)

Only install a fork commit that photobooth-setup points to; the setup repo moves its pointer (`BOOTH_REF`) only to
commits that passed the full GitHub test run.

```sh
cd ~/photobooth-setup && git pull
sudo ./native/install-booth.sh           # downloads first, then switches and rebuilds (several minutes)
sudo ./native/install-booth.sh --check   # every line ok
```

- The download happens before the booth is stopped: if it fails (weak Wi-Fi), nothing changed — run it again.
- If it stops with "local changes", read the listed files; only `sudo FORCE=1 ./native/install-booth.sh` when
  they are just the build's formatting changes (see the User Manual §2).

**Kiosk files** (only when the setup repo's `native/kiosk/` changed):
copy the folder to `~/photobooth-kiosk/` of `photobooth_user` and of `photobooth_admin`, then as
`photobooth_user` run `./install-kiosk.sh`, and as `photobooth_admin` `sudo ./install-kiosk-system.sh` (it also
has `--check`). If `booth-touch.sudoers` changed, install it by hand as described in the setup repo.

**Data saver script** (only when `native/datasaver/` changed): copy `toggle-datasaver-mode.sh` to `~/` of
`photobooth_admin`, run it and choose "Re-apply" (or turn it off and on again).

## 6. The pinned print stack — leave it alone

The booth prints with exactly the versions the event laptop printed about 120 photos with (FSD NFR-13.5):

| Package set | Version |
|---|---|
| CUPS (all `cups*` packages and `libcups2`) | `2.4.2-3+deb12u9` |
| cups-filters (`cups-filters*`, `libcupsfilters1`, `libfontembed1`) | `1.28.17-3+deb12u2` |
| Gutenprint (`printer-driver-gutenprint`, `libgutenprint-common`, `libgutenprint9`) | `5.3.4.20220624T01008808d602-1` |

Why: the newer CUPS `deb12u10` (security update of 2026-11-29) crashed in the test stack and has never printed on
the real SELPHY; Gutenprint's printer messages are what the booth reads to follow a print, and a different version
may word them differently. The known security holes of `deb12u9` are accepted because CUPS is closed to the network
on the laptop (NFR-15.7).

Check that they are still in place (part of `install-booth.sh --check`, or directly):

```sh
cd ~/photobooth-setup && sudo sh cups/install-print-stack.sh --verify    # ok
apt-mark showhold
```

If they were replaced by accident (wrong version shown), put them back from the fixed snapshot and hold them again:

```sh
cd ~/photobooth-setup && sudo sh cups/install-print-stack.sh
sudo systemctl restart cups booth-printd
grep FAST_RETURN /etc/cups/cups-files.conf   # SetEnv FAST_RETURN 0
```

**Moving to a newer print stack** is never done on the laptop alone. It is an FSD change: the developer changes
NFR-13.5 and `cups/install-print-stack.sh`, runs the full test suite against the new versions, and only then the
laptop installs it, followed by real test prints (the bench checks of FSD §17.4). Typical reason: a security fix
that matters even with CUPS closed to the network, or Debian 12 reaching its end of support (June 2028).

## 7. Firmware (rarely)

BIOS and device firmware come through `fwupd`, which data saver masks. Only update firmware if a vendor fix is
needed, at home, on mains power:

1. Turn data saver off (`~/toggle-datasaver-mode.sh` → 1).
2. `fwupdmgr refresh && fwupdmgr get-updates`, then `fwupdmgr update` if something useful is listed.
3. Reboot, then turn data saver on again.

## 8. After any update: checks

1. `sudo ./native/install-booth.sh --check` in `~/photobooth-setup`: every line `ok` (print stack versions,
   `FAST_RETURN`, `booth-printd`, web rules).
2. Reboot once if a kernel or system library came with the update.
3. The kiosk starts by itself after the login; on the booth start page the **touchscreen works**; on any other
   page or with the kiosk closed it is locked.
4. Take a photo and **print it**; watch it on the phone's printer page (`/printer/`) up to "Fertig".
5. Set the paper counter on the printer page to the real number of sheets.

If anything fails, don't start an event with it: note what you updated and ask the developer. The previous
configuration is in `/var/backups/photobooth-config/`, and the previous fork commit can be installed again with
`sudo BOOTH_REF=<commit> ./native/install-booth.sh`.

## 9. Going back to the known-good version

The version that ran at the first event is the fallback for every later event: if a newer version is not ready or
misbehaves, install this one again. It is tagged **`known-good-1`** in both repos:

| Part | Version |
|---|---|
| photobooth-setup | `bee326b` (tag `known-good-1`) |
| Photobooth fork (what `bee326b` installs) | `06753aaa`, FSD v0.56 (tag `known-good-1`) |
| Print stack (pinned, §6) | CUPS 2.4.2-3+deb12u9, Gutenprint 5.3.4.20220624T01008808d602-1 |

**Go back** (as `photobooth_admin`, with internet; several minutes):

```sh
cd ~/photobooth-setup
git fetch --tags && git checkout known-good-1   # the setup of that event; it installs fork 06753aaa
sudo ./native/install-booth.sh
sudo ./native/install-booth.sh --check           # every line ok
```

Then run the checks of §8. The admin settings stay as they are: a setting added by a newer version is ignored by
the old one. Kiosk files only need copying again (§5) if `native/kiosk/` differs between the two setup versions
(`git diff known-good-1 main -- native/kiosk` shows it).

**Settings of that event**, if they were changed since: the laptop keeps a copy in `~/known-good-1/` of
`photobooth_admin` (readable only by that user — it holds the mail password): the admin settings
(`config/my.config.inc.php`), frames and themes (`private/`), the start-screen backgrounds, the Chromium policies, the
go2rtc camera config, `cups-files.conf`, the kiosk user's GNOME gesture setting and the package versions. To put back
only the admin settings:

```sh
sudo tar xzf ~/known-good-1/photobooth-local-files.tgz -C /var/www/html config/my.config.inc.php
sudo chown www-data:www-data /var/www/html/config/my.config.inc.php
```

**Back to the newest version** later: `cd ~/photobooth-setup && git checkout main && git pull`, then §5.
