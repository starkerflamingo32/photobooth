<?php

// Test connection of the WebDAV upload (booth FSD FR-8f.6): lists the server
// URL with the login, using the values in the admin form (not yet saved);
// fields left out of the form keep their saved values. Admin only.

/** @var array $config */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageService;

header('Content-Type: application/json');

checkCsrfOrFail($_POST);

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$webdav = $config['webdav'];
$posted = is_array($_POST['webdav'] ?? null) ? $_POST['webdav'] : [];
foreach (['url', 'username', 'password', 'baseFolder'] as $key) {
    if (isset($posted[$key]) && is_string($posted[$key])) {
        $webdav[$key] = $posted[$key];
    }
}

$missing = [];
$url = trim((string) $webdav['url']);
if ($url === '' || !preg_match('#^https?://[^/\s]+#i', $url)) {
    $missing[] = 'url';
} elseif (!RemoteStorageService::isHttpsUrl($url)) {
    // Booth (FSD NFR-15.14, NFR-15.16): nothing is sent to an address that is not https://.
    echo json_encode([
        'response' => 'error',
        'message' => 'webdav:https_required',
        'missing' => ['url'],
    ]);
    exit();
}
if ($missing !== []) {
    echo json_encode([
        'response' => 'error',
        'message' => 'webdav:missing_parameters',
        'missing' => $missing,
    ]);
    exit();
}

$connected = (new RemoteStorageService(RemoteStorageService::SECTION_WEBDAV, $webdav))->testConnection();
echo json_encode([
    'response' => $connected ? 'success' : 'error',
    'message' => $connected ? 'webdav:connected' : 'webdav:no_connection',
    'missing' => [],
]);
exit();
