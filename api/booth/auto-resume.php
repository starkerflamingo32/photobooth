<?php

// The "Automatisch fortsetzen" switch (FSD FR-12b.21, FR-12b.37, FR-12b.38): POST {on, browser, csrf}.

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$refused = OperatorEndpoint::refuse('auto-resume', ConfigurationService::getInstance()->getConfiguration(), $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
try {
    $r = $client->call(['op' => 'set-auto-resume', 'on' => (bool) ($input['on'] ?? true), 'browser' => OperatorEndpoint::browser($input)]);
} catch (ServiceUnavailable $e) {
    http_response_code(503);
    $r = ['ok' => false, 'error' => 'service'];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
