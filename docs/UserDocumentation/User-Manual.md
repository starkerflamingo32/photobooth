# Photobooth Booth — User Manual

How to set up and run the booth at an event. Human procedures, present-state. The FSD
([`../Functionality/fsd.md`](../Functionality/fsd.md)) says what the booth does; this manual says how you make it do
it.

**Status (2026-12-05): the booth print stack is installed on the event laptop** (FSD v0.56, with mail alerts to a
recipient of your choice) and accepted on the real booth (acceptance runs A-1 to A-6); the first event with it is next.

## Contents

1. What you need
2. Installation
3. Booth Wi-Fi
4. At an event
5. Printer errors
6. Recovery
7. After the event: what was printed

Separate: [Keeping the booth laptop up to date](Laptop-Updates.md) — Debian updates, the pinned print stack,
booth software and firmware.

## 1. What you need

- Event laptop (Acer Switch 3) with the booth installed natively
- DSLR camera on USB
- Canon SELPHY CP1300 on USB, with postcard-size paper tray and ink cassette, plus spare paper and cassettes
- The booth router, providing the booth Wi-Fi
- A staff phone with a current browser (no app needed) and the admin login

## 2. Installation

Installation is done with the private `photobooth-setup` repository:

- Development and testing in a VM: its `README.md` (Docker test stack).
- The event laptop: its `native-setup-plan.md` for Photobooth itself, then the print stack as below.

### The print stack on the event laptop

The exact commands are in one place, the file `LAPTOP.md` of the photobooth-setup repository (checked
automatically against the install scripts and the laptop itself); copy them from there as they are:

- First installation on a laptop: `LAPTOP.md` → "First installation on a new laptop". In short: the printer setup
  (CUPS, Gutenprint, the `selphy` queue, `FAST_RETURN 0`), the two sudoers files **installed by hand** (they
  give the print service its five fixed root commands and the touch lock its on/off and button commands, nothing
  else), then `install-booth.sh`. That one switches Photobooth to the booth fork, rebuilds it (several minutes),
  and starts the print service `booth-printd`. It saves `config/` to `/var/backups/photobooth-config/` (readable
  by root only) first, moves old config copies (`*.bak*`) out of the web folder to there, and stops if the
  Photobooth folder has local changes. It also sets up the web server so that the configuration, its copies,
  the source code and folder listings are never handed out to the network. If it stops with "local changes" and
  the listed files are only ones the previous install's build rewrote (formatting), the FORCE variant (`LAPTOP.md`
  → "Install or update the booth software") resets only files the fork tracks; settings, photos and your own
  files in the Photobooth folder stay. Its `--check` must say `ok` on every line; a `MISSING` line names what to fix.
- Turn on the admin login in the admin panel, with a password, if it is not on yet.
- Kiosk: the kiosk account (`photobooth_user`, no admin rights) gets its own copy of the kiosk files
  (`LAPTOP.md` → "Kiosk files for the kiosk user"). It installs the kiosk (Ctrl+Alt+P) and keeps the desktop
  from taking the camera; without that, photos and the live view fail with "Could not claim the USB device" in
  Photobooth's log.
- Open `http://<laptop address>/printer/` on the phone, log in, print a test photo and watch it on the phone.

When something is wrong with the print service (is it running, its last messages, restart it; a copy in
progress waits for the staff's decision after a restart): `LAPTOP.md` → "Print service problems".

Printer check after any installation or CUPS update: `FAST_RETURN 0` must be set in `/etc/cups/cups-files.conf`
(`LAPTOP.md` → "Print stack (pinned: never update it)", last command). A `SetEnv` line in `cupsd.conf` is ignored by CUPS 2.4.

`selphy-autoresume` stays disabled; it re-enables the printer queue on its own and causes duplicate prints.

## 3. Booth Wi-Fi

- The booth Wi-Fi uses WPA2 or WPA3.
- Only staff know the Wi-Fi password. Guests are never given it, and it is never shown on a booth screen, in a QR
  code, in the gallery or on a label.
- Only the booth laptop and the operator phone join the booth Wi-Fi.
- The label inside the booth carries the address of the login page, not the Wi-Fi password.

## 4. At an event

1. Set up the printer: paper tray and ink cassette in, printer on, USB connected.
2. Switch on the booth router.
3. On the phone, join the booth Wi-Fi, open the address on the label, log in with the admin login and open
   **Drucker** in the menu. One login lasts the whole event.
4. Enter the paper and ink counts after loading the printer (defaults offered: 18 sheets, 56 prints).
5. Guests print. The phone shows each print as it runs.
6. When a printer error appears, the phone shows the error, what to do about it, and what the printer reported.
   Fix the printer at the back. After a paper or ink fix the printer usually prints the held photo by itself;
   after a power cycle it does not. Then confirm on the phone: **Foto ist da** or **Foto fehlt**. The booth
   continues by itself.

Without the phone or Wi-Fi, the same printer page opens on the booth laptop: admin login → menu → **Drucker**; or use
standalone mode (below).

The menu has two pages for the event: **Drucker** (`/printer/`) is only the printer; **Quick Settings**
(`/quick-settings/`) has the printer and everything else. A decision or count entered on one shows on the other.

### Quick Settings (FSD §12c, v0.103)

**Quick Settings** in the menu opens it: everything needed at the event on one page, made for the phone. On an iPhone,
Safari → Teilen → **Zum Home-Bildschirm** puts it next to the other apps.

**At the top, on every tab**: one line that says **Alles in Ordnung** (green) or the most urgent problem (amber or
red), what the booth screen shows right now, and printer, paper/ink, power and internet. When a print needs your
decision, its card is at the top of every tab.

| Tab | What is there |
|---|---|
| **Übersicht** | **Booth pausieren**, photos and prints since the event start (since midnight outside an event), Event-Check, latest events |
| **Drucker** | the current print, paper and ink counts, print switches, copies, threshold, print list |
| **Aufnahme** | photo and collage on/off, frame, countdown, trigger buttons, screensaver, how long the result screen stays |
| **Teilen** | QR codes, mail, original photo, uploads, USB copy; how many uploads and mails wait |
| **System** | power, internet, disk, camera, alarms (sound, push, mail), **Zurück auf Event-Start**, help actions, log |

**Settings are safe while guests use the booth.** A change waits until the booth is idle on its start screen, or until
a guest starts the next photo, also from a result screen somebody left open: the booth loads the change and then starts
that photo by itself. The row says **Wartet auf nächstes Foto**, then **Aktiv seit hh:mm**. Two switches act at once:
**Drucken erlauben** and **E-Mail aktivieren** (off).

- **Drucken erlauben** off stops every new print, from the result screen and the gallery; a running print finishes.
  **Drucken von Ergebnisseite** and **von Galerie** only show or hide the button there.
- **Booth pausieren**: guests see **Gleich geht’s weiter** after the current photo, until **Weiter**. It survives a
  restart.
- **Event-Check**: green or red for camera, printer, paper and ink, internet, mail account, uploads, disk space and
  power. A test photo (deleted at once) and a test print run only when switched on for that check. The check reads
  whether the devices are connected; only the test photo and the test print prove that they work.
- **Zurück auf Event-Start** puts all settings of this page back to how they were at `booth-mode event`.
- **Hilfe bei Störungen**: reload the booth page, restart the print service, restart or shut down the laptop. All are
  refused while a photo is being printed. After **Herunterfahren** the laptop can only be switched on by hand.
- **Booth-Bildschirm antwortet nicht**: the booth page has not reported for 15 s. Try **Booth-Seite neu laden**, then
  **Neustart**. Waiting changes can be applied with **Trotzdem anwenden**.

**Alarm sound and push messages** (FSD v0.100), tab **System**, **Alarme**: for a printer error, a print waiting for your
decision, paper or ink low or empty, a power cut (event mode), a booth screen that does not answer and a missing camera.
Once per problem, not again while it lasts.

- **Alarmton am Laptop**: the laptop plays it at full volume, whatever volume is set.
- **Push-Nachrichten**: on the phone, also when it is locked, with the free app **ntfy**. The message names only the
  problem, never a photo or guest. Set up once: install the push server on the laptop (photobooth-setup `LAPTOP.md`,
  "Push messages and alarm sound"); it prints a server address and a topic. Treat the topic like a password.
  - **iPhone**: in the ntfy app, Settings → **Default server** = the printed address, exactly as printed. Then add the
    topic. Laptop and phone both need internet, because only Apple can wake the app; without internet use the sound.
  - **Android** (spare): add the topic with **Use another server** = the printed address, allow it to run in the
    background. Works in the booth Wi-Fi without internet. If the address is not found, use the laptop's IP address
    instead of `debian.local`.
- **Kein Push-Dienst auf dem Laptop eingerichtet**: the push server is not installed; the sound works without it.

**Standalone mode** (FSD §12d, v0.99): printer problems without a phone, at the booth screen.

1. Once: admin panel → **Login** → **Personal-PIN**, exactly 6 digits. It is never shown again; a new one replaces it.
2. In **Quick Settings**, tab **Übersicht**, section **Booth**: switch on **Standalone-Modus**.
3. When paper or ink runs out during a print, the booth screen shows **Personal** at the bottom right. Tap it, enter the
   PIN, fix the printer, enter the new count (**Papier nachgefüllt** or **Farbkassette gewechselt**), then
   **Foto ist da** or **Foto fehlt**, with the same questions as on the phone. The booth goes on by itself.

The PIN opens only this problem, no settings. After 5 wrong PINs the number pad is locked for 5 minutes. It closes after
60 seconds without a touch. The phone keeps working; whoever decides first wins.

When the phone loses the booth, the page says **Keine Verbindung zur Booth** and all its controls are off.

### Power cut (event mode, FSD FR-16b.17–16b.18, v0.92)

If the laptop runs on battery for 2 min, the booth screen turns red: **Stromausfall – Bitte Stromversorgung
wiederherstellen**, with a countdown and the battery level. Guests cannot use the booth meanwhile; the printer and
admin pages stay normal. Plug the power back in: the booth is back within about 10 s. Shorter cuts are ignored.
After 15 min on battery, or at once below 20 % battery, the laptop shuts down; press the power button to start it
again. No mail is sent (the LTE router has no UPS). Every cut is in `/var/log/booth-mode.log`.

### Photo upload to a WebDAV server (FSD §8f, v0.88)

Besides the FTP upload, every new photo can go to a WebDAV server (Nextcloud, ownCloud, a NAS, a webspace).
Only the photo is uploaded: no thumbnail and no gallery page; downloads and any gallery are the web server's job.
Admin panel in the **advanced** view → **WebDAV-Server**:

- **Server-URL**: the full WebDAV address with its path, e.g. `https://cloud.example.com/remote.php/dav/files/booth/`
  (Nextcloud: *Files → Settings → WebDAV*). Username and password as for that account (for Nextcloud an app
  password).
- **Verbindung testen** checks the address and login as entered, before saving.
- **Ordner**: the folder below the Server-URL the photos go to, with as many levels as needed, e.g.
  `2026/hochzeit-anna`. Each level is turned into a slug (`Hochzeit Anna` → `hochzeit-anna`); empty = straight into
  the Server-URL's folder. Missing folders are created. Change it per event.
- **WebDAV-Upload für den QR-Code verwenden**: the QR code then points to the photo: **Webseite** + Ordner + file
  name. Webseite is the public address of the Server-URL's folder, e.g. a webspace's download script
  `https://example.de/photo.php?f=` → QR `https://example.de/photo.php?f=2026/hochzeit-anna/<photo>.jpg`. A `/` is
  added after the Webseite only when it ends in neither `/` nor `=`. Only one of FTP and WebDAV can feed the QR code:
  switching one on switches the other off.
- **Bild auf dem WebDAV-Server löschen…**: deleting a photo in the booth deletes it on the server too.

Versions before FSD v0.88 had the settings Basisordner, Titel, URL-Vorlage and "Eine Webseite im WebDAV-Ordner
erstellen": they are gone, and their old values are not used. Enter **Ordner** again after the update.

FTP and WebDAV are independent; with both on, each photo goes to both. If the WebDAV server is unreachable or refuses
the login, guests still get their photo: the booth waits at most about 30 seconds and writes an error naming the photo
to the main log (admin panel → debug → log).

## 5. Printer errors

For every printer error the phone (and the printer page on the laptop) shows a staff hint saying what to do, with
the printer's own message. The hints are listed in FSD Appendix B. The booth screen shows the guest only the short
error heading, no hints and no paper/ink warnings (FSD v0.49, on branch `booth-screen` until merged).

When the printer starts printing the held photo again after the fix, the booth screen shows **Foto wird gedruckt**
while the phone still shows the error and its buttons. Wait until the photo is out, then confirm on the phone (with
**Automatisch fortsetzen** on, the booth usually confirms by itself).

After **Papierstau** or **Problem mit der Farbkassette** the booth never prints again by itself, even with
**Automatisch fortsetzen** on: switch the printer off and on (also with the cassette still stuck), clear it, and only
then confirm **Foto fehlt** on the phone. The photo is then printed again.

**Drucker nicht verbunden** (USB cable pulled or the printer switched off while it prints): plug the cable back in or
switch the printer on, then look at the printer. The SELPHY often finishes the photo without the cable. The booth
never decides this error by itself, even with **Automatisch fortsetzen** on, and holds the queue until you do:
**Foto ist da** if a complete photo came out, **Foto fehlt** if not (the booth then prints it again).

### Mail alerts (FSD §8c, approved v0.56)

The booth can send a mail about printer problems to an address of your choice, so staff hear about them away from the
booth: a printer error, a copy waiting for a decision, the print queue stopped by a printer error, and paper or ink
running low or empty by the counter.

**Set-up** (once): admin panel → **E-Mail**: SMTP server, port, security (tls or ssl), user name, password and the
sender address — the same settings that send photos by mail. The alerts go from that sender address to the
recipient set on the printer page, or to the sender address itself while none is set. The printer page shows where they go: **E-Mail an …**, with
**(Absenderadresse)** while no recipient is set. If it says **E-Mail nicht eingerichtet**, the server or sender is
missing or still the example value.

**Port and security** must match: port **587** with **tls** (works with IONOS/1&1) or port **465** with **ssl**.
Port 465 with tls fails after a few seconds with an empty error.

**Backup account for guest mails** (FSD §8e, v0.94): admin panel → **E-Mail** → **Ersatzkonto für Gast-Mails**. Fill in
the second account and switch on **Ersatzkonto für Gast-Mails verwenden**. When the main account cannot send a photo
mail (send limit reached, login refused, mail server not reachable, any other error), the booth sends it through the
backup account at once; the guest only sees **E-Mail gesendet**. For the next **15 minutes** all mails go straight to
the backup account; the first mail after that tries the main account again. Saving the admin panel ends the 15 minutes.
Not used when the guest's address does not exist, or without internet. Printer alerts use it too, after the admin
account and the guest account. Use an account at another provider, so both do not fail together.

*Check it before an event:* note the main account's password, enter a wrong one, save, and send yourself a photo mail.
It must arrive from the backup account's address. Then put the right password back, save, and send another one: it comes
from the main account again. If an account
fails at an event, the main log has a line **photo mail: account failed** with the mail server's answer.

**Photo mail text**: the text field in the admin panel is one line; a typed `\n` appears as `\n` in the guest's
mail. For line breaks, turn on HTML mail and write `<br>`, and set the alternative text to a one-line version.

**Photo mail attachments** (FSD §8d, approved v0.58): the guest gets the framed photo (`20260101_120000.jpg`) and
the original without frame (`20260101_120000-original.jpg`), taken from the tmp folder — so keep **Pictures → Keep
original images in tmp folder** on. Switch: admin panel → **E-Mail** → **Original-Foto zusätzlich anhängen** (on by
default); off sends the framed photo only, as before. Without an original (deleted, or kept-originals was off) only
the framed photo goes out; the guest sees no error. At JPEG quality 85 a mail with both is about 3–4 MB.

**Photo mail dialog** (FSD §8e, v0.60): after **Senden** a dark layer with a turning circle and
**E-Mail wird gesendet …** covers the dialog; until the answer nothing in the dialog reacts (no second send, no
close). A sent mail shows a check mark and **E-Mail gesendet** for 2 s, then the dialog closes by itself. A refused
send keeps the address in the field and says why, in German: **Bitte E-Mail-Adresse eingeben**, **Ungültige
E-Mail-Adresse – bitte prüfen**, **Zu viele E-Mails – bitte in einer Minute noch einmal versuchen** (upstream
allows 10 sends per minute per browser) or **E-Mail konnte nicht gesendet werden – bitte später noch einmal
versuchen** (the mail server refused, e.g. the provider's send limit, or did not answer within 30 s). The real
reason is in upstream's main log.

**After a mail or a print** (admin panel, v0.60):

| Switch | Section | Default | On | Off |
|---|---|---|---|---|
| Nach dem Senden auf der Fotoansicht bleiben | E-Mail | on | the guest stays on the photo view | the booth goes to the start screen |
| E-Mail-Knopf nach dem Senden ausblenden | E-Mail | on | that photo view has no mail button any more (no second mail by mistake; the next photo and the gallery have it) | the guest can send the photo again, e.g. to another address |
| Nach dem Druck zur Fotoansicht zurückkehren | Drucken | off | after **Fertig** the booth shows the photo again | the start screen, as before |
| Drucken-Knopf nach dem Druck ausblenden | Drucken | on | the photo view shown again has no print button (no double print by mistake) | the guest can print the photo again |

The hidden print or mail button comes back with the next photo; the print key does not print while the print
button is hidden, and staff can still print and mail from the gallery. A mail sent from the gallery leaves the gallery open, and a print from the
gallery (or a print whose page was reloaded) still ends on the start screen. Upstream's return to the start screen
(**Pictures → time to live**) counts again from the moment the photo view comes back.

**Recipient**: printer page → **Empfänger ändern**, enter the address, **Speichern**. An empty field means the
sender address again. A mistyped address is refused with **Ungültige E-Mail-Adresse**. The new recipient also gets
the alerts still waiting to be sent. Guests never see this address: it is only on the printer page, behind the admin
login, and never in a photo mail.

**On the printer page**: **E-Mail bei Druckerproblemen: an / aus** (on by default). Below it:
**Zuletzt gesendet** (the last alert that went out), **Nicht gesendet: n – neuer Versuch hh:mm:ss** with the mail
server's error while alerts wait.

**What a mail says**: the subject is the text the phone shows (for example *Photobooth: Farbkassette fehlt*). The
body says what to do, the printer's own message, the photo and copy, the time and both counts. Mails about the
counter (*Papier fast leer – noch 3 Blatt*, *Papier laut Zähler leer – bitte nachfüllen*) come from the booth's own
count, not from the printer, and ask you to enter the new count after refilling; a mail about a printer error quotes
the printer's message. Decide on the printer page, not in the mail.

**Threshold and mail switches** (FSD v0.103: on the printer page under **Einstellungen ▸** at the bottom; in **Quick
Settings** the threshold on the tab **Drucker**, the mail switches on the tab **System** under **Alarme**):

- **Warnung „fast leer“ ab n (Papier und Farbe)** — **Ändern**, enter a whole number from 2 to 60, **Speichern**
  (3 until changed; one value for paper and ink). The warning on the printer page and the *fast leer* mail start at
  that count. Anything else is refused with **Ungültiger Wert – bitte 2 bis 60 eingeben**.
- **E-Mail bei fast leer: an / aus** — off: no *fast leer* mail. The warning on the printer page stays.
- **E-Mail bei letztem Blatt / Druck: an / aus** — at a count of 1 the booth sends *Papier – nur noch 1 Blatt* /
  *Farbkassette – nur noch 1 Druck* (no *fast leer* mail at 1); off: none.

The *laut Zähler leer* mail at 0 does not depend on these switches; **E-Mail bei Druckerproblemen: aus** still turns
every mail off. Settings are kept across a restart.

**Only current mails**: one mail per problem, none while it lasts and none when it is over. Without internet the
alerts wait and are tried again every 30 seconds. A waiting alert is dropped as soon as its problem is over (the copy
decided, the queue released, the count refilled), after 15 minutes at the latest; at most 10 wait. A mail that goes
out more than a minute late starts with **Gesendet verspätet um hh:mm:ss**. Mail never holds up a print. Every mail is logged in `print.log` (`mail-queued`, `mail-sent`, `mail-failed`, `mail-dropped`,
`mail-skipped`).

## 6. Recovery

| Problem | What to do |
|---|---|
| The print screen waits for staff | Open `/printer/` on the phone and decide (chapter 5). The booth never resends a photo on its own unless **Automatisch fortsetzen** is on and the printer's answers are clear. |
| "Druckwarteschlange angehalten" with no photo waiting | **Warteschlange freigeben** on the printer page, then **Bestätigen**. Jobs still in the queue are deleted, so nothing old prints later. |
| The printer page shows nothing or does not update | Over ssh: `systemctl status booth-printd`; if it is not running, `sudo systemctl restart booth-printd`. A copy that was printing waits for your decision afterwards. |
| The touchscreen does not react on the booth page | Press the laptop's volume-up button: touch is on for 3 minutes. Over ssh: `sudo booth-touch hold 600` (10 minutes). Restart the kiosk with Ctrl+Alt+P (USB keyboard). |
| An update broke the booth | Install the previous fork commit again: `cd ~/photobooth-setup && sudo BOOTH_REF=<commit> ./native/install-booth.sh`. The configuration before each install is in `/var/backups/photobooth-config/`. See [Laptop-Updates.md](Laptop-Updates.md). |
| No alert mails arrive | Printer page: is **E-Mail bei Druckerproblemen** on, does it show **E-Mail an …**? **Fehler: …** shows the mail server's answer; fix the settings in the admin panel → **E-Mail**. Alerts are dropped once the problem is over, or after 15 minutes. |
| The screen says "email sent" but the guest gets no photo mail | The mail server accepted it; the guest's provider refused it later. The refusal ("Mail delivery failed") arrives in the sender's inbox and names the reason. Gmail refuses mail without a DKIM signature (`5.7.30`): the sender account must sign its mails (check: Gmail → "Original anzeigen" shows DKIM PASS). Otherwise check the address typed and the guest's spam folder. |
| `install-booth.sh` stopped with "could not fetch" | Nothing changed, the booth still runs. Fix the network and run it again. |

## 7. After the event: what was printed

The booth logs every print in `data/booth-print/print.log` in the Photobooth folder, one JSON
object per line, and keeps it across restarts. Count from that file alone (in the Photobooth folder,
`/var/www/html` on the laptop; the recipe below is run as written by the test T-14-b on every test run):

- **requested**: the `copies` of every line with `"event":"request"`
- **printed**: every line with `"to":"DONE"` (a copy finished: CUPS reported it complete, or staff confirmed
  **Foto ist da**)
- **failed**: every **Foto fehlt** decision (`"event":"decision"`, `"decision":"foto-fehlt"`: the photo did not
  come out and was sent again) plus every copy that ended `"to":"CANCELLED"`

```sh
jq -s '{requested: (map(select(.event=="request").copies) | add),
        printed: (map(select(.to=="DONE")) | length),
        failed: ((map(select(.event=="decision" and .decision=="foto-fehlt")) | length)
                 + (map(select(.to=="CANCELLED")) | length))}' data/booth-print/print.log
```

The printer page's request list shows the same counts per request until the next restart.

### Deleting the photos

Save the photos first (`booth-mode end-event` copies them to a USB drive). Then in the admin panel, section
**Zurücksetzen**: switch on "Bilder und Videos löschen" (and, if wanted, the mail address and print database
switches), then press the **Zurücksetzen** button and confirm. "Speichern" deletes nothing. Leave "Standardeinstellungen
für Photobooth wiederherstellen" off: it deletes the whole configuration. The reset does not reach the booth's own
folders and the kiosk browser's cache, which still hold photo copies; remove those with the commands in
photobooth-setup's `LAPTOP.md`, section "After the event: photo copies the admin reset leaves". The print
statistics above come from `print.log`, which that section empties: count first.
