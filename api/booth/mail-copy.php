<?php

// Mail copies made in advance (FSD §8d, FR-8d.7): the guest's mail dialog posts
// {image, csrf} when it opens; the copies of that photo's attachments are made
// in the background at the lowest priority (FR-8d.8). Answers at once.

/** @var array $config */

require_once '../../lib/boot.php';

use Photobooth\Booth\Mail\MailCopies;
use Photobooth\Service\DatabaseManagerService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
checkCsrfOrFail($_POST);
session_write_close();

$image = basename((string) ($_POST['image'] ?? ''));
if ($image === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $image) || !DatabaseManagerService::getInstance()->isInDB($image)) {
    echo json_encode(['ok' => false, 'error' => 'image']);
    exit;
}
// Stored addresses send no mail (mail.send_all_later): nothing to prepare.
if (!($config['mail']['enabled'] ?? false) || ($config['mail']['send_all_later'] ?? false)) {
    echo json_encode(['ok' => true, 'started' => false]);
    exit;
}
MailCopies::startBackground(dirname(__DIR__, 2), 'prepare', $image);
echo json_encode(['ok' => true, 'started' => true]);
