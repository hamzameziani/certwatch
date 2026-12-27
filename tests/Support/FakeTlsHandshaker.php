<?php

namespace Tests\Support;

use App\Contracts\TlsHandshaker;
use App\Services\Tls\TlsHandshakeResult;
use RuntimeException;

class FakeTlsHandshaker implements TlsHandshaker
{
    /** @var list<array{ip: string, port: int, hostname: string, verifyPeer: bool, timeout: float}> */
    public array $calls = [];

    /**
     * @param  array{observation?: TlsHandshakeResult|RuntimeException|null, verified?: TlsHandshakeResult|RuntimeException|null}  $responses
     */
    public function __construct(public array $responses = []) {}

    public function handshake(string $ip, int $port, string $hostname, bool $verifyPeer, float $timeoutSeconds): TlsHandshakeResult
    {
        $this->calls[] = [
            'ip' => $ip,
            'port' => $port,
            'hostname' => $hostname,
            'verifyPeer' => $verifyPeer,
            'timeout' => $timeoutSeconds,
        ];

        $key = $verifyPeer ? 'verified' : 'observation';
        $response = $this->responses[$key] ?? null;

        if ($response instanceof RuntimeException) {
            throw $response;
        }

        if ($response instanceof TlsHandshakeResult) {
            return $response;
        }

        return TlsHandshakeResult::failure(TlsHandshakeResult::ERROR_INTERNAL, 'No fake response configured.');
    }
}
