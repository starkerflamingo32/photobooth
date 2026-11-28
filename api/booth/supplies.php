<?php

// Supply count entry from the printer status page (FSD FR-8.3, FR-8.11,
// FR-8.12): POST {kind: paper|prints, value, browser, csrf}. Allowed at any
// time, also during a print.

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$refused = OperatorEndpoint::refuse('set-supply', ConfigurationService::getInstance()->getConfiguration(), $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
$value = $input['value'] ?? null;
if (is_string($value) && preg_match('/^\d{1,3}$/', trim($value))) {
    $value = (int) trim($value);
}
try {
    $r = $client->call([
        'op' => 'set-supply',
        'kind' => (string) ($input['kind'] ?? ''),
        'value' => is_int($value) ? $value : null,
        'browser' => OperatorEndpoint::browser($input),
    ]);
} catch (ServiceUnavailable $e) {
    http_response_code(503);
    $r = ['ok' => false, 'error' => 'service'];
}
if (($r['error'] ?? null) === 'invalid') {
    http_response_code(400);
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
