<?php

use JBadarneh\JoFotara\Compliance\Invoice\CustomerManager;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceCalculator;
use JBadarneh\JoFotara\Compliance\Money\CurrencyManager;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Sections\BasicInvoiceInformation;
use JBadarneh\JoFotara\Tests\Compliance\Lab;
use JBadarneh\JoFotara\Tests\Helpers\XmlSchemaValidator;

uses(XmlSchemaValidator::class);

test('USD invoice from the specification: commercial and JOD amounts', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $content = $lab->content($lab->issue(Lab::invoice(['currency' => 'USD'])));

    expect($content['commercial'])->toMatchArray(['subtotal' => '100.00', 'tax' => '16.00', 'payable' => '116.00', 'rounding_adjustment' => '0.000000000'])
        ->and($content['jod'])->toMatchArray(['taxable' => '70.900', 'tax' => '11.344', 'total' => '82.244'])
        ->and($content['exchange_rate'])->toMatchArray(['currency' => 'USD', 'jod_per_unit' => '0.709', 'date' => '2026-06-15', 'source' => 'test rate']);
});

test('JOD, QAR, EUR and zero-decimal JPY invoices use their own precision', function (string $currency, ?string $rate, string $price, array $commercial, array $jod) {
    $lab = new Lab;
    if ($rate) {
        $lab->rate($currency, $rate);
    }
    $content = $lab->content($lab->issue(Lab::invoice(['currency' => $currency], ['unit_price' => $price])));

    expect($content['commercial'])->toMatchArray($commercial)
        ->and($content['jod'])->toMatchArray($jod)
        ->and($lab->discrepancies())->toBe([]);
})->with([
    'JOD' => ['JOD', null, '10.555', ['subtotal' => '10.555', 'tax' => '1.689', 'payable' => '12.244'], ['taxable' => '10.555', 'tax' => '1.689']],
    'QAR' => ['QAR', '0.194780219', '365.25', ['subtotal' => '365.25', 'tax' => '58.44', 'payable' => '423.69'], ['taxable' => '71.143', 'tax' => '11.383']],
    'EUR' => ['EUR', '0.8213', '33.33', ['subtotal' => '33.33', 'tax' => '5.33', 'payable' => '38.66'], ['taxable' => '27.374', 'tax' => '4.380']],
    'JPY' => ['JPY', '0.0045', '1005', ['subtotal' => '1005', 'tax' => '161', 'payable' => '1166'], ['taxable' => '4.523', 'tax' => '0.724']],
]);

test('commercial rounding is recorded, and JoFotara gets the unrounded amounts', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $document = $lab->issue(Lab::invoice(['currency' => 'USD'], ['unit_price' => '33.33']));
    $content = $lab->content($document);

    // 33.33 x 1.16 = 38.6628; the customer pays 38.66
    expect($content['totals']['total'])->toBe('38.662800000')
        ->and($content['commercial'])->toMatchArray(['payable' => '38.66', 'rounding_adjustment' => '-0.002800000'])
        ->and($lab->engine->snapshots->read($document['id'])['payload'])->toContain('<cbc:PayableAmount currencyID="JO">38.662800000</cbc:PayableAmount>');
});

test('tax-inclusive prices give the tax back out of the price', function () {
    $lab = new Lab;
    $content = $lab->content($lab->issue(Lab::invoice(['price_mode' => 'inclusive'], ['unit_price' => '116'], ['unit_price' => '10', 'quantity' => '3', 'discount' => '1.5', 'service_category' => 'reduced'])));

    // 116 -> 100 + 16; 28.50 at 4% -> 27.404 + 1.096
    expect($content['commercial'])->toMatchArray(['payable' => '144.500', 'tax' => '17.096', 'subtotal' => '127.404'])
        ->and($content['lines'][0])->toMatchArray(['taxable' => '100.000000000', 'tax' => '16.000000000'])
        ->and($lab->discrepancies())->toBe([]);
});

test('an inclusive total is always recovered exactly', function () {
    $calculator = new InvoiceCalculator(new CurrencyManager);
    mt_srand(4);
    for ($i = 0; $i < 2000; $i++) {
        $price = sprintf('%d.%02d', mt_rand(0, 5000), mt_rand(1, 99));
        $quantity = (string) mt_rand(1, 50);
        $result = $calculator->calculate([['quantity' => $quantity, 'unit_price' => $price, 'discount' => '0', 'tax_rate' => (string) [0, 1, 4, 5, 7, 10, 16][mt_rand(0, 6)]]], 'USD', '0.709', true);

        expect(Decimal::of($result['commercial']['payable'])->equals(Decimal::of($price)->times($quantity)))->toBeTrue()
            ->and(Decimal::of($result['commercial']['subtotal'])->plus($result['commercial']['tax'])->equals($result['commercial']['payable']))->toBeTrue()
            ->and(Decimal::of($result['jod']['taxable'])->plus($result['jod']['tax'])->equals($result['jod']['total']))->toBeTrue();
    }
});

test('lines with different treatments are aggregated', function () {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice([], ['unit_price' => '100'], ['unit_price' => '50', 'service_category' => 'exempt'], ['unit_price' => '25', 'service_category' => 'reduced', 'quantity' => '2', 'discount' => '10']));
    $payload = $lab->engine->snapshots->read($document['id'])['payload'];

    expect($lab->content($document)['commercial'])->toMatchArray(['subtotal' => '190.000', 'tax' => '17.600', 'payable' => '207.600'])
        ->and($payload)->toContain('>S</cbc:ID>')->toContain('>Z</cbc:ID>')
        ->and($this->validateAgainstUblSchema($payload)['isValid'])->toBeTrue();
});

test('random invoices reconcile and reach JoFotara unchanged', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    mt_srand(8);
    for ($i = 1; $i <= 60; $i++) {
        $lines = [];
        for ($n = mt_rand(1, 6); $n > 0; $n--) {
            $lines[] = ['service_category' => ['taxed', 'reduced', 'exempt'][mt_rand(0, 2)], 'quantity' => sprintf('%d.%03d', mt_rand(1, 40), mt_rand(0, 999)), 'unit_price' => sprintf('%d.%02d', mt_rand(1, 900), mt_rand(0, 99)), 'discount' => mt_rand(0, 1) ? '0' : '0.75'];
        }
        $lab->issue(Lab::invoice(['number' => "R-$i", 'currency' => mt_rand(0, 1) ? 'JOD' : 'USD', 'price_mode' => mt_rand(0, 1) ? 'inclusive' : 'exclusive'], ...$lines));
    }

    expect($lab->discrepancies())->toBe([]);
});

test('amounts must be decimal strings', function (mixed $price) {
    $lab = new Lab;
    expect(issueCodes(fn () => $lab->issue(Lab::invoice([], ['unit_price' => $price]))))->toContain('amount_invalid');
})->with([[1.5], ['1e3'], ['-5'], ['0.1234567891'], [null], ['']]);

test('invalid invoices report every problem at once', function () {
    $lab = new Lab;
    $codes = issueCodes(fn () => $lab->issue(Lab::invoice([
        'currency' => 'GBP', 'payment_kind' => 'card', 'issue_date' => '2026-02-30',
        'customer' => ['country' => 'XX', 'type' => 'robot'],
    ], ['quantity' => '0', 'delivery_country' => ''])));

    expect($codes)->toContain('currency_unsupported', 'payment_kind_invalid', 'date_invalid', 'customer_country_invalid', 'customer_type_invalid', 'customer_registration_unknown', 'amount_invalid', 'delivery_country_invalid');
});

test('other validation failures', function (array $invoice, string $code) {
    $lab = new Lab;
    expect(issueCodes(fn () => $lab->issue($invoice)))->toBe([$code]);
})->with(fn () => [
    'no lines' => [['lines' => []] + Lab::invoice(), 'lines_missing'],
    'duplicate line ID' => [Lab::invoice([], ['id' => '1'], ['id' => '1']), 'line_id_invalid'],
    'discount above line' => [Lab::invoice([], ['discount' => '100.001']), 'discount_too_large'],
    'zero total' => [Lab::invoice([], ['discount' => '100']), 'total_not_positive'],
    'future issue date' => [Lab::invoice(['issue_date' => '2026-06-16']), 'date_in_future'],
    'registered customer without number' => [Lab::invoice(['customer' => ['name' => 'C', 'country' => 'JO', 'type' => 'business', 'jordan_tax_registered' => true]]), 'tax_registration_invalid'],
    'receivable without a buyer name' => [Lab::invoice(['payment_kind' => 'receivable', 'customer' => ['country' => 'JO', 'type' => 'individual', 'jordan_tax_registered' => false]]), 'jofotara_mapping_failed'],
]);

// Currencies and exchange rates

test('a missing exchange rate stops the invoice; the rate of another day is not used', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709', '2026-06-14');
    expect(issueCodes(fn () => $lab->issue(Lab::invoice(['currency' => 'USD']))))->toBe(['exchange_rate_missing']);
});

test('the rate is taken on the tax date: the earlier of issue and payment', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.700', '2026-06-10');
    $lab->rate('USD', '0.709', '2026-06-15');
    $content = $lab->content($lab->issue(Lab::invoice(['currency' => 'USD', 'payment_received_on' => '2026-06-10'])));

    expect($content['tax_date'])->toBe('2026-06-10')->and($content['exchange_rate']['jod_per_unit'])->toBe('0.700');
});

test('a rate can only be overridden with a reason, and issued invoices keep theirs', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $document = $lab->issue(Lab::invoice(['currency' => 'USD']));

    expect(refusal(fn () => $lab->rate('USD', '0.720')))->toBe('exchange_rate_reason_missing');
    $lab->rate('USD', '0.720', reason: 'Typing error');

    expect($lab->content($document)['exchange_rate']['jod_per_unit'])->toBe('0.709')
        ->and($lab->content($lab->issue(Lab::invoice(['number' => 'INV-2', 'currency' => 'USD'])))['exchange_rate']['jod_per_unit'])->toBe('0.720')
        ->and(array_column($lab->engine->exchangeRates->history('USD'), 'rate'))->toBe(['0.720', '0.709'])
        ->and($lab->discrepancies())->toBe([]);
});

test('invalid exchange rates are refused', function (string $rate) {
    expect(fn () => (new Lab)->rate('USD', $rate))->toThrow(Exception::class);
})->with(['0', '-0.7', '', 'NAN', 'INF', '0,709']);

test('any ISO currency can be invoiced, but JoFotara takes only its own list', function () {
    $lab = new Lab;
    $lab->rate('INR', '0.0084');
    $invoice = Lab::invoice(['currency' => 'INR']);

    expect(issueCodes(fn () => $lab->issue($invoice)))->toBe(['jofotara_currency_unsupported']);

    $document = $lab->issue($invoice, withoutSubmission: true);
    expect($document['status'])->toBe('issued')
        ->and(refusal(fn () => $lab->submit($document)))->toBe('not_submittable')
        ->and($lab->received)->toBe([]);
});

test('a currency can be added without changing the engine', function () {
    $currencies = new CurrencyManager;
    expect($currencies->isKnown('XTS'))->toBeFalse();
    $currencies->register('XTS', 4);
    expect((string) $currencies->round(Decimal::of('1.23456'), 'XTS'))->toBe('1.2346')
        ->and(refusal(fn () => $currencies->register('xx', 2)))->toBe('currency_invalid');
});

test('all currencies JoFotara accepts are known, and the reporting currency is JOD', function () {
    $currencies = new CurrencyManager;
    foreach (BasicInvoiceInformation::SUPPORTED_CURRENCIES as $code) {
        expect($currencies->isKnown($code))->toBeTrue();
    }
    expect(CurrencyManager::REPORTING)->toBe('JOD')->and($currencies->decimals('JOD'))->toBe(3);
});

// JoFotara mapping

test('the document carries the invoice currency and no exchange rate', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $xml = $lab->engine->snapshots->read($lab->issue(Lab::invoice(['currency' => 'USD']))['id'])['payload'];

    expect($xml)->toContain('<cbc:DocumentCurrencyCode>USD</cbc:DocumentCurrencyCode>')
        ->toContain('<cbc:TaxCurrencyCode>USD</cbc:TaxCurrencyCode>')
        ->toContain('<cbc:PayableAmount currencyID="JO">116.000000000</cbc:PayableAmount>')
        ->not->toContain('0.709')->not->toContain('82.244')
        ->and($this->validateAgainstUblSchema($xml)['isValid'])->toBeTrue();
});

test('a foreign buyer is sent by name only, never with foreign details as Jordanian ones', function () {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice(['customer' => Lab::foreignCustomer()], ['delivery_country' => 'QA', 'tax_classification' => ['rule_id' => 'T-EXPORT', 'reason' => 'Used abroad']]));
    $xml = $lab->engine->snapshots->read($document['id'])['payload'];

    expect($xml)->toContain('name="112"')->toContain('Foreign Ltd')->not->toContain('998')->not->toContain('97412345678')
        ->and($lab->content($document)['customer'])->toMatchArray(['country' => 'QA', 'tax_id' => 'QA-998']);
});

test('a company not registered for sales tax issues income invoices', function () {
    $lab = new Lab(taxRegistered: false);
    $document = $lab->issue(Lab::invoice());
    $xml = $lab->engine->snapshots->read($document['id'])['payload'];

    expect($xml)->toContain('name="011"')->not->toContain('TaxTotal')
        ->and($lab->content($document)['commercial']['payable'])->toBe('100.000')
        ->and($lab->discrepancies())->toBe([]);
});

test('customers can be in any country', function () {
    $customers = new CustomerManager;
    foreach (['JO', 'QA', 'US', 'DE', 'JP', 'BR', 'ZA'] as $country) {
        $issues = [];
        $customers->normalize(['name' => 'X', 'country' => $country, 'type' => 'individual', 'jordan_tax_registered' => false], $issues);
        expect($issues)->toBe([]);
    }
    expect(CustomerManager::location('JO'))->toBe('domestic')->and(CustomerManager::location('QA'))->toBe('foreign');
});
