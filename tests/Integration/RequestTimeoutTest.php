<?php

use JBadarneh\JoFotara\JoFotaraService;

/**
 * A service that exposes the real HTTP call, so it can be pointed at a local
 * socket instead of JoFotara
 */
function serviceWithOpenTransport(): JoFotaraService
{
    return new class('client-id', 'client-secret') extends JoFotaraService
    {
        public function request(string $url): array
        {
            return $this->executeRequest($url, ['Content-Type: application/json'], '{}');
        }
    };
}

test('a server that never answers is given up on after the timeout', function () {
    // Accepts connections (kernel backlog) but never sends a response
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($server, false);

    $service = serviceWithOpenTransport();
    $service->setTimeout(1);

    $start = microtime(true);
    [$response, $statusCode, $error] = $service->request("http://$address/");
    $elapsed = microtime(true) - $start;
    fclose($server);

    expect($response)->toBeFalse()
        ->and($statusCode)->toBe(0)
        ->and($error)->toContain('timed out')
        ->and($elapsed)->toBeGreaterThan(0.9)->toBeLessThan(10.0);
});

test('a timeout surfaces from send() as a RuntimeException', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $service = new class('client-id', 'client-secret') extends JoFotaraService
    {
        public string $address = '';

        protected function executeRequest(string $url, array $headers, string $body): array
        {
            return parent::executeRequest("http://{$this->address}/", $headers, $body);
        }
    };
    $service->address = stream_socket_get_name($server, false);
    $service->setTimeout(1);
    $service->basicInformation()->setInvoiceId('INV-001')->setUuid('123e4567-e89b-12d3-a456-426614174000')->setIssueDate('16-02-2025')->setInvoiceType('income')->cash();
    $service->sellerInformation()->setTin('12345678')->setName('Seller');
    $service->supplierIncomeSource('123');
    $service->items()->addItem('1')->setQuantity(1)->setUnitPrice(10)->setDescription('Item');
    $service->invoiceTotals();

    try {
        expect(fn () => $service->send())->toThrow(RuntimeException::class, 'Failed to send invoice: ');
    } finally {
        fclose($server);
    }
});

test('the timeout must be at least one second', function (int $seconds) {
    // 0 would mean "wait forever" to cURL
    expect(fn () => serviceWithOpenTransport()->setTimeout($seconds))
        ->toThrow(InvalidArgumentException::class, 'Timeout must be at least 1 second');
})->with([0, -1]);

test('setTimeout is fluent', function () {
    $service = serviceWithOpenTransport();

    expect($service->setTimeout(30))->toBe($service);
});
