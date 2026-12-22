<?php

// Changes from the operator panel (FSD §12c), POST {op, csrf, browser, …} with operator access:
//   set      {changes: {setting: value}, confirmed}   FR-12c.8, FR-12c.13, FR-12c.15
//   apply    {confirmed}   held changes at once, only while the kiosk does not answer (FR-12c.14)
//   pause    {on}          FR-12c.16
//   restore  {confirmed}   back to the event start (FR-12c.17)
// A change that needs a confirmation answers {ok: false, confirm: reason} without it.

require_once '../../lib/boot.php';

use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Panel\PanelStore;
use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$config = ConfigurationService::getInstance()->getConfiguration();
$refused = OperatorEndpoint::refuse('panel', $config, $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), ServiceClient::create());
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
$panel = Panel::create($config);
$now = microtime(true);
$browser = OperatorEndpoint::browser($input);
$confirmed = ($input['confirmed'] ?? false) === true;

switch ((string) ($input['op'] ?? '')) {
    case 'set':
        $changes = is_array($input['changes'] ?? null) ? $input['changes'] : [];
        $reason = $panel->change($changes, $confirmed, $browser, $now);
        $r = $reason === null ? ['ok' => true] : ['ok' => false, (in_array($reason, ['invalid', 'no-pin'], true) ? 'error' : 'confirm') => $reason];
        break;
    case 'pause':
        $panel->pause((bool) ($input['on'] ?? true), $browser, $now);
        $r = ['ok' => true];
        break;
    case 'apply':
        if (!(new KioskScreen(PanelStore::create()))->current($now)['gone']) {
            $r = ['ok' => false, 'error' => 'kiosk-answers'];
        } elseif (!$confirmed) {
            $r = ['ok' => false, 'confirm' => 'apply'];
        } else {
            $panel->applyHeld($now);
            PanelStore::create()->log(['t' => $now, 'what' => 'apply', 'browser' => $browser]);
            $r = ['ok' => true];
        }
        break;
    case 'restore':
        $r = $confirmed
            ? ['ok' => $panel->backToEventStart($browser, $now)]
            : ['ok' => false, 'confirm' => 'restore'];
        break;
    default:
        $r = ['ok' => false, 'error' => 'op'];
}
http_response_code(isset($r['error']) ? 400 : 200);
echo json_encode($r, JSON_UNESCAPED_UNICODE);
