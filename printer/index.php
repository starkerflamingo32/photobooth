<?php

// Printer status page (FSD §12b): the operator's view of the current print
// and their decisions, on the phone or on the booth laptop (FR-12b.20).
// Same access rule as the admin panel (admin_boot.php, FR-12b.2).

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Service\AssetService;
use Photobooth\Utility\PathUtility;

$assetService = AssetService::getInstance();
$boothPrinter = [
    'api' => PathUtility::getPublicPath('api/booth'),
    'csrf' => $_SESSION['csrf'],
    'menu' => PathUtility::getPublicPath('login'),
];

?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Drucker</title>
    <link rel="stylesheet" href="<?=$assetService->getUrl('resources/css/booth-printer.css')?>">
</head>
<body>
<main class="bp">
    <header class="bp-head">
        <h1>Drucker</h1>
        <span class="bp-mode" data-bp="mode" hidden></span>
        <a class="bp-btn bp-btn--small" href="<?=htmlspecialchars($boothPrinter['menu'])?>" data-bp="menu">Menü</a>
    </header>

    <div class="bp-banner bp-banner--error" data-bp="offline" hidden>Keine Verbindung zur Booth</div>
    <div class="bp-banner bp-banner--error" data-bp="fast-return" hidden>Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt</div>

    <section class="bp-card" data-bp="current">
        <div class="bp-stage" data-bp="stage">…</div>
        <div class="bp-copies" data-bp="copies" hidden></div>
        <div class="bp-raw" data-bp="raw" hidden></div>
        <div class="bp-hint" data-bp="hint" hidden></div>
        <div class="bp-line" data-bp="queue" hidden>Druckwarteschlange angehalten</div>
        <div class="bp-actions" data-bp="release" hidden>
            <button type="button" class="bp-btn" data-bp="release-btn">Warteschlange freigeben</button>
        </div>
        <div class="bp-confirm" data-bp="release-confirm" hidden>
            <p>Warteschlange freigeben? Aufträge, die noch in der Warteschlange stehen, werden gelöscht.</p>
            <div class="bp-actions">
                <button type="button" class="bp-btn bp-btn--ok" data-bp="release-yes">Bestätigen</button>
                <button type="button" class="bp-btn" data-bp="release-no">Abbrechen</button>
            </div>
        </div>
        <div class="bp-line" data-bp="query" hidden></div>
        <div class="bp-line bp-muted" data-bp="message" hidden></div>
        <div class="bp-banner" data-bp="decided" hidden></div>
    </section>

    <section class="bp-card" data-bp="decide" hidden>
        <div class="bp-actions" data-bp="choices">
            <button type="button" class="bp-btn bp-btn--ok" data-choice="foto-da">Foto ist da</button>
            <button type="button" class="bp-btn bp-btn--warn" data-choice="foto-fehlt">Foto fehlt</button>
            <button type="button" class="bp-btn bp-btn--warn" data-choice="behoben">Behoben – nochmal drucken</button>
        </div>
        <div class="bp-confirm" data-bp="confirm" hidden>
            <p data-bp="confirm-text"></p>
            <div class="bp-actions">
                <button type="button" class="bp-btn bp-btn--ok" data-bp="confirm-yes"></button>
                <button type="button" class="bp-btn" data-bp="confirm-no"></button>
            </div>
        </div>
    </section>

    <section class="bp-card bp-card--ask" data-bp="sheet" hidden>
        <p class="bp-question">Blatt verbraucht?</p>
        <div class="bp-muted" data-bp="sheet-detail"></div>
        <div class="bp-actions bp-actions--row">
            <button type="button" class="bp-btn" data-sheet="yes">Ja</button>
            <button type="button" class="bp-btn" data-sheet="no">Nein</button>
        </div>
    </section>

    <section class="bp-card" data-bp="supplies">
        <h2>Papier und Farbe</h2>
        <div class="bp-count" data-bp="paper">Papier: unbekannt</div>
        <div class="bp-count" data-bp="prints">Farbkassette: unbekannt</div>
        <div class="bp-warn" data-bp="supply-warnings" hidden></div>
        <div class="bp-actions" data-bp="supply-buttons">
            <button type="button" class="bp-btn" data-supply="paper">Papier nachgefüllt</button>
            <button type="button" class="bp-btn" data-supply="prints">Farbkassette gewechselt</button>
        </div>
        <form class="bp-entry" data-bp="entry" hidden>
            <label for="bp-entry-value" data-bp="entry-label"></label>
            <input id="bp-entry-value" data-bp="entry-value" type="number" inputmode="numeric" min="0" max="999" step="1" required>
            <div class="bp-actions">
                <button type="submit" class="bp-btn bp-btn--ok" data-bp="entry-save">Speichern</button>
                <button type="button" class="bp-btn" data-bp="entry-cancel">Abbrechen</button>
            </div>
        </form>
    </section>

    <section class="bp-card" data-bp="evidence-card" hidden>
        <h2>Druckerabfragen</h2>
        <ol class="bp-list" data-bp="evidence"></ol>
    </section>

    <section class="bp-card">
        <button type="button" class="bp-switch" data-bp="auto-resume" aria-pressed="true">Automatisch fortsetzen: an</button>
    </section>

    <section class="bp-card" data-bp="mail-card">
        <button type="button" class="bp-switch" data-bp="mail-alerts" aria-pressed="true">E-Mail bei Druckerproblemen: an</button>
        <div class="bp-line bp-muted" data-bp="mail-to" hidden></div>
        <div class="bp-actions" data-bp="mail-to-buttons">
            <button type="button" class="bp-btn" data-bp="mail-to-change">Empfänger ändern</button>
        </div>
        <form class="bp-entry" data-bp="mail-to-entry" novalidate hidden>
            <label for="bp-mail-to-value">E-Mail-Empfänger (leer: Absenderadresse)</label>
            <input id="bp-mail-to-value" data-bp="mail-to-value" type="email" inputmode="email" autocomplete="off" maxlength="254">
            <div class="bp-line bp-line--warn" data-bp="mail-to-invalid" hidden>Ungültige E-Mail-Adresse</div>
            <div class="bp-actions">
                <button type="submit" class="bp-btn bp-btn--ok" data-bp="mail-to-save">Speichern</button>
                <button type="button" class="bp-btn" data-bp="mail-to-cancel">Abbrechen</button>
            </div>
        </form>
        <div class="bp-line bp-muted" data-bp="mail-sent" hidden></div>
        <div class="bp-line bp-line--warn" data-bp="mail-waiting" hidden></div>
        <div class="bp-line bp-muted" data-bp="mail-error" hidden></div>
        <div class="bp-line bp-line--warn" data-bp="mail-setup" hidden>E-Mail nicht eingerichtet – SMTP-Server und Absender im Admin-Panel unter E-Mail eintragen</div>
    </section>

    <section class="bp-card">
        <h2>Aufträge seit dem Start</h2>
        <ol class="bp-list" data-bp="history"></ol>
    </section>

    <section class="bp-card" data-bp="settings-card">
        <button type="button" class="bp-btn" data-bp="settings-toggle" aria-expanded="false" aria-controls="bp-settings">Einstellungen ▸</button>
        <div class="bp-settings" id="bp-settings" data-bp="settings" hidden>
            <div class="bp-line" data-bp="threshold">Warnung „fast leer“ ab 3 (Papier und Farbe)</div>
            <div class="bp-actions" data-bp="threshold-buttons">
                <button type="button" class="bp-btn" data-bp="threshold-change">Ändern</button>
            </div>
            <form class="bp-entry" data-bp="threshold-entry" novalidate hidden>
                <label for="bp-threshold-value">Warnung „fast leer“ ab (2 bis 60)</label>
                <input id="bp-threshold-value" data-bp="threshold-value" type="number" inputmode="numeric" min="2" max="60" step="1">
                <div class="bp-line bp-line--warn" data-bp="threshold-invalid" hidden>Ungültiger Wert – bitte 2 bis 60 eingeben</div>
                <div class="bp-actions">
                    <button type="submit" class="bp-btn bp-btn--ok" data-bp="threshold-save">Speichern</button>
                    <button type="button" class="bp-btn" data-bp="threshold-cancel">Abbrechen</button>
                </div>
            </form>
            <button type="button" class="bp-switch" data-bp="mail-low" aria-pressed="true">E-Mail bei fast leer: an</button>
            <button type="button" class="bp-switch" data-bp="mail-last" aria-pressed="true">E-Mail bei letztem Blatt / Druck: an</button>
        </div>
    </section>
</main>
<script>
    const boothPrinterConfig = <?=json_encode($boothPrinter, JSON_UNESCAPED_SLASHES)?>;
</script>
<script src="<?=$assetService->getUrl('resources/js/booth-printer.js')?>"></script>
</body>
</html>
