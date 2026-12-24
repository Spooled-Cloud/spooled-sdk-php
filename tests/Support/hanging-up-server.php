<?php

declare(strict_types=1);

/**
 * An HTTP server on a free local port, printed as the first line. It answers the
 * first request of a connection and keeps the connection open; when a second one
 * arrives there, it reads it and hangs up without an answer, like a server that is
 * killed while it works. Every request it has read is one line on stdout.
 */
$server = stream_socket_server('tcp://127.0.0.1:0');
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

/** @var array<int, resource> $connections */
$connections = [];
$received = [];
$answered = [];
$endsAt = time() + 30;
while (time() < $endsAt) {
    $readable = [$server, ...$connections];
    $write = $except = null;
    if (!stream_select($readable, $write, $except, 1)) {
        continue;
    }
    foreach ($readable as $socket) {
        if ($socket === $server) {
            $connection = stream_socket_accept($server);
            stream_set_blocking($connection, false);
            $connections[(int) $connection] = $connection;
            $received[(int) $connection] = '';
            continue;
        }

        $id = (int) $socket;
        $data = (string) fread($socket, 65_536);
        $received[$id] .= $data;
        if ($data === '' && feof($socket)) {
            fclose($socket);
            unset($connections[$id], $received[$id], $answered[$id]);
            continue;
        }

        [$head, $body] = explode("\r\n\r\n", $received[$id], 2) + [1 => ''];
        if (stripos($head, 'Expect: 100-continue') !== false && $body === '' && str_ends_with($received[$id], "\r\n\r\n")) {
            fwrite($socket, "HTTP/1.1 100 Continue\r\n\r\n");
        }
        preg_match('/^Content-Length: (\d+)/mi', $head, $length);
        if (!str_contains($received[$id], "\r\n\r\n") || strlen($body) < (int) ($length[1] ?? 0)) {
            continue;
        }

        echo strtok($head, "\r\n"), ' (', count($connections), " open)\n";
        $received[$id] = '';
        if (isset($answered[$id])) {
            fclose($socket);
            unset($connections[$id], $received[$id], $answered[$id]);
            continue;
        }
        $answered[$id] = true;
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 10\r\n\r\n{\"id\":\"j\"}");
    }
}
