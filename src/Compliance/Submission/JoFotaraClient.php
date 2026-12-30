<?php

namespace JBadarneh\JoFotara\Compliance\Submission;

use JBadarneh\JoFotara\Response\JoFotaraResponse;
use RuntimeException;

interface JoFotaraClient
{
    /**
     * Send a finished document exactly as it is
     *
     * @throws RuntimeException When no answer was received; the document may or may not have arrived
     */
    public function send(string $xml): JoFotaraResponse;
}
