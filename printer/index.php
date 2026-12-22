<?php

// Operator panel (FSD §12c) with the printer status page in it (§12b): everything the operator needs
// during an event, on the phone or on the booth laptop (FR-12b.20). Five tabs, chosen by the address
// (#drucker …); the status header and the cards of a waiting copy are above every tab.
// Same access rule as the admin panel (admin_boot.php, FR-12b.2).

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Booth\Panel\PanelSettings;
use Photobooth\Service\AssetService;
use Photobooth\Utility\PathUtility;

$assetService = AssetService::getInstance();
$boothPrinter = [
    'api' => PathUtility::getPublicPath('api/booth'),
    'csrf' => $_SESSION['csrf'],
    'menu' => PathUtility::getPublicPath('login'),
];

/** The settings of one tab (FR-12c.8); booth-panel.js fills in the values. */
$settingRows = static function (string $tab): void {
    foreach (PanelSettings::ALL as $key => $def) {
        if ($def['tab'] !== $tab) {
            continue;
        }
        $label = htmlspecialchars($def['label']);
        echo '<div class="bp-row" data-setting="' . $key . '"><div class="bp-row__text"><div>' . $label . '</div>'
            . '<div class="bp-note" data-note hidden></div></div>';
        if (isset($def['min'], $def['max'])) {
            echo '<div class="bp-step"><button type="button" data-step="-1" aria-label="' . $label . ' weniger">−</button>'
                . '<span class="bp-step__value" data-value data-min="' . $def['min'] . '" data-max="' . $def['max'] . '" data-unit="' . ($def['unit'] ?? '') . '"></span>'
                . '<button type="button" data-step="1" aria-label="' . $label . ' mehr">+</button></div>';
        } else {
            echo '<button type="button" class="bp-toggle" role="switch" aria-checked="false" aria-label="' . $label . '"><span></span></button>';
        }
        echo '</div>';
    }
};
$tabs = [
    'uebersicht' => ['Übersicht', 'M4 11l8-7 8 7v9h-5v-6H9v6H4z'],
    'drucker' => ['Drucker', 'M7 9V4h10v5M7 17H4V9h16v8h-3M7 14h10v6H7z'],
    'aufnahme' => ['Aufnahme', 'M4 8h4l2-3h4l2 3h4v11H4zM12 10a3 3 0 100 6 3 3 0 000-6'],
    'teilen' => ['Teilen', 'M12 15V4M8 8l4-4 4 4M5 12v8h14v-8'],
    'system' => ['System', 'M4 7h9M17 7h3M15 5v4M4 17h3M11 17h9M9 15v4'],
];

?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Fotobox</title>
    <link rel="stylesheet" href="<?=$assetService->getUrl('resources/css/booth-printer.css')?>">
</head>
<body>
<main class="bp">
    <header class="bp-top">
        <div class="bp-head">
            <h1>Fotobox</h1>
            <span class="bp-mode" data-bp="mode" hidden></span>
            <span class="bp-uptime" data-bp="uptime"></span>
            <a class="bp-btn bp-btn--small" href="<?=htmlspecialchars($boothPrinter['menu'])?>" data-bp="menu">Menü</a>
        </div>
        <div class="bp-banner bp-banner--error" data-bp="offline" hidden>Keine Verbindung zur Booth</div>
        <div class="bp-state" data-bp="overall" data-level="">
            <div class="bp-state__title" data-bp="overall-text">…</div>
            <div data-bp="kiosk"></div>
        </div>
        <div class="bp-tiles">
            <a class="bp-tile" href="#drucker"><span>Drucker</span><b data-bp="tile-printer">…</b></a>
            <a class="bp-tile" href="#drucker"><span>Papier/Farbe</span><b data-bp="tile-supplies">…</b></a>
            <a class="bp-tile" href="#system"><span>Strom</span><b data-bp="tile-power">…</b></a>
            <a class="bp-tile" href="#system"><span>Internet</span><b data-bp="tile-internet">…</b></a>
        </div>
    </header>

    <fieldset class="bp-controls" data-bp="controls">
    <div class="bp-banner bp-banner--error" data-bp="fast-return" hidden>Druckstatus unzuverlässig – FAST_RETURN nicht gesetzt</div>

    <section class="bp-card" data-bp="current" data-tab="drucker">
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

    <section class="bp-card" data-bp="problems-card" data-tab="uebersicht" hidden>
        <h2>Hinweise</h2>
        <ul class="bp-list" data-bp="problems"></ul>
    </section>

    <section class="bp-card" data-tab="uebersicht">
        <h2>Booth</h2>
        <div class="bp-row">
            <div class="bp-row__text"><div data-bp="pause-text">Booth pausieren</div><div class="bp-note" data-bp="pause-note" hidden></div></div>
            <button type="button" class="bp-btn bp-btn--small" data-bp="pause">Pause</button>
        </div>
        <?php $settingRows('uebersicht'); ?>
        <div class="bp-note" data-bp="standalone-note" hidden></div>
    </section>

    <section class="bp-card" data-tab="uebersicht">
        <h2 data-bp="today-title">Heute</h2>
        <div class="bp-row"><span>Fotos</span><b data-bp="today-photos">–</b></div>
        <div class="bp-row"><span>Drucke</span><b data-bp="today-prints">–</b></div>
        <div class="bp-row"><span>Letztes Foto</span><b data-bp="today-last">–</b></div>
    </section>

    <section class="bp-card" data-tab="uebersicht">
        <h2>Event-Check</h2>
        <div class="bp-row"><span>Mit Testfoto (wird gelöscht)</span><button type="button" class="bp-toggle" role="switch" aria-checked="false" aria-label="Mit Testfoto" data-bp="check-photo"><span></span></button></div>
        <div class="bp-row"><span>Mit Testdruck (1 Blatt)</span><button type="button" class="bp-toggle" role="switch" aria-checked="false" aria-label="Mit Testdruck" data-bp="check-print"><span></span></button></div>
        <button type="button" class="bp-btn" data-bp="check">Prüfen</button>
        <ul class="bp-check" data-bp="check-list" hidden></ul>
    </section>

    <section class="bp-card" data-tab="uebersicht">
        <h2>Letzte Ereignisse</h2>
        <ol class="bp-log" data-bp="log-short"></ol>
    </section>

    <section class="bp-card" data-bp="apply-card" hidden>
        <p class="bp-question">Änderungen warten</p>
        <div class="bp-muted">Der Booth-Bildschirm antwortet nicht. Die Änderungen gelten sonst erst, wenn er wieder da ist.</div>
        <div class="bp-actions"><button type="button" class="bp-btn" data-bp="apply">Trotzdem anwenden</button></div>
    </section>

    <section class="bp-card" data-bp="supplies" data-tab="drucker">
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

    <section class="bp-card" data-tab="drucker">
        <h2>Drucken</h2>
        <?php $settingRows('drucker'); ?>
    </section>

    <section class="bp-card" data-tab="aufnahme">
        <h2>Fotos und Bildschirm</h2>
        <?php $settingRows('aufnahme'); ?>
    </section>

    <section class="bp-card" data-tab="teilen">
        <h2>Teilen und Kopien</h2>
        <?php $settingRows('teilen'); ?>
    </section>

    <section class="bp-card" data-tab="teilen">
        <h2>Wartet</h2>
        <div class="bp-row"><span>Uploads</span><b data-bp="waiting-uploads">–</b></div>
        <div class="bp-row"><span>E-Mails</span><b data-bp="waiting-mails">–</b></div>
    </section>

    <section class="bp-card" data-tab="system">
        <h2>Laptop</h2>
        <div class="bp-row"><span>Strom</span><b data-bp="sys-power">–</b></div>
        <div class="bp-row"><span>Internet</span><b data-bp="sys-internet">–</b></div>
        <div class="bp-row"><span>Speicher frei</span><b data-bp="sys-disk">–</b></div>
        <div class="bp-row"><span>Kamera</span><b data-bp="sys-camera">–</b></div>
        <div class="bp-row"><span>Läuft seit</span><b data-bp="sys-uptime">–</b></div>
    </section>

    <section class="bp-card" data-bp="evidence-card" data-tab="drucker" hidden>
        <h2>Druckerabfragen</h2>
        <ol class="bp-list" data-bp="evidence"></ol>
    </section>

    <section class="bp-card" data-tab="drucker">
        <button type="button" class="bp-switch" data-bp="auto-resume" aria-pressed="true">Automatisch fortsetzen: an</button>
    </section>

    <section class="bp-card" data-bp="mail-card" data-tab="system">
        <h2>Alarme</h2>
        <?php $settingRows('system'); ?>
        <div class="bp-note" data-bp="push-note" hidden>Kein Push-Dienst auf dem Laptop eingerichtet</div>
        <button type="button" class="bp-switch" data-bp="mail-alerts" aria-pressed="true">E-Mail bei Druckerproblemen: an</button>
        <button type="button" class="bp-switch" data-bp="mail-low" aria-pressed="true">E-Mail bei fast leer: an</button>
        <button type="button" class="bp-switch" data-bp="mail-last" aria-pressed="true">E-Mail bei letztem Blatt / Druck: an</button>
        <div class="bp-line bp-muted" data-bp="mail-to" hidden></div>
        <div class="bp-line bp-muted" data-bp="mail-account" hidden></div>
        <div class="bp-line bp-muted" data-bp="mail-sent" hidden></div>
        <div class="bp-line bp-line--warn" data-bp="mail-waiting" hidden></div>
        <div class="bp-line bp-muted" data-bp="mail-error" hidden></div>
        <div class="bp-line bp-line--warn" data-bp="mail-setup" hidden>E-Mail nicht eingerichtet – SMTP-Server und Absender im Admin-Panel unter E-Mail eintragen</div>
        <div class="bp-line bp-line--warn" data-bp="mail-admin-incomplete" hidden>Admin-Mailkonto unvollständig – Versand über Gast-Konto</div>
    </section>

    <section class="bp-card" data-tab="drucker">
        <h2>Aufträge seit dem Start</h2>
        <ol class="bp-list" data-bp="history"></ol>
    </section>

    <section class="bp-card" data-tab="drucker">
        <h2>Warnschwelle</h2>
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
    </section>

    <section class="bp-card" data-tab="system">
        <h2>Einstellungen</h2>
        <div class="bp-row">
            <div class="bp-row__text"><div>Zurück auf Event-Start</div><div class="bp-note" data-bp="event-start"></div></div>
            <button type="button" class="bp-btn bp-btn--small" data-bp="restore">Zurücksetzen</button>
        </div>
    </section>

    <section class="bp-card" data-tab="system">
        <h2>Hilfe bei Störungen</h2>
        <div class="bp-line bp-line--warn" data-bp="action-note" hidden></div>
        <div class="bp-actions">
            <button type="button" class="bp-btn" data-action="reload">Booth-Seite neu laden</button>
            <button type="button" class="bp-btn" data-action="printd">Druckdienst neu starten</button>
            <button type="button" class="bp-btn bp-btn--danger" data-action="reboot">Neustart</button>
            <button type="button" class="bp-btn bp-btn--danger" data-action="shutdown">Herunterfahren</button>
        </div>
    </section>

    <section class="bp-card" data-tab="system">
        <h2>Protokoll</h2>
        <ol class="bp-log" data-bp="log"></ol>
    </section>
    </fieldset>
</main>
<nav class="bp-tabs" aria-label="Bereiche">
    <?php foreach ($tabs as $id => [$name, $icon]): ?>
        <a href="#<?=$id?>" data-tab-link="<?=$id?>">
            <svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?=$icon?>"/></svg>
            <span><?=$name?></span>
        </a>
    <?php endforeach; ?>
</nav>
<dialog class="bp-ask" data-bp="ask" aria-labelledby="bp-ask-title">
    <h2 id="bp-ask-title" data-bp="ask-title"></h2>
    <p data-bp="ask-text"></p>
    <div class="bp-actions">
        <button type="button" class="bp-btn bp-btn--ok" data-bp="ask-yes">Bestätigen</button>
        <button type="button" class="bp-btn" data-bp="ask-no">Abbrechen</button>
    </div>
</dialog>
<script>
    const boothPrinterConfig = <?=json_encode($boothPrinter, JSON_UNESCAPED_SLASHES)?>;
</script>
<script src="<?=$assetService->getUrl('resources/js/booth-decision.js')?>"></script>
<script src="<?=$assetService->getUrl('resources/js/booth-printer.js')?>"></script>
<script src="<?=$assetService->getUrl('resources/js/booth-panel.js')?>"></script>
</body>
</html>
