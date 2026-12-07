<?php

namespace App\Contracts;

interface RadiusCoaTransport
{
    /**
     * Send a raw RFC 5176 RADIUS packet over UDP and return the raw response bytes, or null on timeout/failure.
     */
    public function send(string $host, int $port, string $packet, int $timeoutSeconds): ?string;
}
