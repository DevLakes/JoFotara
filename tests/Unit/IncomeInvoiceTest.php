<?php

use JBadarneh\JoFotara\JoFotaraService;
use JBadarneh\JoFotara\Tests\Helpers\XmlSchemaValidator;

uses(XmlSchemaValidator::class);

// Integration guide v1.5, pp. 18-21 and 28-31: income invoices are for sellers
// not registered for sales tax. Neither the totals nor the lines carry any tax
// element, and the invoice total is the total before discount minus discounts.

/**
 * The line items of the guide's income invoice example: 33 x 2.00 - 2.00 and
 * 10 x 5.00 - 5.00
 */
function addGuideIncomeItems(JoFotaraService $invoice): void
{
    $invoice->items()->addItem('1')->setQuantity(33)->setUnitPrice(2)->setDiscount(2)->setDescription('Biscuit');
    $invoice->items()->addItem('2')->setQuantity(10)->setUnitPrice(5)->setDiscount(5)->setDescription('Chocolate');
}

test('income invoice matches the guide example without setting any tax', function () {
    $invoice = reviewInvoice('income');
    addGuideIncomeItems($invoice);
    $invoice->invoiceTotals();

    $xml = $invoice->generateXml();

    expect(xmlAmount($xml, 'TaxExclusiveAmount'))->toBe('116.000000000')
        ->and(xmlAmount($xml, 'AllowanceTotalAmount'))->toBe('7.000000000')
        ->and(xmlAmount($xml, 'TaxInclusiveAmount'))->toBe('109.000000000')
        ->and(xmlAmount($xml, 'PayableAmount'))->toBe('109.000000000')
        ->and($invoice->invoiceTotals()->toArray()['taxTotalAmount'])->toBe(0.0)
        ->and($this->validateAgainstUblSchema($xml)['isValid'])->toBeTrue();
});

test('income invoices carry no tax element', function (bool $credit, string $transactionType, ?string $category) {
    $invoice = reviewInvoice('income');
    $invoice->basicInformation()->setTransactionType($transactionType);
    if ($credit) {
        $invoice->basicInformation()->asCreditInvoice('INV-000', '123e4567-e89b-12d3-a456-426614174001', 100);
        $invoice->setReasonForReturn('Returned');
    }
    $item = $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Item');
    if ($category !== null) {
        $item->setTaxCategory($category);
    }
    $invoice->invoiceTotals();

    $xml = $invoice->generateXml();

    foreach (['cac:TaxTotal', 'cac:TaxSubtotal', 'cac:TaxCategory', 'cbc:TaxAmount', 'cbc:RoundingAmount', 'cbc:Percent'] as $element) {
        expect($xml)->not->toContain('<'.$element);
    }

    expect(xmlAmount($xml, 'PayableAmount'))->toBe('100.000000000')
        ->and($this->validateAgainstUblSchema($xml)['isValid'])->toBeTrue();
})->with([
    'invoice, no tax set' => [false, 'local', null],
    'invoice, exempt' => [false, 'local', 'Z'],
    'invoice, zero-rated' => [false, 'local', 'O'],
    'credit invoice' => [true, 'local', null],
    'export' => [false, 'export', null],
    'development zone credit invoice' => [true, 'development_zone', 'O'],
]);

test('a tax rate set on an income invoice line is refused', function (bool $credit) {
    $invoice = reviewInvoice('income');
    if ($credit) {
        $invoice->basicInformation()->asCreditInvoice('INV-000', '123e4567-e89b-12d3-a456-426614174001', 100);
        $invoice->setReasonForReturn('Returned');
    }
    $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Untaxed');
    $invoice->items()->addItem('2')->setQuantity(1)->setUnitPrice(100)->setDescription('Taxed')->tax(16);
    $invoice->invoiceTotals();

    expect(fn () => $invoice->generateXml())
        ->toThrow(InvalidArgumentException::class, "Income invoices cannot carry tax: remove the tax rate from item '2'");
})->with([false, true]);

test('replacing the tax rate with an exemption makes the income invoice valid', function () {
    $invoice = reviewInvoice('income');
    $item = $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Item')->tax(16);
    $invoice->invoiceTotals();
    $item->taxExempted();

    expect(xmlAmount($invoice->generateXml(), 'PayableAmount'))->toBe('100.000000000');
});

test('income invoices are never taxed when validations are disabled', function () {
    $invoice = new JoFotaraService('test-client-id', 'test-client-secret', false);
    $invoice->basicInformation()->setInvoiceId('INV-001')->setUuid('123e4567-e89b-12d3-a456-426614174000')->setIssueDate('16-02-2025')->setInvoiceType('income')->cash();
    $invoice->sellerInformation()->setName('Seller')->setTin('12345678');
    $invoice->supplierIncomeSource('9932895');
    $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Item')->tax(16);
    $invoice->invoiceTotals();

    $xml = $invoice->generateXml();

    expect($xml)->not->toContain('<cac:TaxTotal>')
        ->and(xmlAmount($xml, 'PayableAmount'))->toBe('100.000000000');
});

test('totals follow the invoice type when it changes after they were calculated', function () {
    $invoice = reviewInvoice('general_sales');
    $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Item');
    expect($invoice->invoiceTotals()->getPayableAmount())->toBe(116.0);

    $invoice->basicInformation()->setInvoiceType('income');
    expect(xmlAmount($invoice->generateXml(), 'PayableAmount'))->toBe('100.000000000');

    $invoice->basicInformation()->setInvoiceType('general_sales');
    expect(xmlAmount($invoice->generateXml(), 'PayableAmount'))->toBe('116.000000000');
});

test('caller-supplied income totals that include tax are refused', function () {
    $invoice = reviewInvoice('income');
    $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Item');
    $invoice->invoiceTotals()->setTaxInclusiveAmount(116)->setTaxTotalAmount(16)->setPayableAmount(116);

    expect(fn () => $invoice->generateXml())
        ->toThrow(InvalidArgumentException::class, 'Invoice totals do not match calculated values from line items');
});

test('the 10,000 JOD buyer name rule uses the untaxed income total', function () {
    $invoice = reviewInvoice('income', false);
    $item = $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(9500)->setDescription('Item');
    $invoice->invoiceTotals();
    expect($invoice->generateXml())->toBeString();

    $item->setUnitPrice(10000.001);
    expect(fn () => $invoice->generateXml())->toThrow(InvalidArgumentException::class, 'Customer name is required');
});

test('sales invoices keep the default 16% rate and their tax elements', function (string $invoiceType) {
    $invoice = reviewInvoice($invoiceType);
    $invoice->items()->addItem('1')->setQuantity(1)->setUnitPrice(100)->setDescription('Item');
    $invoice->invoiceTotals();

    $xml = $invoice->generateXml();

    expect(xmlAmount($xml, 'PayableAmount'))->toBe('116.000000000')
        ->and(substr_count($xml, '<cac:TaxTotal>'))->toBe(2);
})->with(['general_sales', 'special_sales']);
