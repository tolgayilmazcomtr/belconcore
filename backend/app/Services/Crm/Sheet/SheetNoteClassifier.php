<?php

namespace App\Services\Crm\Sheet;

use App\Support\TextNormalizer;

/**
 * Sheet'teki serbest metin (Priority kolonu ve takip notları) → kategori / sonuç / öncelik.
 * Kurallar config/crm_import_map.php içindedir.
 */
class SheetNoteClassifier
{
    private array $categories = [];
    private array $highIntent = [];
    private array $overrides = [];
    private array $lostReasons = [];
    private array $precedence;
    private array $categoryOutcome;

    public function __construct(?array $map = null)
    {
        $map ??= config('crm_import_map');
        foreach ($map['categories'] as $cat => $words) {
            $this->categories[$cat] = array_map([TextNormalizer::class, 'forCompare'], $words);
        }
        $this->highIntent = array_map([TextNormalizer::class, 'forCompare'], $map['high_intent']);
        foreach ($map['outcome_overrides'] as $k => $v) $this->overrides[TextNormalizer::forCompare($k)] = $v;
        foreach ($map['lost_reasons'] as $k => $v) $this->lostReasons[TextNormalizer::forCompare($k)] = $v;
        $this->precedence = $map['status_precedence'];
        $this->categoryOutcome = $map['category_outcome'];
    }

    /**
     * @return array{high_intent: bool, categories: string[], top: ?string, outcome: ?string, known: bool}
     */
    public function classify(string $text): array
    {
        $n = ' ' . TextNormalizer::forCompare($text) . ' ';

        $high = false;
        foreach ($this->highIntent as $w) {
            if (str_contains($n, " {$w} ")) { $high = true; break; }
        }

        $cats = [];
        $tokens = preg_split('/\s+/', trim($n), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($this->categories as $cat => $words) {
            foreach ($words as $w) {
                if ($w === '') continue;
                // Kısa anahtar kelimeler (ör. "wp") yalnızca tam kelime olarak eşleşir
                $hit = mb_strlen($w) <= 3 ? str_contains($n, " {$w} ") : str_contains($n, $w);
                if ($hit || $this->fuzzyWord($w, $tokens)) { $cats[] = $cat; break; }
            }
        }

        // Yalnızca saat / süre içeren not ("14.00", "15-16", "saat 15.00", "30dk") → geri arama zamanı
        if (!$cats && preg_match('/^(saat )?\d{1,2}( \d{2})?( \d{1,2}( \d{2})?)?( ?dk| ?dakika)?$/', trim($n))) {
            $cats[] = 'follow_up';
        }

        $top = $this->top($cats);
        $outcome = null;
        if ($top) {
            $outcome = $this->categoryOutcome[$top] ?? null;
            // Yalnızca en baskın kategori ulaşılamama / takip ise ayrıntılı sonucu kullan
            if (in_array($top, ['unreachable', 'follow_up'], true)) {
                foreach ($this->overrides as $w => $o) {
                    if (str_contains($n, $w)) { $outcome = $o; break; }
                }
            }
        }

        return [
            'high_intent' => $high,
            'categories'  => $cats,
            'top'         => $top,
            'outcome'     => $outcome,
            'known'       => $high || $cats !== [],
        ];
    }

    /**
     * Tek kelimelik ve en az 7 harfli anahtar kelimelerde 1 harflik yazım hatasını tolere eder
     * ("görüşşüldü", "ulaşıllamadı", "danışaacak").
     */
    private function fuzzyWord(string $keyword, array $tokens): bool
    {
        if (str_contains($keyword, ' ') || strlen($keyword) < 7) return false;
        foreach ($tokens as $t) {
            if (abs(strlen($t) - strlen($keyword)) <= 1 && levenshtein($t, $keyword) <= 1) return true;
        }
        return false;
    }

    /** Kategoriler arasından önceliği en yüksek olanı */
    public function top(array $cats): ?string
    {
        foreach ($this->precedence as $p) {
            if (in_array($p, $cats, true)) return $p;
        }
        return null;
    }

    public function lostReason(string $text): ?string
    {
        $n = TextNormalizer::forCompare($text);
        foreach ($this->lostReasons as $w => $reason) {
            if (str_contains($n, $w)) return $reason;
        }
        return null;
    }
}
