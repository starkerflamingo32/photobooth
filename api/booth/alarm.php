<?php

// The alarm sound's counter (FSD FR-12c.28), polled every 2 s by booth-alarm, which photobooth-setup
// runs in the kiosk user's session. Only for the booth itself. No session and no configuration:
// it must answer while everything else hangs.

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\PanelStore;

header('Content-Type: text/plain');
header('Cache-Control: no-store');

if (!KioskScreen::isKiosk($_SERVER)) {
    http_response_code(403);
    exit;
}
$store = PanelStore::create();
$sound = (bool) ($store->read('panel')['alarm_sound'] ?? true);
echo $sound ? (int) ($store->read('alarm')['n'] ?? 0) : 'off';
