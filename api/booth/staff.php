<?php

// Standalone mode on the booth screen (FSD §12d): POST {op, csrf, …}, only from the kiosk itself and only
// while standalone mode is on and a printer problem is open.
//   pin      {pin}                      the right PIN answers {key} for this problem (FR-12d.4, FR-12d.6)
//   view     {key, input}               the problem: cause, hint, counts, what "Foto fehlt" asks for
//   supply   {key, kind, value}         "Papier nachgefüllt" / "Farbkassette gewechselt"
//   decide   {key, decision, request, copy, via}
//   release  {key}                      the stopped queue no copy waits on
//   close    {key}
// The key is no login: nothing else accepts it.

require_once '../../lib/boot.php';

use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\StaffAccess;
use Photobooth\Booth\Print\Web\OperatorEndpoint;
use Photobooth\Booth\Print\Web\ScreenText;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Booth\Print\Web\ServiceUnavailable;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$answer = static function (array $r, int $status = 200): never {
    http_response_code($status);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
};
$input = OperatorEndpoint::input();
$csrf = (string) ($_SESSION['csrf'] ?? '');
session_write_close();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $answer(['ok' => false, 'error' => 'method'], 405);
}
if (!KioskScreen::isKiosk($_SERVER) || $csrf === '' || !hash_equals($csrf, (string) ($input['csrf'] ?? ''))) {
    $answer(['ok' => false, 'error' => 'refused'], 403);
}
$now = microtime(true);
$staff = StaffAccess::create(ConfigurationService::getInstance()->getConfiguration());
$client = ServiceClient::create();
$state = $client->readState();
$problem = StaffAccess::problem($state);
if (!$staff->on() || $problem === null) {
    $staff->close();
    $answer(['ok' => false, 'error' => 'no-problem']);
}
$op = (string) ($input['op'] ?? '');
if ($op === 'pin') {
    $answer($staff->enter((string) ($input['pin'] ?? ''), $now));
}
// Every operation is an input of staff; a view only when the page says so.
if (!$staff->open((string) ($input['key'] ?? ''), $op !== 'view' || ($input['input'] ?? false) === true, $now)) {
    $answer(['ok' => false, 'error' => 'closed']);
}

try {
    switch ($op) {
        case 'view':
            $screen = ScreenText::forState($state);
            $supplies = is_array($state['supplies'] ?? null) ? $state['supplies'] : [];
            $r = ['ok' => true, 'problem' => $problem + [
                'text' => $problem['kind'] === 'queue' ? 'Druckwarteschlange angehalten' : (string) ($screen['text'] ?? ''),
                // The hints name the phone; here everything is entered on this screen (Appendix B).
                'hint' => isset($screen['hint']) ? str_replace('am Handy', 'hier', (string) $screen['hint']) : null,
            ], 'supplies' => [
                'paper' => $supplies['paper'] ?? null,
                'prints' => $supplies['prints'] ?? null,
                'defaults' => $supplies['defaults'] ?? null,
            ]];
            break;
        case 'supply':
            $kind = (string) ($input['kind'] ?? '');
            $value = is_int($input['value'] ?? null) ? $input['value'] : null;
            $r = $client->call(['op' => 'set-supply', 'kind' => $kind, 'value' => $value, 'browser' => StaffAccess::SOURCE]);
            if ($r['ok'] ?? false) {
                $staff->log('staff-supply', $now, ['key' => $kind, 'new' => $value]);
            }
            break;
        case 'decide':
            $decision = (string) ($input['decision'] ?? '');
            $r = $client->call([
                'op' => 'decide',
                'decision' => $decision,
                'request' => (string) ($input['request'] ?? ''),
                'copy' => (int) ($input['copy'] ?? 0),
                'via' => (string) ($input['via'] ?? 'confirm'),
                'browser' => StaffAccess::SOURCE,
            ]);
            if ($r['ok'] ?? false) {
                $staff->log('staff-decision', $now, ['new' => $decision]);
            }
            break;
        case 'release':
            $r = $client->call(['op' => 'release-queue', 'browser' => StaffAccess::SOURCE]);
            if ($r['ok'] ?? false) {
                $staff->log('staff-release', $now);
            }
            break;
        case 'close':
            $staff->close();
            $r = ['ok' => true];
            break;
        default:
            $answer(['ok' => false, 'error' => 'op'], 400);
    }
} catch (ServiceUnavailable) {
    $answer(['ok' => false, 'error' => 'service'], 503);
}
$answer($r);
