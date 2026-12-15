<?php

// Accepts TCP connections on :8099 and never answers (FSD FR-8e.5 stall test).
$server = stream_socket_server('tcp://0.0.0.0:8099', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "silent server: $error\n");
    exit(1);
}
$held = [];
while (true) {
    $client = @stream_socket_accept($server, -1);
    if ($client !== false) {
        $held[] = $client;
        if (count($held) > 100) {
            fclose(array_shift($held));
        }
    }
}
