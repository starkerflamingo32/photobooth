<?php

// The booth's own page reports to the server (FSD §12c), POST {screen}: what it shows now
// (FR-12c.4), or POST {op: safe}: a safe moment, so held changes take effect (FR-12c.9);
// answers whether the page must load again and whether the booth is paused.
// Only from the booth itself. No session: a kiosk page open for days must go on reporting; the
// JSON content type keeps other sites' forms out.

require_once '../../lib/boot.php';

use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Panel\PanelStore;
use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
session_write_close();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') || !KioskScreen::isKiosk($_SERVER)) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}
$now = microtime(true);
if (($input['op'] ?? '') === 'safe') {
    $panel = Panel::create(ConfigurationService::getInstance()->getConfiguration());
    $reload = $panel->applyHeld($now);
    echo json_encode(['ok' => true, 'reload' => $reload, 'paused' => $panel->paused()]);
    exit;
}
$ok = (new KioskScreen(PanelStore::create()))->report((string) ($input['screen'] ?? ''), $now);
http_response_code($ok ? 200 : 400);
echo json_encode(['ok' => $ok]);
