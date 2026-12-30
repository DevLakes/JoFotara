<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use JBadarneh\JoFotara\Compliance\Support\Issue;

/**
 * Validates and normalizes customer details. Customers may be anywhere.
 *
 * Customer records stay in the calling application; the details used on an
 * invoice are frozen in its snapshot. The country is an input to the Jordanian
 * tax classification and never triggers another country's tax rules.
 */
final class CustomerManager
{
    public const HOME_COUNTRY = 'JO';

    private const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ '
        .'CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG '
        .'GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ '
        .'LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR '
        .'NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ '
        .'TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';

    /**
     * @param  mixed  $input  Keys: name, country, type (individual|business), jordan_tax_registered, tax_id, id_type, id,
     *                        address, city_code, postal_code, phone, email, preferred_currency
     * @param  list<Issue>  $issues
     * @return array<string, mixed>
     */
    public function normalize(mixed $input, array &$issues): array
    {
        $input = is_array($input) ? $input : [];
        $text = fn (string $key) => is_scalar($input[$key] ?? null) && trim((string) $input[$key]) !== '' ? trim((string) $input[$key]) : null;

        $customer = [
            'name' => $text('name'),
            'country' => strtoupper((string) $text('country')),
            'type' => $text('type'),
            'jordan_tax_registered' => $input['jordan_tax_registered'] ?? null,
            'tax_id' => $text('tax_id'),
            'id_type' => $text('id_type'),
            'id' => $text('id'),
            'address' => $text('address'),
            'city_code' => $text('city_code'),
            'postal_code' => $text('postal_code'),
            'phone' => $text('phone'),
            'email' => $text('email'),
        ];

        if (! $this->isCountry($customer['country'])) {
            $issues[] = new Issue('customer_country_invalid', Issue::BLOCKS_ISSUANCE, 'The customer country must be an ISO 3166 two-letter code', 'customer.country');
        }
        if (! in_array($customer['type'], ['individual', 'business'], true)) {
            $issues[] = new Issue('customer_type_invalid', Issue::BLOCKS_ISSUANCE, "The customer type must be 'individual' or 'business'", 'customer.type');
        }
        if (! is_bool($customer['jordan_tax_registered'])) {
            $issues[] = new Issue('customer_registration_unknown', Issue::BLOCKS_ISSUANCE, 'State whether the customer is registered for Jordanian sales tax', 'customer.jordan_tax_registered');
        } elseif ($customer['jordan_tax_registered'] && ! preg_match('/^\d+$/D', (string) $customer['tax_id'])) {
            $issues[] = new Issue('tax_registration_invalid', Issue::BLOCKS_ISSUANCE, 'A customer registered for Jordanian sales tax needs a numeric tax number', 'customer.tax_id');
        }

        return $customer;
    }

    public function isCountry(mixed $code): bool
    {
        return is_string($code) && strlen($code) === 2 && in_array($code, explode(' ', self::COUNTRIES), true);
    }

    public static function location(string $country): string
    {
        return $country === self::HOME_COUNTRY ? 'domestic' : 'foreign';
    }
}
