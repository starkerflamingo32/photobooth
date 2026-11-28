<?php

// Test stack only: resets booth-printd between tests (?op=reset), restarts it
// (?op=restart) and sets test settings (?op=prepare-delay&s=3, ?op=time-scale&scale=1, ?op=image-delay&s=12,
// ?op=image-unreadable); ?op=print-image returns the current request's prepared print image, ?op=prepare
// (body: a JPEG) prepares the posted photo and returns the PNG, job options in X-Booth-Options (T-8b-a).
// booth-printd refuses unless it runs with BOOTH_PRINT_TEST_HOOKS=1 (testing/compose.yaml).

require_once '../../vendor/autoload.php';

use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;

header('Content-Type: application/json');

$ops = [
    'reset' => ['op' => 'test-reset'],
    'prepare-delay' => ['op' => 'test-set', 'prepare_delay' => (float) ($_GET['s'] ?? 0)],
    'log' => ['op' => 'test-log'],
    'restart' => ['op' => 'test-restart'],
    'image-delay' => ['op' => 'test-set', 'image_delay' => (float) ($_GET['s'] ?? 0)],
    'image-unreadable' => ['op' => 'test-set', 'image_unreadable' => true],
    'print-image' => ['op' => 'test-print-image'],
    'prepare' => ['op' => 'test-prepare'],
    'time-scale' => ['op' => 'test-set', 'time_scale' => (float) ($_GET['scale'] ?? 1)],
];
$op = (string) ($_GET['op'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($ops[$op])) {
    http_response_code(404);
    echo json_encode(['ok' => false]);
    exit;
}
$upload = null;
if ($op === 'prepare') {
    $upload = tempnam(sys_get_temp_dir(), 'booth-prepare-');
    file_put_contents((string) $upload, (string) file_get_contents('php://input'));
    $ops[$op]['file'] = $upload;
}
try {
    $r = ServiceClient::create()->call($ops[$op], $op === 'prepare' ? 15.0 : 5.0);
} catch (ServiceUnavailable $e) {
    $r = ['ok' => false, 'error' => $e->getMessage()];
}
if ($upload !== null) {
    @unlink((string) $upload);
}
if ($op === 'prepare' && ($r['ok'] ?? false) && is_string($r['file'] ?? null) && is_file($r['file'])) {
    header('Content-Type: image/png');
    header('X-Booth-Options: ' . json_encode($r['options'] ?? []));
    header('X-Booth-Report: ' . json_encode($r['report'] ?? []));
    readfile($r['file']);
    exit;
}
if ($op === 'print-image' && ($r['ok'] ?? false) && is_string($r['file'] ?? null) && is_file($r['file'])) {
    header('Content-Type: image/png');
    readfile($r['file']);
    exit;
}
http_response_code(($r['ok'] ?? false) ? 200 : 404);
echo json_encode($r);
