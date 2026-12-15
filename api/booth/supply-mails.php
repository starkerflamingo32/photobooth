<?php

// The switches "E-Mail bei fast leer" and "E-Mail bei letztem Blatt / Druck"
// (FSD FR-8c.25, FR-8c.26, FR-8c.27): POST {which: low|last, on, browser, csrf}.

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$input = OperatorEndpoint::input();
$client = ServiceClient::create();
$refused = OperatorEndpoint::refuse('supply-mails', ConfigurationService::getInstance()->getConfiguration(), $_SESSION, $input, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $client);
session_write_close();
if ($refused !== null) {
    http_response_code($refused[0]);
    echo json_encode($refused[1]);
    exit;
}
$which = (string) ($input['which'] ?? '');
if ($which !== 'low' && $which !== 'last') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'which']);
    exit;
}
try {
    $r = $client->call(['op' => 'set-mail-' . $which, 'on' => (bool) ($input['on'] ?? true), 'browser' => OperatorEndpoint::browser($input)]);
} catch (ServiceUnavailable $e) {
    http_response_code(503);
    $r = ['ok' => false, 'error' => 'service'];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE);
