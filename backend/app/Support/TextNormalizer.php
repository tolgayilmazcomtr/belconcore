<?php

namespace App\Support;

class TextNormalizer
{
    /**
     * Not karşılaştırması için metni sadeleştirir: küçük harf, Türkçe karakterler ASCII'ye katlanır
     * (ç→c, ğ→g, ı/İ→i, ö→o, ş→s, ü→u), noktalama ve fazla boşluk temizlenir.
     * "Görüşüldü - katalog iletildi.", "gorusuldu katalog iletildi" ve "GÖRÜŞÜLDÜ KATALOG İLETİLDİ" aynı sonucu verir.
     */
    public static function forCompare(?string $text): string
    {
        if ($text === null) return '';
        $t = mb_strtolower($text, 'UTF-8');
        $t = strtr($t, [
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'i̇' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
            'â' => 'a', 'î' => 'i', 'û' => 'u',
        ]);
        $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        return trim(preg_replace('/\s+/u', ' ', $t));
    }
}
