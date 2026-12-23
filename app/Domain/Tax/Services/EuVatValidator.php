<?php

namespace App\Domain\Tax\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class EuVatValidator
{
    /** @var array<string, string> */
    public const PATTERNS = [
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
        'IE' => '/^IE\d{7}[A-W]{1,2}$|^IE\d[A-Z+*]\d{5}[A-W]$/',
        'IT' => '/^IT\d{11}$/',
        'LT' => '/^LT(\d{9}|\d{12})$/',
        'LU' => '/^LU\d{8}$/',
        'LV' => '/^LV\d{11}$/',
        'MT' => '/^MT\d{8}$/',
        'NL' => '/^NL\d{9}B\d{2}$/',
        'PL' => '/^PL\d{10}$/',
        'PT' => '/^PT\d{9}$/',
        'RO' => '/^RO\d{2,10}$/',
        'SE' => '/^SE\d{12}$/',
        'SI' => '/^SI\d{8}$/',
        'SK' => '/^SK\d{10}$/',
    ];

    public static function normalize(string $vatNumber): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $vatNumber));
        if (str_starts_with($clean, 'GR')) {
            $clean = 'EL'.substr($clean, 2);
        }

        return $clean;
    }

    public static function isValidFormat(string $vatNumber): bool
    {
        $clean = self::normalize($vatNumber);
        if (strlen($clean) < 4) {
            return false;
        }
        $country = substr($clean, 0, 2);
        $pattern = self::PATTERNS[$country] ?? null;

        return $pattern !== null && (bool) preg_match($pattern, $clean);
    }

    /**
     * Validate against the EU VIES REST API with 24h caching.
     *
     * @return array{valid: bool, format_valid: bool, country_code: string, vat_number: string, name: ?string, address: ?string, source: string}
     */
    public function verify(string $vatNumber, bool $liveLookup = true): array
    {
        $clean = self::normalize($vatNumber);
        $country = substr($clean, 0, 2);
        $number = substr($clean, 2);
        $formatOk = self::isValidFormat($clean);

        if (! $formatOk) {
            return [
                'valid' => false,
                'format_valid' => false,
                'country_code' => $country,
                'vat_number' => $clean,
                'name' => null,
                'address' => null,
                'source' => 'format',
            ];
        }

        if (! $liveLookup) {
            return [
                'valid' => true,
                'format_valid' => true,
                'country_code' => $country,
                'vat_number' => $clean,
                'name' => null,
                'address' => null,
                'source' => 'format',
            ];
        }

        return Cache::remember('wento.vies.'.$clean, 86400, function () use ($country, $number, $clean) {
            try {
                $resp = Http::timeout(6)->post('https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number', [
                    'countryCode' => $country,
                    'vatNumber' => $number,
                ]);
                $json = $resp->json() ?? [];

                return [
                    'valid' => (bool) ($json['valid'] ?? false),
                    'format_valid' => true,
                    'country_code' => $country,
                    'vat_number' => $clean,
                    'name' => isset($json['name']) ? (string) $json['name'] : null,
                    'address' => isset($json['address']) ? (string) $json['address'] : null,
                    'source' => 'vies',
                ];
            } catch (\Throwable) {
                return [
                    'valid' => false,
                    'format_valid' => true,
                    'country_code' => $country,
                    'vat_number' => $clean,
                    'name' => null,
                    'address' => null,
                    'source' => 'vies_unavailable',
                ];
            }
        });
    }

    public function isReverseChargeEligible(string $vatNumber, string $buyerCountry, string $sellerCountry, bool $liveLookup = true): bool
    {
        $buyer = strtoupper(trim($buyerCountry));
        $seller = strtoupper(trim($sellerCountry));
        if ($buyer === '' || $seller === '' || $buyer === $seller) {
            return false;
        }
        $buyer = $buyer === 'GR' ? 'EL' : $buyer;
        $seller = $seller === 'GR' ? 'EL' : $seller;
        if (! isset(self::PATTERNS[$buyer]) || ! isset(self::PATTERNS[$seller])) {
            return false;
        }

        $check = $this->verify($vatNumber, $liveLookup);

        return $check['valid'] && $check['country_code'] === $buyer;
    }
}
