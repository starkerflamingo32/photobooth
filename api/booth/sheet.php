<?php

// Answer to "Blatt verbraucht?" from the printer status page (FSD FR-8.10,
// FR-8.15, FR-8.16): POST {request, copy, used: bool, browser, csrf}.

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$refused = OperatorEndpoint::refuse('sheet', ConfigurationService::getInstance()->getConfiguration(), $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
try {
    $r = $client->call([
        'op' => 'sheet',
        'request' => (string) ($input['request'] ?? ''),
        'copy' => (int) ($input['copy'] ?? 0),
        'used' => ($input['used'] ?? false) === true,
        'browser' => OperatorEndpoint::browser($input),
    ]);
} catch (ServiceUnavailable $e) {
    http_response_code(503);
    $r = ['ok' => false, 'error' => 'service'];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
