<?php

namespace JBadarneh\JoFotara\Compliance\Submission;

use JBadarneh\JoFotara\JoFotaraService;
use JBadarneh\JoFotara\Response\JoFotaraResponse;
use SensitiveParameter;

final class HttpJoFotaraClient implements JoFotaraClient
{
    private readonly JoFotaraService $service;

    public function __construct(#[SensitiveParameter] string $clientId, #[SensitiveParameter] string $secretKey, int $timeout = 60)
    {
        $this->service = (new JoFotaraService($clientId, $secretKey))->setTimeout($timeout);
    }

    public function send(string $xml): JoFotaraResponse
    {
        return $this->service->sendXml($xml);
    }

    /**
     * Keep the credentials out of dumps and logs
     */
    public function __debugInfo(): array
    {
        return ['credentials' => '[hidden]'];
    }
}
