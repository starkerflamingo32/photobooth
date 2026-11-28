<?php

// Print state of booth-printd for the print screen and the operator web UI,
// polled every 500 ms (FSD §2.3, FR-7.2, FR-12b.6).

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\ScreenText;
use Photobooth\Booth\Print\Web\ServiceClient;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$state = ServiceClient::create()->readState();
// `screen`: the guest print screen (FSD §7), null while closed. Paper count: increment 4.
$screen = ScreenText::forState($state);
echo json_encode(['ok' => $state !== null, 'now' => microtime(true), 'busy' => (bool) ($state['busy'] ?? false), 'screen' => $screen, 'state' => $state], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
