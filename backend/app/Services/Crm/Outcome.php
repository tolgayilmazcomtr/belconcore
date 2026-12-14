<?php

namespace App\Services\Crm;

use App\Models\Lead;

/**
 * Arama / temas sonucu sözlüğü (yol haritası 3.3) ve sonuca göre önerilen durum.
 */
class Outcome
{
    public const LABELS = [
        'answered'           => 'Görüşüldü',
        'no_answer'          => 'Cevap yok',
        'busy'               => 'Meşgul',
        'unreachable'        => 'Ulaşılamadı',
        'wrong_number'       => 'Yanlış numara',
        'not_interested'     => 'İlgilenmiyor',
        'callback_requested' => 'Geri arama istedi',
        'info_sent'          => 'Bilgi / katalog iletildi',
        'appointment_set'    => 'Randevu alındı',
        'visited'            => 'Ofisi ziyaret etti',
        'offer_sent'         => 'Teklif iletildi',
    ];

    /** Ulaşılamayan (deneme sayılan ama temas kurulamayan) sonuçlar */
    public const NOT_REACHED = ['no_answer', 'busy', 'unreachable'];

    /** Pipeline'da ileri/geri karşılaştırması için sıra */
    private const RANK = [
        'new' => 0, 'unreachable' => 1, 'contacted' => 2, 'follow_up' => 3, 'qualified' => 4,
        'appointment' => 5, 'proposal' => 6, 'won' => 9, 'lost' => 9, 'invalid' => 9,
    ];

    public static function keys(): array
    {
        return array_keys(self::LABELS);
    }

    public static function rank(string $status): int
    {
        return self::RANK[$status] ?? 0;
    }

    /**
     * Sonuca göre önerilen yeni durum. Kapalı lead'ler ve geri gidiş önerilmez (null döner).
     */
    public static function suggestStatus(string $outcome, string $current, bool $hasFollowUp = false): ?string
    {
        if (in_array($current, Lead::CLOSED_STATUSES, true)) return null;

        $target = match ($outcome) {
            'wrong_number'                                  => 'invalid',
            'not_interested'                                => 'lost',
            'no_answer', 'busy', 'unreachable'              => 'unreachable',
            'answered'                                      => $hasFollowUp ? 'follow_up' : 'contacted',
            'callback_requested', 'info_sent'               => 'follow_up',
            'appointment_set', 'visited'                    => 'appointment',
            'offer_sent'                                    => 'proposal',
            default                                         => null,
        };

        if (!$target || $target === $current) return null;
        if (in_array($target, Lead::CLOSED_STATUSES, true)) return $target;
        return self::rank($target) > self::rank($current) ? $target : null;
    }
}
