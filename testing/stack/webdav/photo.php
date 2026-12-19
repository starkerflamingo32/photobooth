<?php

// Download script of the test WebDAV server's public website, like a webspace's photo.php (FSD FR-8f.7 test):
// GET /photo.php?f=<path/name.jpg> sends that file below the WebDAV root (/var/www/dav), 404 for anything else.
$f = (string) ($_GET['f'] ?? '');
$root = '/var/www/dav';
$file = realpath($root . '/' . $f);
if ($f === '' || $file === false || !str_starts_with($file, $root . '/') || !is_file($file)) {
    http_response_code(404);
    return;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($file));
readfile($file);
