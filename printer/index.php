<?php

// Printer status page (FSD §12b): the operator's view of the current print
// and their decisions, on the phone or on the booth laptop (FR-12b.20). Its cards are shared
// with Quick Settings (quick-settings/index.php), from template/booth/.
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

    <?php include PathUtility::getAbsolutePath('template/booth/printer-status.php'); ?>

    <?php include PathUtility::getAbsolutePath('template/booth/printer-supplies.php'); ?>

    <?php include PathUtility::getAbsolutePath('template/booth/printer-evidence.php'); ?>

    <section class="bp-card" data-bp="mail-card">
        <button type="button" class="bp-switch" data-bp="mail-alerts" aria-pressed="true">E-Mail bei Druckerproblemen: an</button>
        <?php include PathUtility::getAbsolutePath('template/booth/printer-mail-status.php'); ?>
    </section>

    <?php include PathUtility::getAbsolutePath('template/booth/printer-history.php'); ?>

    <section class="bp-card" data-bp="settings-card">
        <button type="button" class="bp-btn" data-bp="settings-toggle" aria-expanded="false" aria-controls="bp-settings">Einstellungen ▸</button>
        <div class="bp-settings" id="bp-settings" data-bp="settings" hidden>
            <?php include PathUtility::getAbsolutePath('template/booth/printer-threshold.php'); ?>
            <button type="button" class="bp-switch" data-bp="mail-low" aria-pressed="true">E-Mail bei fast leer: an</button>
            <button type="button" class="bp-switch" data-bp="mail-last" aria-pressed="true">E-Mail bei letztem Blatt / Druck: an</button>
        </div>
    </section>
</main>
<script>
    const boothPrinterConfig = <?=json_encode($boothPrinter, JSON_UNESCAPED_SLASHES)?>;
</script>
<script src="<?=$assetService->getUrl('resources/js/booth-decision.js')?>"></script>
<script src="<?=$assetService->getUrl('resources/js/booth-printer.js')?>"></script>
</body>
</html>
