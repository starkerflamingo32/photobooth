<?php

// Slow WebDAV (FSD §8g.4 tests, FR-8g.9/8g.10): a proxy on :8098 in front of
// this server's WebDAV. URL http://webdav:8098/slow/<ms>/dav/... (the booth: https://webdav:8443/slow/..., the TLS front) holds every
// PUT <ms> milliseconds before passing it on (keep <ms> below the booth's
// 15 s stall limit, FR-8f.5); everything else passes at once.
// GET /log lists the finished PUTs, "<unix ms> <status> <path>" per line.

$log = '/tmp/slow-webdav.log';
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($uri === '/log') {
    header('Content-Type: text/plain');
    echo is_file($log) ? file_get_contents($log) : '';
    return;
}
if (!preg_match('#^/slow/(\d{1,6})(/.*)$#', $uri, $m)) {
    http_response_code(404);
    echo "use /slow/<ms>/dav/...\n";
    return;
}
$path = $m[2];
if ($method === 'PUT') {
    usleep((int) $m[1] * 1000);
}

$headers = [];
foreach (getallheaders() as $name => $value) {
    if (!in_array(strtolower($name), ['host', 'content-length', 'connection', 'expect', 'transfer-encoding'], true)) {
        $headers[] = $name . ': ' . $value;
    }
}
$body = file_get_contents('php://input');
$context = stream_context_create(['http' => [
    'method' => $method,
    'header' => $headers,
    'content' => $body,
    'ignore_errors' => true,
    'follow_location' => 0,
    'protocol_version' => 1.0,
]]);
$answer = @file_get_contents('http://127.0.0.1' . $path, false, $context);
$status = 502;
foreach ($http_response_header ?? [] as $i => $line) {
    if ($i === 0 && preg_match('#^HTTP/\S+ (\d{3})#', $line, $s)) {
        $status = (int) $s[1];
        continue;
    }
    if (preg_match('/^location:\s*(?:https?:\/\/[^\/]+)?(\/.*)$/i', $line, $loc)) {
        // Apache redirects a folder without its slash; keep the client on this proxy.
        // Behind the TLS front on :8443 (FSD NFR-15.14 tests) the booth came in over https.
        $scheme = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
        $line = 'Location: ' . $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'webdav:8098') . '/slow/' . $m[1] . $loc[1];
    }
    if (!preg_match('/^(transfer-encoding|connection|content-length|keep-alive):/i', $line)) {
        header($line, false);
    }
}
http_response_code($status);
if ($method === 'PUT') {
    file_put_contents($log, sprintf("%d %d %s\n", (int) (microtime(true) * 1000), $status, $path), FILE_APPEND | LOCK_EX);
}
echo $answer === false ? '' : $answer;
