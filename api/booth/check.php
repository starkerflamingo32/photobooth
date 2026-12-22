<?php

// „Event-Check“ (FSD FR-12c.20), POST {photo, print, csrf, browser} with operator access: every item with
// ok and its reason; a test photo and a test print only when asked for.

require_once '../../lib/boot.php';

use Photobooth\Booth\Panel\EventCheck;
use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Panel\PanelAnswer;
use Photobooth\Booth\Panel\PanelStore;
use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ScreenText;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$config = ConfigurationService::getInstance()->getConfiguration();
$refused = OperatorEndpoint::refuse('check', $config, $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
set_time_limit(120);
$now = microtime(true);
$panel = Panel::create($config);
$state = $client->readState();
$supplies = ScreenText::supplyNotices(is_array($state['supplies'] ?? null) ? $state['supplies'] : null);
$store = PanelStore::create();
$check = new EventCheck($config);
$items = $check->run(PanelAnswer::laptop($store, $now), $state, $supplies);
if (($input['photo'] ?? false) === true) {
    $items[] = $check->photo((new KioskScreen($store))->current($now));
}
if (($input['print'] ?? false) === true) {
    $items[] = $check->print($now);
}
$panel->note('check', OperatorEndpoint::browser($input), $now);
echo json_encode(['ok' => true, 'items' => $items, 't' => $now], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
