<?php

// Operator decision from the printer status page (FSD FR-12b.4, FR-12b.17,
// FR-12b.18, FR-12b.22, FR-12b.40): POST {decision, request, copy, via, browser, csrf}.

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$refused = OperatorEndpoint::refuse('decide', ConfigurationService::getInstance()->getConfiguration(), $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
try {
    $r = $client->call([
        'op' => 'decide',
        'decision' => (string) ($input['decision'] ?? ''),
        'request' => (string) ($input['request'] ?? ''),
        'copy' => (int) ($input['copy'] ?? 0),
        'via' => (string) ($input['via'] ?? 'confirm'),
        'browser' => OperatorEndpoint::browser($input),
    ]);
} catch (ServiceUnavailable $e) {
    http_response_code(503);
    $r = ['ok' => false, 'error' => 'service'];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
