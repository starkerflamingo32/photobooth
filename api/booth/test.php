<?php

// Test stack only: resets booth-printd between tests (?op=reset), restarts it
// (?op=restart) and sets test settings (?op=prepare-delay&s=3, ?op=time-scale&scale=1, ?op=image-delay&s=12,
// ?op=image-unreadable); ?op=print-image returns the current request's prepared print image, ?op=prepare
// (body: a JPEG) prepares the posted photo and returns the PNG, job options in X-Booth-Options (T-8b-a);
// ?op=cups-job&job=N returns that CUPS job as booth-printd's CUPS interface reports it (T-9-c, T-9-f).
// ?op=age-sessions&h=24 makes every PHP session file h hours older and runs the session GC once, as if
// that much time had passed on the server (T-12b-d); the browser's cookie is aged by the test itself.
// ?op=mail-keep&s=20 sets {{T_mail_keep}}, ?op=mail-send&s=60 {{T_mail_send}}, until the next reset (FSD §8c tests).
// ?op=packages returns the installed versions and hold state of the CUPS client packages (NFR-13.5).
// ?op=photo-file&dir=images|tmp&name=F returns size and SHA-256 of a photo file, ?op=photo-original-remove&name=F
// deletes its original in data/tmp/, ?op=main-log&n=50 returns the last lines of upstream's main log (FSD §8d tests).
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
    'cups-job' => ['op' => 'test-cups-job', 'job' => (int) ($_GET['job'] ?? 0)],
    'time-scale' => ['op' => 'test-set', 'time_scale' => (float) ($_GET['scale'] ?? 1)],
    'mail-keep' => ['op' => 'test-set', 'mail_keep' => (float) ($_GET['s'] ?? 60)],
    'mail-send' => ['op' => 'test-set', 'mail_send' => (float) ($_GET['s'] ?? 20)],
    // Done here, not in booth-printd; test-set only asks whether the test hooks are on.
    'age-sessions' => ['op' => 'test-set'],
    'packages' => ['op' => 'test-set'],
    'photo-file' => ['op' => 'test-set'],
    'photo-original-remove' => ['op' => 'test-set'],
    'main-log' => ['op' => 'test-set'],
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
if ($op === 'age-sessions' && ($r['ok'] ?? false)) {
    // lib/boot.php sets upstream's session path and lifetime (48 h) and starts a session.
    require_once '../../lib/boot.php';
    $hours = max(0.0, min(240.0, (float) ($_GET['h'] ?? 0)));
    clearstatcache();
    $files = glob(session_save_path() . '/sess_*') ?: [];
    $aged = 0;
    foreach ($files as $f) {
        $m = filemtime($f);
        if ($m !== false && touch($f, (int) ($m - $hours * 3600))) {
            $aged++;
        }
    }
    $collected = session_gc();
    $r = ['ok' => true, 'aged' => $aged, 'collected' => $collected === false ? null : $collected, 'max_lifetime' => (int) ini_get('session.gc_maxlifetime')];
}
if ($op === 'packages' && ($r['ok'] ?? false)) {
    $names = ['cups-client', 'cups-common', 'libcups2'];
    $versions = [];
    foreach ($names as $name) {
        $versions[$name] = trim((string) shell_exec('dpkg-query -W -f \'${Version}\' ' . escapeshellarg($name) . ' 2>/dev/null'));
    }
    $held = preg_split('/\s+/', trim((string) shell_exec('apt-mark showhold 2>/dev/null'))) ?: [];
    $r = ['ok' => true, 'versions' => $versions, 'held' => array_values(array_intersect($names, $held))];
}
if (in_array($op, ['photo-file', 'photo-original-remove', 'main-log'], true) && ($r['ok'] ?? false)) {
    $name = basename((string) ($_GET['name'] ?? ''));
    $dirs = ['images' => 'data/images', 'tmp' => 'data/tmp'];
    if ($op === 'main-log') {
        $lines = @file(__DIR__ . '/../../var/log/main.log', FILE_IGNORE_NEW_LINES) ?: [];
        $r = ['ok' => true, 'lines' => array_slice($lines, -max(1, min(500, (int) ($_GET['n'] ?? 50))))];
    } elseif ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
        $r = ['ok' => false, 'error' => 'bad name'];
    } elseif ($op === 'photo-original-remove') {
        $f = __DIR__ . '/../../data/tmp/' . $name;
        $r = ['ok' => is_file($f) && unlink($f)];
    } else {
        $f = __DIR__ . '/../../' . ($dirs[(string) ($_GET['dir'] ?? '')] ?? 'none') . '/' . $name;
        $r = is_file($f) ? ['ok' => true, 'size' => filesize($f), 'sha256' => hash_file('sha256', $f)] : ['ok' => false, 'error' => 'no file'];
    }
}
http_response_code(($r['ok'] ?? false) ? 200 : 404);
echo json_encode($r);
