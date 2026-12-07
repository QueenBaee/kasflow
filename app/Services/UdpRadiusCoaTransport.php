<?php

namespace App\Services;

use App\Contracts\RadiusCoaTransport;

/**
 * UDP socket transport for sending RFC 5176 RADIUS CoA / Disconnect-Request packets.
 */
class UdpRadiusCoaTransport implements RadiusCoaTransport
{
    public function send(string $host, int $port, string $packet, int $timeoutSeconds): ?string
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("udp://{$host}:{$port}", $errno, $errstr, $timeoutSeconds);

        if ($socket === false) {
            return null;
        }

        try {
            stream_set_timeout($socket, $timeoutSeconds);
            fwrite($socket, $packet);
            $response = fread($socket, 4096);

            return $response === false || $response === '' ? null : $response;
        } finally {
            fclose($socket);
        }
    }
}
