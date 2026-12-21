<?php

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
if (!$server) {
    throw new RuntimeException('Cannot listen');
}
file_put_contents('endpoint', 'http://' . stream_socket_get_name($server, false));
for ($i = 1; $client = stream_socket_accept($server, 15); $i++) {
    stream_set_timeout($client, 5);
    $length = 0;
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        if (preg_match('/^Content-Length: (\d+)/i', $line, $match)) {
            $length = (int)$match[1];
        }
    }
    $body = stream_get_contents($client, $length);
    if (!$length || $body === false || strlen($body) !== $length) {
        throw new RuntimeException('Incomplete HTTP request');
    }
    file_put_contents("body-$i", $body);
    if ($i === 1) {
        sleep(3);
    }
    // Drop connections without a response during the simulated outage.
    if (is_file('offline')) {
        touch("failed-$i");
    } else {
        fwrite($client, "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");
    }
    fclose($client);
}
