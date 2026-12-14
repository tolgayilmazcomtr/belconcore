<?php

namespace App\Services\Contracts;

/** Tutarı Türkçe yazıya çevirir: 8000000 → "Sekiz Milyon Türk Lirası" */
class TurkishNumber
{
    private const ONES = ['', 'Bir', 'İki', 'Üç', 'Dört', 'Beş', 'Altı', 'Yedi', 'Sekiz', 'Dokuz'];
    private const TENS = ['', 'On', 'Yirmi', 'Otuz', 'Kırk', 'Elli', 'Altmış', 'Yetmiş', 'Seksen', 'Doksan'];
    private const GROUPS = ['', 'Bin', 'Milyon', 'Milyar', 'Trilyon'];

    public static function words(int $n): string
    {
        if ($n === 0) return 'Sıfır';
        $parts = [];
        $g = 0;
        while ($n > 0 && $g < count(self::GROUPS)) {
            $chunk = $n % 1000;
            if ($chunk) {
                // "Bir Bin" denmez, "Bin" denir
                $txt = ($g === 1 && $chunk === 1) ? '' : self::hundreds($chunk);
                $parts[] = trim($txt . ' ' . self::GROUPS[$g]);
            }
            $n = intdiv($n, 1000);
            $g++;
        }
        return implode(' ', array_reverse($parts));
    }

    private static function hundreds(int $n): string
    {
        $h = intdiv($n, 100);
        $t = intdiv($n % 100, 10);
        $o = $n % 10;
        $s = [];
        if ($h) $s[] = ($h > 1 ? self::ONES[$h] . ' ' : '') . 'Yüz';
        if ($t) $s[] = self::TENS[$t];
        if ($o) $s[] = self::ONES[$o];
        return implode(' ', $s);
    }

    public static function money(float $amount, string $currency = 'TRY'): string
    {
        $amount = round(abs($amount), 2);
        $lira = (int) floor($amount);
        $kurus = (int) round(($amount - $lira) * 100);
        $unit = ['TRY' => ['Türk Lirası', 'Kuruş'], 'USD' => ['ABD Doları', 'Sent'], 'EUR' => ['Avro', 'Sent']][$currency] ?? ['Türk Lirası', 'Kuruş'];
        $s = self::words($lira) . ' ' . $unit[0];
        if ($kurus) $s .= ' ' . self::words($kurus) . ' ' . $unit[1];
        return $s;
    }

    public static function format(float $amount, string $suffix = ' TL'): string
    {
        return number_format($amount, 2, ',', '.') . $suffix;
    }
}
