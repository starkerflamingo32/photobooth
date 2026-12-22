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
// ?op=photo-fixture&dir=images|tmp&name=F&w=6000&h=4000 replaces a stored photo file with a JPEG of that size
// (a non-picture with &w=0); ?op=mail-copies lists the mail copies (size, SHA-256, width, height, estimated
// quality, age); ?op=mail-copy-age&s=900 makes them s seconds older and sweeps; ?op=mail-copy-procs lists the
// running copy processes with their nice value and I/O class (FSD §8d, FR-8d.5–8d.8).
// ?op=mode&m=event|dev|none writes the laptop mode file as booth-mode would; with &app=1 it also runs
// bin/booth-mode-app for that mode (FSD §16b tests; the test image makes the mode folder writable).
// ?op=mode-status runs bin/booth-mode-app status and answers its JSON line (FR-16b.14 (g) loglevel item).
// ?op=admin-mail runs bin/booth-print-mail with a test mail as booth-mode event does (no account: admin
// account first, FR-16b.14, FR-8c.29); answers its exit code and stderr (FSD §8c tests).
// ?op=mail-pause&s=900 makes the guest mail account's pause s seconds older (FR-8e.14); answers whether it
// was there and whether it still holds.
// ?op=print-file&name=F returns the newest print image of photo F (data/print/<F without .jpg>-*.jpg) as a
// base64 PNG, for reading its QR code (FSD §8g tests, FR-8g.17).
// ?op=random-fail&on=1|0 makes the secure random source of photo names fail or work again; ?op=reset also
// makes it work again; ?op=photo-list lists the file names in data/images, data/thumbs, data/tmp and
// data/print (FSD §8h tests, FR-8h.4, FR-8h.6); ?op=config-check runs bin/booth-config-check and answers its
// exit code and lines (FR-8h.10, FR-8h.11, NFR-15.13); ?op=webdav-url&url=U writes webdav.url into the
// config file as an edit by hand would, past the admin panel's https rule (NFR-15.14 tests); ?op=webdav-old
// adds the WebDAV settings of a version before v0.88 (baseFolder old-base, folder, title, urlTemplate,
// create_webpage on, template_location) to the config file as written, unprocessed (FR-8f.10 test).
// ?op=usb&printer=1&camera=0 puts the devices on the test stack's USB bus (a folder like
// /sys/bus/usb/devices), without parameters the bus cannot be read; ?op=net-probe&to=127.0.0.1:9 changes
// where the internet check connects to until the next reset; ?op=upload-age&s=900 queues an upload job
// s seconds old, &s=0 removes it; ?op=panel-config (body: {"section.name": value}) writes settings into the
// configuration at once, as the admin panel's save does; answers the panel's settings as they are then
// (FSD §12c tests). ?op=panel-commands&on=1 puts recording stubs in place of the reboot and shutdown
// commands, &on=0 takes them away; answers what they recorded. ?op=staff-age&s= lets s seconds pass for the PIN
// lock and the open staff view; ?op=staff-pin-remove takes the PIN out of the configuration (FSD §12d tests).
// ?op=push&on=1 sets up a notification server that is ?op=push-sink here, &on=0 takes it away; answers the messages.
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
    'photo-fixture' => ['op' => 'test-set'],
    'mail-copies' => ['op' => 'test-set'],
    'mail-copy-age' => ['op' => 'test-set'],
    'mail-copy-procs' => ['op' => 'test-set'],
    'mode' => ['op' => 'test-set'],
    'mode-status' => ['op' => 'test-set'],
    'power' => ['op' => 'test-set'],
    'admin-mail' => ['op' => 'test-set'],
    'mail-pause' => ['op' => 'test-set'],
    'print-file' => ['op' => 'test-set'],
    'random-fail' => ['op' => 'test-set'],
    'photo-list' => ['op' => 'test-set'],
    'config-check' => ['op' => 'test-set'],
    'webdav-url' => ['op' => 'test-set'],
    'webdav-old' => ['op' => 'test-set'],
    'usb' => ['op' => 'test-set'],
    'net-probe' => ['op' => 'test-set', 'net_probe' => (string) ($_GET['to'] ?? '')],
    'upload-age' => ['op' => 'test-set'],
    'panel-config' => ['op' => 'test-set'],
    'panel-commands' => ['op' => 'test-set'],
    'staff-age' => ['op' => 'test-set'],
    'push' => ['op' => 'test-set'],
    'push-sink' => ['op' => 'test-set'],
    'staff-pin-remove' => ['op' => 'test-set'],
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
if (($op === 'random-fail' || $op === 'reset') && ($r['ok'] ?? false)) {
    $flag = \Photobooth\Booth\Naming\SecureName::failFlagPath();
    $on = $op === 'random-fail' && ($_GET['on'] ?? '1') === '1';
    $done = $on ? file_put_contents($flag, "1\n") !== false : (!is_file($flag) || unlink($flag));
    if ($op === 'random-fail') {
        $r = ['ok' => $done, 'failing' => is_file($flag)];
    } elseif (!$done) {
        $r = ['ok' => false, 'error' => 'random-fail flag not removed'];
    }
}
if ($op === 'webdav-url' && ($r['ok'] ?? false)) {
    $userFile = dirname(__DIR__, 2) . '/config/my.config.inc.php';
    $user = is_file($userFile) ? (include $userFile) : [];
    $user = is_array($user) ? $user : [];
    $user['webdav']['url'] = (string) ($_GET['url'] ?? '');
    (new \Photobooth\Service\ConfigurationService())->update($user);
    $r = ['ok' => true, 'url' => $user['webdav']['url']];
}
if ($op === 'webdav-old' && ($r['ok'] ?? false)) {
    $userFile = dirname(__DIR__, 2) . '/config/my.config.inc.php';
    $user = is_file($userFile) ? (include $userFile) : [];
    $user = is_array($user) ? $user : [];
    $user['webdav'] = array_merge($user['webdav'] ?? [], [
        'baseFolder' => 'old-base',
        'folder' => 'old-folder',
        'title' => 'Old Title',
        'urlTemplate' => '%website%/%folder%/%title%',
        'create_webpage' => true,
        'template_location' => 'resources/template/index.php',
    ]);
    $done = file_put_contents($userFile, "<?php\n\nreturn " . \Photobooth\Utility\ArrayUtility::export($user) . ";\n") !== false;
    \Photobooth\Helper::clearCache($userFile);
    $r = ['ok' => $done, 'webdav' => $user['webdav']];
}
if (($op === 'usb' || $op === 'reset') && ($r['ok'] ?? false)) {
    $dir = (string) getenv('BOOTH_USB_DIR');
    if (str_starts_with($dir, '/run/')) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
    // vendor, interface class: the SELPHY CP1300 and a Canon camera (PTP).
    $devices = ['printer' => ['1-2', '04a9', '07'], 'camera' => ['1-3', '04a9', '06']];
    foreach ($op === 'usb' ? $devices : [] as $name => [$port, $vendor, $class]) {
        if (!isset($_GET[$name])) {
            continue;
        }
        @mkdir($dir, 0775, true);
        if ($_GET[$name] === '1') {
            mkdir($dir . '/' . $port);
            file_put_contents($dir . '/' . $port . '/idVendor', $vendor . "\n");
            mkdir($dir . '/' . $port . ':1.0');
            file_put_contents($dir . '/' . $port . ':1.0/bInterfaceClass', $class . "\n");
        }
    }
    if ($op === 'usb') {
        $r = ['ok' => true, 'usb' => \Photobooth\Booth\Panel\LaptopStatus::usb()];
    }
}
if ($op === 'panel-config' && ($r['ok'] ?? false)) {
    require_once '../../lib/boot.php';
    $userFile = dirname(__DIR__, 2) . '/config/my.config.inc.php';
    $user = is_file($userFile) ? (include $userFile) : [];
    $user = is_array($user) ? $user : [];
    $values = json_decode((string) file_get_contents('php://input'), true);
    foreach (is_array($values) ? $values : [] as $key => $value) {
        $user = \Photobooth\Booth\Panel\PanelSettings::intoConfig((string) $key, $value, $user);
    }
    $service = new \Photobooth\Service\ConfigurationService();
    if (is_array($values) && $values !== []) {
        $service->update($user);
        $service = new \Photobooth\Service\ConfigurationService();
    }
    $now = [];
    foreach (array_keys(\Photobooth\Booth\Panel\PanelSettings::ALL) as $key) {
        $now[$key] = \Photobooth\Booth\Panel\PanelSettings::fromConfig($key, $service->getConfiguration());
    }
    $r = ['ok' => true, 'settings' => $now];
}
if ($op === 'panel-commands' && ($r['ok'] ?? false)) {
    require_once '../../lib/boot.php';
    $record = '/run/booth-power/commands';
    if (isset($_GET['on'])) {
        $userFile = dirname(__DIR__, 2) . '/config/my.config.inc.php';
        $user = is_file($userFile) ? (include $userFile) : [];
        $user = is_array($user) ? $user : [];
        foreach (['reboot', 'shutdown'] as $name) {
            if ($_GET['on'] === '1') {
                $user['commands'][$name] = 'echo ' . $name . ' >> ' . $record;
            } else {
                unset($user['commands'][$name]);
            }
        }
        (new \Photobooth\Service\ConfigurationService())->update($user);
        @unlink($record);
    }
    $r = ['ok' => true, 'ran' => @file($record, FILE_IGNORE_NEW_LINES) ?: []];
}
if (($op === 'push' || $op === 'push-sink') && ($r['ok'] ?? false)) {
    $sink = '/run/booth-power/push-messages';
    if ($op === 'push-sink') {
        $message = ['title' => $_SERVER['HTTP_TITLE'] ?? '', 'body' => (string) file_get_contents('php://input')];
        file_put_contents($sink, json_encode($message, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    } elseif (isset($_GET['on'])) {
        @unlink($sink);
        $_GET['on'] === '1'
            ? file_put_contents('/run/booth-power/push', 'http://127.0.0.1/api/booth/test.php?op=push-sink')
            : @unlink('/run/booth-power/push');
    }
    $r = ['ok' => true, 'messages' => array_map(static fn (string $l): mixed => json_decode($l, true), @file($sink, FILE_IGNORE_NEW_LINES) ?: [])];
}
if ($op === 'staff-pin-remove' && ($r['ok'] ?? false)) {
    require_once '../../lib/boot.php';
    $userFile = dirname(__DIR__, 2) . '/config/my.config.inc.php';
    $user = is_file($userFile) ? (include $userFile) : [];
    $user = is_array($user) ? $user : [];
    unset($user['login']['staff_pin']);
    (new \Photobooth\Service\ConfigurationService())->update($user);
}
if ($op === 'staff-age' && ($r['ok'] ?? false)) {
    require_once '../../lib/boot.php';
    \Photobooth\Booth\Panel\PanelStore::create()->update(static function (array &$s): void {
        foreach (['locked_until', 'input'] as $key) {
            if (isset($s[$key])) {
                $s[$key] -= (float) ($_GET['s'] ?? 0);
            }
        }
    }, 'staff');
}
if ($op === 'upload-age' && ($r['ok'] ?? false)) {
    $job = dirname(__DIR__, 2) . '/data/booth-upload/jobs/000000000000-test-age.jpg';
    $s = (int) ($_GET['s'] ?? 0);
    if ($s > 0) {
        @mkdir($job, 0775, true);
        $r = ['ok' => touch($job, time() - $s)];
    } else {
        $r = ['ok' => !is_dir($job) || rmdir($job)];
    }
}
if ($op === 'config-check' && ($r['ok'] ?? false)) {
    exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/booth-config-check') . ' 2>&1', $out, $code);
    $r = ['ok' => true, 'exit' => $code, 'lines' => $out];
}
if ($op === 'photo-list' && ($r['ok'] ?? false)) {
    $r = ['ok' => true];
    foreach (['images', 'thumbs', 'tmp', 'print'] as $d) {
        $r[$d] = array_values(array_map('basename', array_filter(glob(__DIR__ . '/../../data/' . $d . '/*') ?: [], 'is_file')));
    }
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
if ($op === 'print-file' && ($r['ok'] ?? false)) {
    $name = basename((string) ($_GET['name'] ?? ''));
    $files = preg_match('/^[A-Za-z0-9._-]+\.jpg$/', $name) ? (glob(__DIR__ . '/../../data/print/' . substr($name, 0, -4) . '-*.jpg') ?: []) : [];
    usort($files, fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
    $image = $files !== [] ? @imagecreatefromjpeg($files[0]) : false;
    if ($image instanceof \GdImage) {
        ob_start();
        imagepng($image);
        $r = ['ok' => true, 'file' => basename($files[0]), 'png' => base64_encode((string) ob_get_clean())];
    } else {
        $r = ['ok' => false, 'error' => 'no print file'];
    }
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
if ($op === 'photo-fixture' && ($r['ok'] ?? false)) {
    $name = basename((string) ($_GET['name'] ?? ''));
    $dir = ['images' => 'data/images', 'tmp' => 'data/tmp'][(string) ($_GET['dir'] ?? '')] ?? null;
    $w = max(0, min(8000, (int) ($_GET['w'] ?? 0)));
    $h = max(1, min(8000, (int) ($_GET['h'] ?? 1)));
    if ($dir === null || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
        $r = ['ok' => false, 'error' => 'bad name'];
    } else {
        $f = __DIR__ . '/../../' . $dir . '/' . $name;
        if ($w === 0) {
            $ok = file_put_contents($f, "not a picture\n") !== false;
        } else {
            // A busy picture (noise on a gradient), so the JPEG has a realistic size.
            $py = 'import sys,os;from PIL import Image;w,h=int(sys.argv[2]),int(sys.argv[3]);'
                . 'g=Image.linear_gradient("L").resize((w,h));n=Image.frombytes("L",(w,h),os.urandom(w*h));'
                . 'Image.merge("RGB",(g,n,Image.blend(g,n,0.5))).save(sys.argv[1],"JPEG",quality=95)';
            exec('python3 -c ' . escapeshellarg($py) . ' ' . escapeshellarg($f) . ' ' . $w . ' ' . $h . ' 2>&1', $out, $code);
            $ok = $code === 0;
        }
        $r = $ok ? ['ok' => true, 'size' => filesize($f), 'sha256' => hash_file('sha256', $f)] : ['ok' => false, 'error' => 'fixture failed'];
    }
}
if (in_array($op, ['mail-copies', 'mail-copy-age'], true) && ($r['ok'] ?? false)) {
    $copies = \Photobooth\Booth\Mail\MailCopies::create(dirname(__DIR__, 2));
    if ($op === 'mail-copy-age') {
        $s = max(0, min(86400, (int) ($_GET['s'] ?? 0)));
        foreach (glob($copies->dir() . '/*') ?: [] as $f) {
            $m = filemtime($f);
            if ($m !== false) {
                touch($f, $m - $s);
            }
        }
        $r = ['ok' => true, 'deleted' => $copies->sweep()];
    } else {
        $list = [];
        foreach (glob($copies->dir() . '/*') ?: [] as $f) {
            $info = json_decode((string) shell_exec('python3 ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/booth-mail-copy') . ' --info ' . escapeshellarg($f) . ' 2>/dev/null'), true);
            $list[] = ['name' => basename($f), 'size' => filesize($f), 'sha256' => hash_file('sha256', $f), 'age' => time() - (int) filemtime($f)] + (is_array($info) ? $info : []);
        }
        $r = ['ok' => true, 'dir' => $copies->dir(), 'copies' => $list];
    }
}
if ($op === 'mail-copy-procs' && ($r['ok'] ?? false)) {
    $procs = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $c) {
        $cmd = str_replace("\0", ' ', trim((string) @file_get_contents($c), "\0"));
        if (!str_contains($cmd, 'booth-mail-copy') || str_starts_with($cmd, 'sh ') || str_starts_with($cmd, 'nice ') || str_starts_with($cmd, 'ionice ')) {
            continue;
        }
        $pid = (int) basename(dirname($c));
        $stat = (string) @file_get_contents("/proc/$pid/stat");
        $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
        $procs[] = ['pid' => $pid, 'cmd' => $cmd, 'nice' => (int) ($fields[16] ?? 0), 'io' => trim((string) shell_exec('ionice -p ' . $pid . ' 2>/dev/null'))];
    }
    $r = ['ok' => true, 'procs' => $procs];
}
if ($op === 'mode' && ($r['ok'] ?? false)) {
    $m = (string) ($_GET['m'] ?? '');
    $file = \Photobooth\Booth\Mode\LaptopMode::FILE;
    if (!in_array($m, ['event', 'dev', 'none'], true)) {
        $r = ['ok' => false, 'error' => 'bad mode'];
    } else {
        $ok = $m === 'none' ? (!is_file($file) || unlink($file)) : file_put_contents($file, $m . "\n") !== false;
        $r = ['ok' => $ok, 'mode' => \Photobooth\Booth\Mode\LaptopMode::current()];
        if ($ok && $m !== 'none' && ($_GET['app'] ?? '') === '1') {
            exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/booth-mode-app') . ' ' . $m . ' 2>&1', $out, $code);
            $r['app'] = ['exit' => $code, 'out' => $out];
            $r['ok'] = $code === 0;
        }
    }
}
// FR-16b.17: the power watch's state as booth-power writes it on the laptop, with the
// cut started `ago` seconds before now (mains=1: no cut; clear=1: no file).
if ($op === 'power' && ($r['ok'] ?? false)) {
    $file = \Photobooth\Booth\Mode\PowerCut::FILE;
    if (($_GET['clear'] ?? '') === '1') {
        $r = ['ok' => !is_file($file) || unlink($file)];
    } else {
        $now = time();
        $mains = ($_GET['mains'] ?? '0') === '1';
        $since = $mains ? null : $now - (int) ($_GET['ago'] ?? 0);
        $state = [
            'mains' => $mains,
            'since' => $since,
            'charge' => isset($_GET['charge']) ? (int) $_GET['charge'] : 80,
            'shutdown_at' => $since === null ? null : $since + 900,
            'mode' => \Photobooth\Booth\Mode\LaptopMode::current(),
            'updated' => $now - (int) ($_GET['age'] ?? 0),
        ];
        $r = ['ok' => file_put_contents($file, json_encode($state) . "\n") !== false, 'state' => $state];
    }
}
if ($op === 'mode-status' && ($r['ok'] ?? false)) {
    exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/booth-mode-app') . ' status 2>&1', $out, $code);
    $r = ['ok' => $code === 0, 'exit' => $code, 'status' => json_decode((string) ($out[0] ?? ''), true), 'out' => $out];
}
if ($op === 'mail-pause' && ($r['ok'] ?? false)) {
    $pause = \Photobooth\Booth\Mail\GuestAccountPause::forBooth();
    $r = ['ok' => true, 'found' => $pause->age((float) ($_GET['s'] ?? 0)), 'active' => $pause->active((float) time())];
}
if ($op === 'admin-mail' && ($r['ok'] ?? false)) {
    $msg = (string) tempnam(sys_get_temp_dir(), 'booth-admin-mail-');
    file_put_contents($msg, (string) json_encode(['subject' => 'Photobooth: Event-Modus aktiv', 'body' => 'Testmail (test stack).']));
    exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/booth-print-mail') . ' ' . escapeshellarg($msg) . ' 2>&1', $out, $code);
    @unlink($msg);
    $r = ['ok' => true, 'exit' => $code, 'out' => $out];
}
http_response_code(($r['ok'] ?? false) ? 200 : 404);
echo json_encode($r);
