<?php

// The test WebDAV server's request logs for the runner (FSD NFR-15.14, NFR-15.15 tests):
// GET /_logs/<name>, name http or tls-<port>; one "<method> <path> <status> auth=<yes|->" per line.
$name = basename((string) ($_SERVER['PATH_INFO'] ?? ''));
if (!preg_match('/^(http|tls-\d{3,4})$/', $name) || !is_file("/var/log/booth/$name.log")) {
    http_response_code(404);
    return;
}
header('Content-Type: text/plain');
readfile("/var/log/booth/$name.log");
