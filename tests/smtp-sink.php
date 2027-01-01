<?php
// Udawany serwer SMTP do testów: php tests/smtp-sink.php PORT PLIK
$server = stream_socket_server('tcp://127.0.0.1:' . (int) $argv[1]);
while ($server && ($client = @stream_socket_accept($server, 120))) {
    fwrite($client, "220 sink\r\n");
    $data = false;
    while (($line = fgets($client)) !== false) {
        if ($data) {
            if ($line === ".\r\n") {
                $data = false;
                fwrite($client, "250 ok\r\n");
            } else {
                file_put_contents($argv[2], $line, FILE_APPEND);
            }
            continue;
        }
        $command = strtoupper(substr($line, 0, 4));
        if ($command === 'DATA') {
            $data = true;
            fwrite($client, "354 go\r\n");
        } elseif ($command === 'QUIT') {
            fwrite($client, "221 bye\r\n");
            break;
        } else {
            fwrite($client, "250 ok\r\n");
        }
    }
    fclose($client);
}
