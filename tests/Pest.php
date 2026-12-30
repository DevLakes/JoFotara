<?php

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\ValidationFailed;
use JBadarneh\JoFotara\JoFotaraService;

// Helpers shared by the review regression tests

function reviewInvoice(string $invoiceType = 'general_sales', bool $withBuyerName = true): JoFotaraService
{
    $invoice = new JoFotaraService('test-client-id', 'test-client-secret');

    $invoice->basicInformation()
        ->setInvoiceId('INV-001')
        ->setUuid('123e4567-e89b-12d3-a456-426614174000')
        ->setIssueDate('16-02-2025')
        ->setInvoiceType($invoiceType)
        ->cash();
    $invoice->sellerInformation()->setName('Seller')->setTin('12345678');
    $invoice->supplierIncomeSource('9932895');

    if ($withBuyerName) {
        $invoice->customerInformation()->setId('33445544', 'TN')->setName('Buyer');
    }

    return $invoice;
}

function xmlAmount(string $xml, string $element): string
{
    preg_match('#<cbc:'.$element.' currencyID="JO">([^<]+)<#', $xml, $match);

    return $match[1] ?? '';
}

/**
 * PHP's own wording for the JSON error in a body. It varies by version: 8.6
 * adds the position ("Syntax error near location 1:1").
 */
function jsonSyntaxError(string $body): string
{
    json_decode($body);

    expect(json_last_error())->toBe(JSON_ERROR_SYNTAX)
        ->and(json_last_error_msg())->toStartWith('Syntax error');

    return json_last_error_msg();
}

/**
 * Codes of the findings that make the engine refuse a document
 *
 * @return list<string>
 */
function issueCodes(callable $action): array
{
    try {
        $action();
    } catch (ValidationFailed $e) {
        return array_values(array_unique(array_map(fn ($issue) => $issue->code, array_filter($e->issues, fn ($issue) => $issue->severity !== 'warning'))));
    }

    return [];
}

/**
 * Error code of the refusal, or null when the action went through
 */
function refusal(callable $action): ?string
{
    try {
        $action();
    } catch (ComplianceException $e) {
        return $e->errorCode;
    }

    return null;
}
