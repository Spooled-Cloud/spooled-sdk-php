<?php

declare(strict_types=1);

/**
 * An SSE endpoint on a free local port, printed as the first line. It takes its
 * time before it answers and between two events, then ends the stream. The one
 * argument says whether the body is `chunked`, ends with the connection, or is
 * `quiet`: the answer comes at once and nothing follows it.
 */
$server = stream_socket_server('tcp://127.0.0.1:0');
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

$connection = stream_socket_accept($server, 30);
while (!in_array(fgets($connection), ["\r\n", false], true)) {
}

$chunked = ($argv[1] ?? '') === 'chunked';
$send = static function (string $text) use ($connection, $chunked): void {
    fwrite($connection, $chunked ? dechex(strlen($text)) . "\r\n" . $text . "\r\n" : $text);
};

if (($argv[1] ?? '') === 'quiet') {
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");
    sleep(30);
    exit;
}

usleep(1_600_000);
fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n"
    . ($chunked ? "Transfer-Encoding: chunked\r\n" : '') . "\r\n");
foreach (['first', 'second'] as $word) {
    usleep(1_600_000);
    // In two parts, so that a read gives up in the middle of a line.
    $send('data: {"word"');
    usleep(1_300_000);
    $send(":\"{$word}\"}\n\n");
}
if ($chunked) {
    fwrite($connection, "0\r\n\r\n");
}
