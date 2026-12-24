<?php

// Usage : php collector.php <statut HTTP ou « partiel »> [<adresse d'écoute>]
//
// Une fausse collecte. Sans adresse (ProtectedSpanExporterTest) : un port libre de 127.0.0.1, écrit sur la première ligne, puis une ligne par
// requête reçue (« POST /v1/traces application/x-protobuf 123 ») ; s'arrête après 30 secondes sans requête. Avec une adresse
// (tests/verifier-image.sh) : ne s'arrête pas, et ajoute à chaque ligne le contenu reçu, en hexadécimal, où le script cherche les identifiants de trace.
// « partiel » : 200, avec un span refusé (le message protobuf ExportTraceServiceResponse).

$partial = 'partiel' === ($argv[1] ?? '');
$status = $partial ? 200 : (int) ($argv[1] ?? 200);
$answer = $partial ? "\x0a\x02\x08\x01" : '';
$address = $argv[2] ?? null;
$server = stream_socket_server('tcp://'.($address ?? '127.0.0.1:0')) ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)."\n";

while ($connection = @stream_socket_accept($server, null === $address ? 30 : -1)) {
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
    fwrite($connection, "HTTP/1.1 $status Statut\r\nContent-Type: application/x-protobuf\r\nContent-Length: ".strlen($answer)."\r\nConnection: close\r\n\r\n$answer");
    fclose($connection);
    echo preg_replace('~ HTTP/.*~', '', (string) $request)." $type ".strlen($body).(null === $address ? '' : ' '.bin2hex($body))."\n";
}
