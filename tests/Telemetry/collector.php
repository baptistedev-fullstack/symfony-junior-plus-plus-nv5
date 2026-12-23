<?php

// Usage : php collector.php <statut HTTP>
//
// Une fausse collecte pour ProtectedSpanExporterTest : écrit son port sur la première ligne, puis une ligne par requête reçue
// (« POST /v1/traces application/x-protobuf 123 »), et répond toujours par ce statut. S'arrête quand le test la tue.

$status = (int) ($argv[1] ?? 200);
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)."\n";

while ($connection = @stream_socket_accept($server, 30)) {
    $request = strtok((string) fgets($connection), "\r\n");
    $length = 0;
    $type = '';
    while ('' !== $line = trim((string) fgets($connection))) {
        [$name, $value] = explode(':', $line, 2) + [1 => ''];
        match (strtolower($name)) {
            'content-length' => $length = (int) $value,
            'content-type' => $type = trim($value),
            default => null,
        };
    }
    $body = $length > 0 ? (string) stream_get_contents($connection, $length) : '';
    fwrite($connection, "HTTP/1.1 $status Statut\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    fclose($connection);
    echo preg_replace('~ HTTP/.*~', '', (string) $request)." $type ".strlen($body)."\n";
}
