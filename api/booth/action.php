<?php

// The panel's actions (FSD FR-12c.18, FR-12c.19), POST {action, confirmed, csrf, browser} with operator
// access: reload (booth page), printd (print service), reboot, shutdown (laptop). Without `confirmed`
// nothing happens; while a copy is sent or printed the answer is {ok: false, error: printing}.

require_once '../../lib/boot.php';

use Photobooth\Booth\Panel\Actions;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$config = ConfigurationService::getInstance()->getConfiguration();
$refused = OperatorEndpoint::refuse('action', $config, $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
$action = (string) ($input['action'] ?? '');
$browser = OperatorEndpoint::browser($input);
$now = microtime(true);
$panel = Panel::create($config);

if (!in_array($action, Actions::ALL, true)) {
    http_response_code(400);
    $r = ['ok' => false, 'error' => 'action'];
} elseif (($input['confirmed'] ?? false) !== true) {
    $r = ['ok' => false, 'confirm' => $action];
} elseif (Actions::printing($client->readState())) {
    $r = ['ok' => false, 'error' => 'printing'];
} elseif ($action === 'reload') {
    $panel->note($action, $browser, $now);
    $panel->reloadKiosk($now);
    $r = ['ok' => true];
} elseif ($action === 'printd') {
    try {
        // Asks again there: a print may have started since the state was read.
        $r = $client->call(['op' => 'restart', 'browser' => $browser]);
        if ($r['ok'] ?? false) {
            $panel->note($action, $browser, $now);
        }
    } catch (ServiceUnavailable) {
        http_response_code(503);
        $r = ['ok' => false, 'error' => 'service'];
    }
} else {
    $cmd = Actions::command($action, $config);
    if ($cmd === null) {
        $r = ['ok' => false, 'error' => 'no-command'];
    } else {
        $panel->note($action, $browser, $now);
        exec($cmd . ' 2>&1', $out, $code);
        $r = $code === 0 ? ['ok' => true] : ['ok' => false, 'error' => 'command'];
    }
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
