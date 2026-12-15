<?php

// The low warning threshold (FSD FR-8.18, FR-8.19, FR-8.20): POST {value, browser, csrf}.
// booth-printd checks the value (a whole number from 2 to 60) and logs a refused one.

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$refused = OperatorEndpoint::refuse('low-threshold', ConfigurationService::getInstance()->getConfiguration(), $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
$value = $input['value'] ?? null;
try {
    $r = $client->call(['op' => 'set-low-threshold', 'value' => is_scalar($value) ? $value : null, 'browser' => OperatorEndpoint::browser($input)]);
} catch (ServiceUnavailable $e) {
    http_response_code(503);
    $r = ['ok' => false, 'error' => 'service'];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
