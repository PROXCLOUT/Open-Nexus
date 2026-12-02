<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Api\ProblemException;
use App\Customer\TaxProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** VAT ID (USt-IdNr.) normalization and the per-country format table; no online check. */
final class TaxProfileTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, string}> */
    public static function valid(): iterable
    {
        yield 'Austria' => ['ATU12345678', 'AT', 'ATU12345678'];
        yield 'Germany' => ['DE123456789', 'DE', 'DE123456789'];
        yield 'Greece uses EL' => ['EL123456789', 'GR', 'EL123456789'];
        yield 'spaces, dots, case and hyphens are dropped' => ['at u 1234.5678', 'AT', 'ATU12345678'];
        yield 'France with letters' => ['FR 1A 123456789', 'FR', 'FR1A123456789'];
        yield 'Netherlands' => ['NL123456789B01', 'NL', 'NL123456789B01'];
        yield 'Northern Ireland for a GB address' => ['XI123456789', 'GB', 'XI123456789'];
        yield 'no country: format by prefix' => ['de123456789', null, 'DE123456789'];
        yield 'non-EU free text' => ['CHE-123.456.789 MWST', 'CH', 'CHE123456789MWST'];
        yield 'non-EU address may hold an EU number' => ['DE123456789', 'CH', 'DE123456789'];
        yield 'Ireland old style' => ['IE1A23456B', 'IE', 'IE1A23456B'];
    }

    #[DataProvider('valid')]
    public function testAcceptsAndNormalizes(string $raw, ?string $country, string $expected): void
    {
        self::assertSame($expected, TaxProfile::vatId($raw, $country));
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function invalid(): iterable
    {
        yield 'Austria without U' => ['AT12345678', 'AT', 'customer.vat_invalid'];
        yield 'Germany too short' => ['DE12345678', 'DE', 'customer.vat_invalid'];
        yield 'Greece written GR (the example in the message shows EL)' => ['GR123456789', 'GR', 'customer.vat_invalid'];
        yield 'prefix of another EU state' => ['DE123456789', 'AT', 'customer.vat_country_mismatch'];
        yield 'EU address with a foreign-looking number' => ['CHE123456789', 'DE', 'customer.vat_invalid'];
        yield 'EU-looking number without country is checked' => ['DE12', null, 'customer.vat_invalid'];
        yield 'longer than 32' => [str_repeat('A', 33), 'CH', 'customer.vat_invalid'];
        yield 'forbidden characters' => ['AB<script>', 'CH', 'customer.vat_invalid'];
        yield 'only separators' => [' . - ', 'AT', 'customer.vat_invalid'];
    }

    #[DataProvider('invalid')]
    public function testRejectsWithAStableCode(string $raw, ?string $country, string $code): void
    {
        try {
            TaxProfile::vatId($raw, $country);
            self::fail('expected a problem');
        } catch (ProblemException $e) {
            self::assertSame([422, $code, 'vatId'], [$e->status, $e->errorCode, $e->params['field']]);
        }
    }

    public function testCountriesAndPrefixes(): void
    {
        self::assertTrue(TaxProfile::isCountry('AT'));
        self::assertFalse(TaxProfile::isCountry('at'));
        self::assertFalse(TaxProfile::isCountry('XX'));
        self::assertSame('EL', TaxProfile::prefixOf('GR'));
        self::assertNull(TaxProfile::prefixOf('CH'));
        self::assertNull(TaxProfile::prefixOf('GB'));
        self::assertTrue(TaxProfile::isEuVat('ATU12345678'));
        self::assertFalse(TaxProfile::isEuVat('CHE123456789MWST'));
    }
}
