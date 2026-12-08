<?php

/*
| Local HTTPS server for the real-TLS JWKS transport tests (tests/Feature/Security/
| JwksTransportTest.php). Run as a child process:
|
|   php tls-server.php <mode> <pem: cert + key> <ready file> <log file>
|
| It binds 127.0.0.1 on a free port, writes the port to <ready file>, and appends one JSON
| line per request it reads to <log file> ({"host": ..., "path": ...}). It serves until it
| is killed. Modes:
|   size:<n>         200 with exactly n bytes of JSON-ish filler (Content-Length set)
|   json:<file>      200 with the contents of <file>
|   redirect:<url>   302 to <url>
|   stall-tls        accepts TCP and never answers (the TLS handshake never completes)
|   drip             200 headers (Content-Length 100000), then 1 byte every 0.5 s
|   endless          200 chunked, 8 KiB chunks until the client goes away
*/

[$script, $mode, $pem, $readyFile, $logFile] = $argv + [null, null, null, null, null];

if (! is_string($mode) || ! is_string($pem) || ! is_string($readyFile) || ! is_string($logFile)) {
    fwrite(STDERR, "usage: php tls-server.php <mode> <pem> <ready file> <log file>\n");
    exit(2);
}

$tls = $mode !== 'stall-tls';
$context = stream_context_create(['ssl' => [
    'local_cert' => $pem,
    'verify_peer' => false,
    'allow_self_signed' => true,
]]);

$server = stream_socket_server(($tls ? 'tls' : 'tcp').'://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "listen failed: {$error}\n");
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
file_put_contents($readyFile.'.tmp', substr($name, strrpos($name, ':') + 1));
rename($readyFile.'.tmp', $readyFile);

$held = [];

while (true) {
    // A failed handshake (the client rejected the certificate) returns false: keep serving.
    $client = @stream_socket_accept($server, -1);

    if ($client === false) {
        continue;
    }

    if (! $tls) {
        $held[] = $client; // never answer; keep the socket open

        continue;
    }

    stream_set_timeout($client, 10);
    $request = '';

    while (! str_contains($request, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $request .= $line;
    }

    // With TLS 1.3 the server side of the handshake can finish before the client rejects the
    // certificate; the client then closes without sending a request. Only real requests count.
    if (preg_match('/^GET (\S+) HTTP/', $request, $path) !== 1) {
        @fclose($client);

        continue;
    }

    preg_match('/^Host: (\S+)\r$/mi', $request, $host);
    file_put_contents($logFile, json_encode(['host' => $host[1] ?? null, 'path' => $path[1] ?? null])."\n", FILE_APPEND | LOCK_EX);

    [$kind, $argument] = explode(':', $mode, 2) + [1 => ''];

    switch ($kind) {
        case 'size':
            $body = str_repeat('a', (int) $argument);
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
            break;
        case 'json':
            $body = (string) file_get_contents($argument);
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
            break;
        case 'redirect':
            @fwrite($client, "HTTP/1.1 302 Found\r\nLocation: {$argument}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            break;
        case 'drip':
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 100000\r\nConnection: close\r\n\r\n");
            while ((int) @fwrite($client, '{') > 0) {
                usleep(500_000);
            }
            break;
        case 'endless':
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
            $chunk = dechex(8192)."\r\n".str_repeat('a', 8192)."\r\n";
            while ((int) @fwrite($client, $chunk) > 0) {
                // until the client aborts
            }
            break;
    }

    @fclose($client);
}
