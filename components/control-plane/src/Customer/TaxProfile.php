<?php

declare(strict_types=1);

namespace App\Customer;

use App\Api\ProblemException;

/**
 * Validation of the tax part of the customer profile: ISO country and VAT ID (USt-IdNr.).
 *
 * The VAT ID is stored normalized (upper case, without spaces, dots, hyphens, slashes). For the 27 EU states and Northern Ireland (`XI`) the
 * format of the national scheme is checked; the check is syntactic only (no online VIES lookup, no external call). Anything else is free text
 * up to 32 characters. When the address country is an EU state, the VAT ID must carry that state's prefix (Greece: `EL`, not `GR`).
 */
final class TaxProfile
{
    /** ISO 3166-1 alpha-2 officially assigned codes */
    public const COUNTRIES = [
        'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ', 'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ',
        'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR',
        'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY', 'HK', 'HM', 'HN', 'HR', 'HT', 'HU', 'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM', 'JO', 'JP',
        'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ',
        'NA', 'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW',
        'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ',
        'UA', 'UG', 'UM', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU', 'WF', 'WS', 'XK', 'YE', 'YT', 'ZA', 'ZM', 'ZW',
    ];

    /** VAT prefix => pattern of the whole normalized number. `EL` is Greece, `XI` Northern Ireland (goods). */
    private const FORMATS = [
        'AT' => '/^ATU\d{8}$/',
        'BE' => '/^BE[01]\d{9}$/',
        'BG' => '/^BG\d{9,10}$/',
        'CY' => '/^CY\d{8}[A-Z]$/',
        'CZ' => '/^CZ\d{8,10}$/',
        'DE' => '/^DE\d{9}$/',
        'DK' => '/^DK\d{8}$/',
        'EE' => '/^EE\d{9}$/',
        'EL' => '/^EL\d{9}$/',
        'ES' => '/^ES[A-Z0-9]\d{7}[A-Z0-9]$/',
        'FI' => '/^FI\d{8}$/',
        'FR' => '/^FR[A-HJ-NP-Z0-9]{2}\d{9}$/',
        'HR' => '/^HR\d{11}$/',
        'HU' => '/^HU\d{8}$/',
        'IE' => '/^IE(\d{7}[A-W][A-I]?|\d[A-Z+*]\d{5}[A-W])$/',
        'IT' => '/^IT\d{11}$/',
        'LT' => '/^LT(\d{9}|\d{12})$/',
        'LU' => '/^LU\d{8}$/',
        'LV' => '/^LV\d{11}$/',
        'MT' => '/^MT\d{8}$/',
        'NL' => '/^NL\d{9}B\d{2}$/',
        'PL' => '/^PL\d{10}$/',
        'PT' => '/^PT\d{9}$/',
        'RO' => '/^RO\d{2,10}$/',
        'SE' => '/^SE\d{10}01$/',
        'SI' => '/^SI\d{8}$/',
        'SK' => '/^SK\d{10}$/',
        'XI' => '/^XI(\d{9}|\d{12}|GD\d{3}|HA\d{3})$/',
    ];

    /** Example per prefix, shown in the error so people see what is expected */
    private const EXAMPLES = ['AT' => 'ATU12345678', 'DE' => 'DE123456789', 'EL' => 'EL123456789', 'FR' => 'FR12345678901', 'NL' => 'NL123456789B01', 'IT' => 'IT12345678901', 'ES' => 'ESA1234567B'];

    public const MAX_LENGTH = 32;

    public static function isCountry(string $code): bool
    {
        return in_array($code, self::COUNTRIES, true);
    }

    /** Country code => VAT prefix, for the countries that have a national scheme (`GR` => `EL`) */
    public static function prefixOf(string $country): ?string
    {
        $prefix = $country === 'GR' ? 'EL' : $country;

        return $prefix !== 'XI' && isset(self::FORMATS[$prefix]) ? $prefix : null;
    }

    /** Upper case without whitespace, dots, hyphens and slashes: `at u 1234.5678` => `ATU12345678`. */
    public static function normalize(string $vatId): string
    {
        return mb_strtoupper(preg_replace('#[\s.\-/]+#u', '', $vatId) ?? '');
    }

    /**
     * Normalizes and checks a VAT ID against the (optional) address country.
     *
     * @return string the normalized VAT ID
     *
     * @throws ProblemException 422 `customer.vat_invalid` (format) or `customer.vat_country_mismatch` (prefix differs from the address country)
     */
    public static function vatId(string $raw, ?string $country): string
    {
        $vat = self::normalize($raw);
        if ($vat === '' || mb_strlen($vat) > self::MAX_LENGTH || preg_match('/^[\p{L}\p{N}+*]+$/u', $vat) !== 1) {
            throw self::invalid($country ?? '');
        }        $own = $country === null ? null : self::prefixOf($country);
        $given = substr($vat, 0, 2);
        $isEu = isset(self::FORMATS[$given]);

        if ($own !== null) { // address in an EU state: the number must be of that state
            if ($isEu && $given !== $own) {
                throw new ProblemException(422, 'customer.vat_country_mismatch', ['field' => 'vatId', 'vatPrefix' => $given, 'country' => $country, 'expected' => $own]);
            }
            preg_match(self::FORMATS[$own], $vat) === 1 || throw self::invalid($country);
        } elseif ($isEu) { // no EU address: an EU-looking number must still be well-formed (a non-EU company may hold an EU registration)
            preg_match(self::FORMATS[$given], $vat) === 1 || throw self::invalid($given === 'EL' ? 'GR' : $given);
        }

        return $vat;
    }

    private static function invalid(string $country): ProblemException
    {
        $prefix = $country === '' ? null : self::prefixOf($country);

        return new ProblemException(422, 'customer.vat_invalid', ['field' => 'vatId', 'example' => $prefix === null ? self::EXAMPLES['DE'] : (self::EXAMPLES[$prefix] ?? $prefix.'…')]);
    }

    /** Stripe `eu_vat` covers every number of the table above; anything else is not sent as tax ID. */
    public static function isEuVat(string $vat): bool
    {
        return isset(self::FORMATS[substr($vat, 0, 2)]) && preg_match(self::FORMATS[substr($vat, 0, 2)], $vat) === 1;
    }
}
