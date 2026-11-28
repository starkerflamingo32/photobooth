<?php

// Test stack only: resets booth-printd between tests (?op=reset), restarts it
// (?op=restart) and sets test settings (?op=prepare-delay&s=3, ?op=time-scale&scale=1). booth-printd refuses unless it runs with
// BOOTH_PRINT_TEST_HOOKS=1 (testing/compose.yaml).

require_once '../../vendor/autoload.php';

use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;

header('Content-Type: application/json');

$ops = [
    'reset' => ['op' => 'test-reset'],
    'prepare-delay' => ['op' => 'test-set', 'prepare_delay' => (float) ($_GET['s'] ?? 0)],
    'log' => ['op' => 'test-log'],
    'restart' => ['op' => 'test-restart'],
    'time-scale' => ['op' => 'test-set', 'time_scale' => (float) ($_GET['scale'] ?? 1)],
];
$op = (string) ($_GET['op'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($ops[$op])) {
    http_response_code(404);
    echo json_encode(['ok' => false]);
    exit;
}
try {
    $r = ServiceClient::create()->call($ops[$op]);
} catch (ServiceUnavailable $e) {
    $r = ['ok' => false, 'error' => $e->getMessage()];
}
http_response_code(($r['ok'] ?? false) ? 200 : 404);
echo json_encode($r);
