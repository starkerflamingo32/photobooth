<?php

// State of the upload a photo's QR code points to (FSD §8g.4, FR-8g.11–8g.15):
// GET ?photo=<name> -> {"qr": "pending" | "done" | "failed" | "none",
// "sections": {"ftp" | "webdav": "pending" | "done" | "failed"}}.
// "none": no upload feeds the QR (qr.url) or nothing is known; show the QR.
// Read-only, no login, nothing secret: guest pages poll it.

require_once '../../lib/boot.php';

use Photobooth\Booth\Upload\UploadQueue;

header('Content-Type: application/json');
header('Cache-Control: no-store');
session_write_close();

$photo = (string) ($_GET['photo'] ?? '');
$queue = UploadQueue::create(dirname(__DIR__, 2));
echo json_encode(['qr' => $queue->qrState($photo), 'sections' => (object) $queue->sections($photo)]);
