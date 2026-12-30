<?php

namespace JBadarneh\JoFotara\Compliance\Submission;

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Compliance\Tax\TaxRule;
use JBadarneh\JoFotara\JoFotaraService;

/**
 * Maps an evaluated document to the JoFotara XML, through JoFotaraService
 *
 * Per the integration guide v1.5: DocumentCurrencyCode and TaxCurrencyCode both
 * carry the invoice currency, every amount is in that currency, currencyID is
 * always "JO", and there is no field for an exchange rate or a JOD equivalent.
 */
final class JoFotaraPayloadMapper
{
    /**
     * JoFotaraService works with floats, so its output is compared with the
     * decimal amounts. The guide accepts differences up to 0.001.
     */
    private const TOLERANCE = '0.000001';

    /**
     * @param  array<string, mixed>  $document  Document content plus uuid and icv
     */
    public function toXml(array $document): string
    {
        // The credentials are not used to build a document
        $service = new JoFotaraService('mapper', 'mapper');

        $basic = $service->basicInformation()
            ->setInvoiceId($document['number'])
            ->setUuid($document['uuid'])
            ->setIssueDate(new \DateTime($document['issue_date']))
            ->setInvoiceType($document['invoice_type'])
            ->setTransactionType($document['transaction_type'])
            ->setCurrency($document['currency'])
            ->setExchangeRate((float) $document['exchange_rate']['jod_per_unit'])
            ->setInvoiceCounter($document['icv']);
        $document['payment_kind'] === 'receivable' ? $basic->receivable() : $basic->cash();
        if ($document['note'] !== null) {
            $basic->setNote($document['note']);
        }

        if ($document['kind'] === 'credit_note') {
            $original = $document['original'];
            $basic->asCreditInvoice($original['number'], $original['uuid'], (float) $original['total']);
            $service->setReasonForReturn($document['reason']);
        }

        $service->sellerInformation()->setName($document['supplier']['name'])->setTin($document['supplier']['tax_number']);
        $service->supplierIncomeSource($document['supplier']['income_source_sequence']);
        $this->mapCustomer($service, $document['customer']);

        foreach ($document['lines'] as $line) {
            $item = $service->items()->addItem($line['id'])
                ->setQuantity((float) $line['quantity'])
                ->setUnitPrice((float) $line['net_unit_price'])
                ->setDescription($line['description'])
                ->setDiscount((float) $line['net_discount']);

            if ($document['invoice_type'] !== 'income') {
                $category = TaxRule::CATEGORIES[$line['tax_category']]
                    ?? throw new ComplianceException('jofotara_category_missing', "Tax category '{$line['tax_category']}' has no JoFotara equivalent");
                $item->setTaxCategory($category, $category === 'S' ? (float) $line['tax_rate'] : null);
            }
        }
        $service->invoiceTotals();

        $xml = $service->generateXml();
        $this->verify($xml, $document);

        return $xml;
    }

    /**
     * Amounts found in a JoFotara document
     *
     * @return array<string, list<string>>
     */
    public function amounts(string $xml): array
    {
        [$header, $lines] = explode('<cac:InvoiceLine>', $xml, 2);
        $find = function (string $element, string $part): array {
            preg_match_all('#<cbc:'.$element.' currencyID="JO">([^<]*)<#', $part, $matches);

            return $matches[1];
        };
        preg_match_all('#<cac:TaxTotal>\s*<cbc:TaxAmount currencyID="JO">([^<]*)<#', $lines, $taxes);

        return [
            'before_discount' => $find('TaxExclusiveAmount', $header),
            'discount' => $find('AllowanceTotalAmount', $header),
            'tax' => $find('TaxAmount', $header),
            'total' => $find('PayableAmount', $header),
            'total_inclusive' => $find('TaxInclusiveAmount', $header),
            'line_taxable' => $find('LineExtensionAmount', $lines),
            'line_tax' => $taxes[1],
        ];
    }

    /**
     * Differences between a JoFotara document and the decimal amounts
     *
     * @return list<array{check: string, expected: string, actual: string|null}>
     */
    public function compare(string $xml, array $document): array
    {
        $actual = $this->amounts($xml);
        $taxed = $document['invoice_type'] !== 'income';
        $expected = [
            'before_discount' => [$document['totals']['before_discount']],
            'discount' => Decimal::of($document['totals']['discount'])->isZero() ? [] : [$document['totals']['discount']],
            'tax' => $taxed ? [$document['totals']['tax']] : [],
            'total' => [$document['totals']['total']],
            'total_inclusive' => [$document['totals']['total']],
            'line_taxable' => array_column($document['lines'], 'taxable'),
            'line_tax' => $taxed ? array_column($document['lines'], 'tax') : [],
        ];

        $differences = [];
        foreach ($expected as $check => $values) {
            foreach (array_keys($values + $actual[$check]) as $index) {
                $left = $values[$index] ?? null;
                $right = $actual[$check][$index] ?? null;
                if ($left === null || $right === null || Decimal::of($left)->minus($right)->absolute()->isGreaterThan(self::TOLERANCE)) {
                    $differences[] = ['check' => "payload.$check.$index", 'expected' => (string) $left, 'actual' => $right];
                }
            }
        }

        return $differences;
    }

    private function mapCustomer(JoFotaraService $service, array $customer): void
    {
        $buyer = $service->customerInformation()->setupAnonymousCustomer();
        if ($customer['name'] !== null) {
            $buyer->setName($customer['name']);
        }

        if ($customer['id_type'] !== null && $customer['id'] !== null) {
            $buyer->setId($customer['id'], $customer['id_type']);
        } elseif ($customer['country'] === 'JO' && $customer['tax_id'] !== null) {
            $buyer->setId($customer['tax_id'], 'TIN');
        }

        // The guide fixes the buyer country to JO and lists only Jordanian cities.
        // It has no field for a foreign country or tax number, so those stay in
        // our records instead of being passed off as Jordanian ones.
        if ($customer['country'] !== 'JO') {
            return;
        }
        if ($customer['postal_code'] !== null) {
            $buyer->setPostalCode($customer['postal_code']);
        }
        if ($customer['city_code'] !== null) {
            $buyer->setCityCode($customer['city_code']);
        }
        if ($customer['phone'] !== null) {
            $buyer->setPhone(preg_replace('/[\s+().-]/', '', $customer['phone']));
        }
    }

    private function verify(string $xml, array $document): void
    {
        if ($differences = $this->compare($xml, $document)) {
            throw new ComplianceException('jofotara_mapping_mismatch', 'The JoFotara document does not carry the calculated amounts: '.json_encode($differences));
        }
    }
}
