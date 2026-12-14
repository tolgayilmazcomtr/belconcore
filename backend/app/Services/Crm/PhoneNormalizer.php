<?php

namespace App\Services\Crm;

/**
 * Telefon numaralarını karşılaştırılabilir tek biçime çevirir.
 *  - Türkiye numaraları: son 10 hane (5xxxxxxxxx / 2xxxxxxxxx ...)
 *  - Yurt dışı numaralar: '+' + ülke kodu dahil rakamlar (E.164)
 * Meta export'undaki "p:" öneki, boşluk, parantez, tire temizlenir.
 */
class PhoneNormalizer
{
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) return null;
        $s = trim(preg_replace('/^p:/i', '', trim($raw)));
        if ($s === '') return null;

        $hasPlus = str_starts_with($s, '+');
        $digits = preg_replace('/\D+/', '', $s);
        if ($digits === '' || strlen($digits) < 7) return null;

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hasPlus = true;
        }

        // 90 5xx xxx xx xx
        if (strlen($digits) === 12 && str_starts_with($digits, '90')) {
            return substr($digits, 2);
        }
        // 0 5xx xxx xx xx
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 1);
        }
        // 5xx xxx xx xx (başında yanlışlıkla + olsa bile)
        if (strlen($digits) === 10 && preg_match('/^[2-5]/', $digits)) {
            return $digits;
        }
        // Yurt dışı
        if ($hasPlus && strlen($digits) >= 8 && strlen($digits) <= 15) {
            return '+' . $digits;
        }
        // Tanınamayan biçim: son 10 hane ile en iyi tahmin
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    public static function isTurkish(?string $normalized): bool
    {
        return $normalized !== null && !str_starts_with($normalized, '+') && strlen($normalized) === 10;
    }

    /**
     * Arama kutusu için: sorgudaki rakamlardan LIKE ile aranabilecek parça üretir.
     * En az 4 rakam yoksa null.
     */
    public static function searchFragment(string $query): ?string
    {
        $digits = preg_replace('/\D+/', '', $query);
        if (strlen($digits) < 4) return null;
        if (strlen($digits) >= 11) {
            return self::normalize($digits) ?? $digits;
        }
        return ltrim($digits, '0') ?: $digits;
    }
}
