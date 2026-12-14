<?php

namespace App\Services\Crm\Sheet;

use App\Services\Crm\LeadData;
use App\Support\TextNormalizer;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * SheetLeadParser çıktısını LeadData'ya çevirir: durum, öncelik, son sonuç, kayıp nedeni, deneme sayısı ve notlar.
 */
class SheetLeadMapper
{
    /** Tanınmayan metinler (rapor için): metin → adet */
    public array $unknownTexts = [];
    public int $textsTotal = 0;
    public int $textsUnknown = 0;
    /** Yalnızca "Priority" (arama sonucu) kolonu için — kabul kriteri ≤ %2 */
    public int $outcomeTotal = 0;
    public int $outcomeUnknown = 0;

    public const PRE_NOTES_TAG = 'not-oncesi-donem';

    /** Bu tarihten önce gelip notu olmayan lead'ler "Görüşüldü" sayılır (Sheet'te not tutulmaya başlanmadan önceki dönem) */
    public ?CarbonInterface $notesStartedAt = null;
    public int $assumedContacted = 0;

    public function __construct(private SheetNoteClassifier $classifier) {}

    /**
     * Sheet'te not tutulmaya başlanan an: arama sonucu ("High Intent" hariç) veya notu olan en erken başvuru.
     */
    public function detectNotesStart(array $parsedLeads): ?CarbonInterface
    {
        $first = null;
        foreach ($parsedLeads as $p) {
            $hasOutcome = collect($p['outcome_texts'])->contains(fn($t) => !$this->classifier->classify($t)['high_intent'] || $this->classifier->classify($t)['categories']);
            if (!$hasOutcome && !$p['notes']) continue;
            try { $d = Carbon::parse($p['fields']['created_time'] ?? '')->utc(); } catch (\Throwable) { continue; }
            if (!$first || $d->lt($first)) $first = $d;
        }
        return $first;
    }

    public function map(array $parsed, int $projectId, string $externalSource = 'sheet'): LeadData
    {
        $f = $parsed['fields'];
        $map = config('crm_import_map');

        $submittedAt = null;
        if (!empty($f['created_time'])) {
            try { $submittedAt = Carbon::parse($f['created_time'])->utc(); } catch (\Throwable) {}
        }

        $clean = fn(?string $v) => $this->cleanMeta($v, $map['meta_error_markers']);

        // ── Sonuç ve notları sınıflandır ──
        $priority = null;
        $cats = [];
        $lastOutcome = null;
        $attempts = 0;
        $lostReason = null;
        $notes = [];
        $seq = 0;

        $texts = [];
        foreach ($parsed['outcome_texts'] as $t) $texts[] = ['text' => $t, 'kind' => 'outcome'];
        foreach ($parsed['notes'] as $t) $texts[] = ['text' => $t, 'kind' => 'note'];

        foreach ($texts as $item) {
            $text = $item['text'];
            $c = $this->classifier->classify($text);
            $this->textsTotal++;

            if ($c['high_intent']) $priority = 'high';
            $isOnlyHighIntent = $c['high_intent'] && $c['categories'] === [];

            if ($item['kind'] === 'outcome') {
                $this->outcomeTotal++;
                if (!$c['known']) $this->outcomeUnknown++;
            }
            if (!$c['known']) {
                $this->textsUnknown++;
                $key = mb_strtolower(trim($text));
                $this->unknownTexts[$key] = ($this->unknownTexts[$key] ?? 0) + 1;
            }

            if ($isOnlyHighIntent) continue; // "High Intent" bir temas değil, not olarak da eklenmez

            $cats = array_merge($cats, $c['categories']);
            $attempts++;
            if ($c['outcome']) $lastOutcome = $c['outcome'];
            if (in_array('lost', $c['categories'], true) || in_array('invalid', $c['categories'], true)) {
                $lostReason ??= $this->classifier->lostReason($text);
            }

            $seq++;
            $notes[] = [
                'text'        => $text,
                'type'        => $item['kind'] === 'outcome' ? 'call' : 'note',
                'subject'     => $item['kind'] === 'outcome' ? 'Sheet: arama sonucu' : "Sheet notu #{$seq}",
                'outcome'     => $c['outcome'],
                'occurred_at' => $this->noteTime($text, $submittedAt, $seq),
            ];
        }

        if (!empty($parsed['date_estimated']) && $submittedAt) {
            $notes[] = [
                'text'        => 'Sheet\'e elle eklenen kayıt (Meta bağlantısı kesikken). Başvuru tarihi Sheet sırasına göre tahmin edildi: '
                               . $submittedAt->copy()->timezone(config('app.timezone'))->format('d.m.Y H:i') . '.',
                'type'        => 'system',
                'subject'     => 'Tahmini tarih',
                'outcome'     => null,
                'occurred_at' => $submittedAt->copy(),
            ];
        }

        $realNotes = array_filter($notes, fn($n) => ($n['type'] ?? '') !== 'system');
        $status = $this->classifier->top(array_unique($cats));
        if ($status === null && $realNotes) $status = 'contacted'; // notu var ama tanınmıyor → temas kurulmuş say

        // Not tutulmaya başlanmadan önceki dönem: ekip bu lead'lerle görüştü ama Sheet'e yazmadı
        $tags = [];
        if (!$realNotes && $this->notesStartedAt && $submittedAt && $submittedAt->lt($this->notesStartedAt)) {
            $status = 'contacted';
            $tags[] = self::PRE_NOTES_TAG;
            $this->assumedContacted++;
            $notes[] = [
                'text'        => 'Sheet\'te not tutulmaya başlanmadan önceki dönemde (' . $this->notesStartedAt->copy()->timezone(config('app.timezone'))->format('d.m.Y')
                               . ' öncesi) gelen lead. Ekip görüştüğü için "Görüşüldü" olarak işaretlendi; görüşme notu yok.',
                'type'        => 'system',
                'subject'     => 'Eski dönem kaydı',
                'outcome'     => null,
                'occurred_at' => $submittedAt->copy()->addMinute(),
            ];
        }
        if ($status === 'lost' && !$lostReason) {
            foreach (array_reverse($notes) as $n) {
                if ($r = $this->classifier->lostReason($n['text'])) { $lostReason = $r; break; }
            }
            $lostReason ??= 'Sheet: ' . mb_substr(end($notes)['text'] ?? 'kayıp', 0, 200);
        }
        if ($status === 'invalid') $lostReason ??= 'Geçersiz numara / talep';

        $answers = $parsed['answers'];
        $purpose = $contactPref = null;
        foreach ($answers as $q => $a) {
            $qn = TextNormalizer::forCompare($q);
            $an = TextNormalizer::forCompare($a);
            if (str_contains($qn, 'amaç') || str_contains($qn, 'amac')) $purpose = $this->lookup($an, $map['purpose']);
            if (str_contains($qn, 'tercih')) $contactPref = $this->lookup($an, $map['contact_preference']);
        }

        $strip = fn(?string $v) => $v === null ? null : (preg_replace('/^(ag|as|c|f|l|p):/', '', $v) ?: null);

        return new LeadData(
            projectId: $projectId,
            externalSource: $externalSource,
            externalId: !empty($parsed['manual']) ? null : $parsed['id'],
            fullName: $this->cleanName($f['full_name'] ?? null),
            phone: $f['phone'] ?? null,
            email: $f['email'] ?? null,
            platform: isset($f['platform']) ? mb_strtolower($f['platform']) : null,
            campaignId: $strip($f['campaign_id'] ?? null),
            campaignName: $clean($f['campaign_name'] ?? null),
            adsetId: $strip($f['adset_id'] ?? null),
            adsetName: $clean($f['adset_name'] ?? null),
            adId: $strip($f['ad_id'] ?? null),
            adName: $clean($f['ad_name'] ?? null),
            formId: $strip($f['form_id'] ?? null),
            formName: $clean($f['form_name'] ?? null),
            purpose: $purpose,
            contactPreference: $contactPref,
            formAnswers: $answers ?: null,
            priority: $priority,
            status: $status ?? 'new',
            lastOutcome: $lastOutcome,
            lostReason: in_array($status, ['lost', 'invalid'], true) ? $lostReason : null,
            contactAttempts: $attempts,
            submittedAt: $submittedAt,
            notes: $notes,
            tags: $tags,
        );
    }

    /**
     * Notun içindeki "dd.mm" tarihini yakalar (ör. "20sinde gelecekler 20.10"); yoksa başvuru + sıra.
     */
    private function noteTime(string $text, ?CarbonInterface $submitted, int $seq): ?CarbonInterface
    {
        $base = $submitted?->copy() ?? null;
        if (preg_match('/(?<!\d)(\d{1,2})[.\/](\d{1,2})(?:[.\/](\d{2,4}))?(?!\d)/', $text, $m)) {
            $d = (int) $m[1]; $mo = (int) $m[2];
            if ($d >= 1 && $d <= 31 && $mo >= 1 && $mo <= 12) {
                $year = isset($m[3]) ? (int) (strlen($m[3]) === 2 ? '20' . $m[3] : $m[3]) : ($base?->year ?? now()->year);
                try {
                    $dt = Carbon::create($year, $mo, $d, 12, 0, 0, config('app.timezone'))->utc();
                    if ($base && !isset($m[3]) && $dt->lt($base->copy()->startOfDay())) $dt->addYear();
                    if ($dt->lte(now()) && (!$base || $dt->gte($base->copy()->startOfDay()))) {
                        return $dt->addSeconds($seq);
                    }
                } catch (\Throwable) {}
            }
        }
        return $base?->copy()->addMinutes($seq);
    }

    private function lookup(string $value, array $table): ?string
    {
        foreach ($table as $needle => $target) {
            if (str_contains($value, TextNormalizer::forCompare($needle))) return $target;
        }
        return null;
    }

    private function cleanMeta(?string $v, array $markers): ?string
    {
        if ($v === null || trim($v) === '') return null;
        $n = TextNormalizer::forCompare($v);
        foreach ($markers as $m) {
            if (str_contains($n, TextNormalizer::forCompare($m))) return null;
        }
        return trim($v);
    }

    /** Bozuk kodlanmış (mojibake) veya sayfa adı gibi görünen isimleri olduğu gibi bırakır, sadece kırpar */
    private function cleanName(?string $v): ?string
    {
        $v = $v !== null ? trim(preg_replace('/\s+/u', ' ', $v)) : null;
        return $v === '' ? null : $v;
    }
}
