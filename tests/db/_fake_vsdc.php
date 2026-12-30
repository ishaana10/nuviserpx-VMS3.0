<?php
// Fake V-SDC over mutual TLS. argv: state directory holding server.pem, server.key and ca.pem. Behaviour is read from
// state/mode (ok | drop | slow | badbody) on every request. Prints the port, then logs one JSON line per request.
$dir = $argv[1];
$ctx = stream_context_create(['ssl' => ['local_cert' => "$dir/server.pem", 'local_pk' => "$dir/server.key", 'cafile' => "$dir/ca.pem",
    'verify_peer' => true, 'verify_peer_name' => false, 'capture_peer_cert' => true]]);
$srv = stream_socket_server('tcp://127.0.0.1:0', $e, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
file_put_contents("$dir/port", substr(strrchr(stream_socket_get_name($srv, false), ':'), 1));
$signed = [];
$n = 0;
while (true) {
    $s = @stream_socket_accept($srv, 600);
    if (!$s) continue;
    stream_set_blocking($s, true);
    if (@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) { fclose($s); continue; }
    $peer = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
    if (!$peer) { fclose($s); continue; }   // no client certificate, no service
    $head = '';
    while (($l = fgets($s)) !== false && $l !== "\r\n") $head .= $l;
    if (!preg_match('#^(\S+) (\S+)#', $head, $m)) { fclose($s); continue; }   // client gave up after the handshake
    $len = preg_match('/^Content-Length: *(\d+)/mi', $head, $x) ? (int)$x[1] : 0;
    if (stripos($head, 'Expect: 100-continue') !== false) fwrite($s, "HTTP/1.1 100 Continue\r\n\r\n");
    $body = '';
    while (strlen($body) < $len && ($chunk = fread($s, $len - strlen($body))) !== false && $chunk !== '') $body .= $chunk;
    $mode = trim((string)@file_get_contents("$dir/mode"));
    file_put_contents("$dir/log", json_encode(['method' => $m[1], 'path' => $m[2], 'head' => $head, 'body' => $body, 'client' => openssl_x509_parse($peer)['subject']['CN']]) . "\n", FILE_APPEND);
    $send = function (int $code, string $out) use ($s) { fwrite($s, "HTTP/1.1 $code X\r\nContent-Type: application/json\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n\r\n$out"); };
    if ($m[2] === '/api/v3/status') {
        $send(200, json_encode(['uid' => 'FAKE', 'currentTaxRates' => ['groupId' => 1, 'taxCategories' => [['name' => 'VAT', 'categoryType' => 0, 'taxRates' => [['rate' => 15, 'label' => 'A']]]]]]));
    } elseif ($m[1] === 'GET') {
        $send(200, $signed[basename($m[2])] ?? 'null');
    } else {
        preg_match('/^RequestId: *(\S+)/mi', $head, $r);
        $signed[$r[1]] = json_encode(['invoiceNumber' => 'SDC-TLS-' . ++$n, 'sdcDateTime' => '2026-03-10T10:00:00+12:00', 'totalAmount' => 115]);
        if ($mode === 'slow') sleep(32);
        if ($mode === 'badbody') $send(200, '<html>proxy</html>');
        elseif ($mode !== 'drop') $send(200, $signed[$r[1]]);
    }
    fclose($s);
}
