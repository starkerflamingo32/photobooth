<?php

// Print state of booth-printd, polled every 500 ms (FSD §2.3, FR-7.2, FR-12b.6).
// Everyone gets what the guest print screen needs (`busy`, `screen`); the full
// state (evidence, raw messages, history) only with operator access (FR-12b.2).

require_once '../../lib/boot.php';

use Photobooth\Booth\Mode\LaptopMode;
use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Panel\PanelAnswer;
use Photobooth\Booth\Panel\StaffAccess;
use Photobooth\Booth\Print\Web\OperatorAccess;
use Photobooth\Booth\Print\Web\ScreenText;
use Photobooth\Booth\Print\Web\ServiceClient;
use Photobooth\Service\ConfigurationService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$config = ConfigurationService::getInstance()->getConfiguration();
$operator = OperatorAccess::allowed($config, $_SESSION);
$panel = Panel::create($config);
// Polled often: do not hold the session lock (print.php may hold it while it prepares an image).
session_write_close();
$state = ServiceClient::create()->readState();
// FR-7.24: changes when the admin panel saves the settings; booth pages reload on the idle start screen.
$configFile = __DIR__ . '/../../config/my.config.inc.php';
clearstatcache(true, $configFile);
$configVersion = is_file($configFile) ? filemtime($configFile) . '-' . filesize($configFile) : null;
$out = [
    'ok' => $state !== null,
    'now' => microtime(true),
    'busy' => (bool) ($state['busy'] ?? false),
    'screen' => ScreenText::forState($state),
    // Counter warnings for the printer status page, also while idle (FR-8.2, FR-8.4, FR-8.9).
    'supply_notices' => ScreenText::supplyNotices(is_array($state['supplies'] ?? null) ? $state['supplies'] : null),
    'operator' => $operator,
    'config' => $configVersion,
    // FSD §16b, FR-16b.3: the laptop's mode for the printer page.
    'mode' => LaptopMode::current(),
    // FSD §12c: held changes, pause, printing and mail switched off; whether this browser is the kiosk.
    'panel' => $panel->forKiosk() + [
        'kiosk' => KioskScreen::isKiosk($_SERVER),
        // FSD §12d: the problem staff can resolve at the booth screen, with standalone mode on.
        'staff' => StaffAccess::create($config)->offer($state),
    ],
];
if ($operator) {
    $out['state'] = $state;
    $out['operator_panel'] = PanelAnswer::build($panel, $state, $out['screen'], $out['supply_notices'], $out['now']);
}
echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
