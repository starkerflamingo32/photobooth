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
        <a class="bp-btn bp-btn--small" href="<?=htmlspecialchars($boothPrinter['menu'])?>" data-bp="menu">Menü</a>
    </header>

    <div class="bp-banner bp-banner--error" data-bp="offline" hidden>Keine Verbindung zur Booth</div>

    <section class="bp-card" data-bp="current">
        <div class="bp-stage" data-bp="stage">…</div>
        <div class="bp-copies" data-bp="copies" hidden></div>
        <div class="bp-raw" data-bp="raw" hidden></div>
        <div class="bp-hint" data-bp="hint" hidden></div>
        <div class="bp-line" data-bp="queue" hidden>Druckwarteschlange angehalten</div>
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

    <section class="bp-card" data-bp="evidence-card" hidden>
        <h2>Druckerabfragen</h2>
        <ol class="bp-list" data-bp="evidence"></ol>
    </section>

    <section class="bp-card">
        <button type="button" class="bp-switch" data-bp="auto-resume" aria-pressed="true">Automatisch fortsetzen: an</button>
    </section>

    <section class="bp-card">
        <h2>Aufträge seit dem Start</h2>
        <ol class="bp-list" data-bp="history"></ol>
    </section>
</main>
<script>
    const boothPrinterConfig = <?=json_encode($boothPrinter, JSON_UNESCAPED_SLASHES)?>;
</script>
<script src="<?=$assetService->getUrl('resources/js/booth-printer.js')?>"></script>
</body>
</html>
