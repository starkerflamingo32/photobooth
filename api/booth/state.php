<?php

// Print state of booth-printd, polled every 500 ms (FSD §2.3, FR-7.2, FR-12b.6).
// Everyone gets what the guest print screen needs (`busy`, `screen`); the full
// state (evidence, raw messages, history) only with operator access (FR-12b.2).

require_once '../../lib/boot.php';

use Photobooth\Booth\Print\Web\OperatorAccess;
use Photobooth\Booth\Print\Web\ScreenText;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$operator = OperatorAccess::allowed(ConfigurationService::getInstance()->getConfiguration(), $_SESSION);
// Polled often: do not hold the session lock (print.php may hold it while it prepares an image).
session_write_close();
$state = ServiceClient::create()->readState();
// Paper count for FR-8.6: increment 4.
$out = [
    'ok' => $state !== null,
    'now' => microtime(true),
    'busy' => (bool) ($state['busy'] ?? false),
    'screen' => ScreenText::forState($state),
    'operator' => $operator,
];
if ($operator) {
    $out['state'] = $state;
}
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
