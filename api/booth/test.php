<?php

// Test stack only: resets booth-printd between tests. booth-printd refuses
// unless it runs with BOOTH_PRINT_TEST_HOOKS=1 (testing/compose.yaml).

require_once '../../vendor/autoload.php';

use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_GET['op'] ?? '') !== 'reset') {
    http_response_code(404);
    echo json_encode(['ok' => false]);
    exit;
}
try {
    $r = ServiceClient::create()->call(['op' => 'test-reset']);
} catch (ServiceUnavailable $e) {
    $r = ['ok' => false, 'error' => $e->getMessage()];
}
http_response_code(($r['ok'] ?? false) ? 200 : 404);
echo json_encode($r);
