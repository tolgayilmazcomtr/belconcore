<?php

namespace App\Services\Crm\Sheet;

use App\Support\TextNormalizer;
use RuntimeException;

/**
 * Meta Lead Ads → Google Sheet export'unu (CSV) satır gruplarına ayırır.
 *
 * Beklenen yapı (yol haritası 0.2):
 *  - Başlık satırı 'created_time' içeren satırdır (genellikle 2. satır).
 *  - Lead id kolonu başlıksızdır; değerleri "l:" ile başlar.
 *  - "Priority" kolonu arama sonucu, ondan sonraki tüm kolonlar ("id" başlıklı dahil) kronolojik takip notlarıdır.
 *  - Aynı lead birden fazla satırda olabilir → lead id'ye göre birleştirilir.
 *
 * Çıktı: her lead için ['id','fields'=>[...], 'answers'=>[...], 'outcome_texts'=>[...], 'notes'=>[...], 'row_numbers'=>[...]]
 */
class SheetLeadParser
{
    private const FIELD_HEADERS = [
        'created_time'  => ['created_time'],
        'ad_id'         => ['ad_id'],
        'ad_name'       => ['ad_name'],
        'adset_id'      => ['adset_id'],
        'adset_name'    => ['adset_name'],
        'campaign_id'   => ['campaign_id'],
        'campaign_name' => ['campaign_name'],
        'form_id'       => ['form_id'],
        'form_name'     => ['form_name'],
        'is_organic'    => ['is_organic'],
        'platform'      => ['platform'],
        'full_name'     => ['adı_soyadı', 'full_name', 'ad_soyad', 'isim'],
        'phone'         => ['telefon_numarası', 'phone_number', 'telefon', 'phone'],
        'email'         => ['e-posta', 'email', 'eposta'],
        'lead_status'   => ['lead_status'],
        'outcome'       => ['priority'],
    ];

    /** @var array<string,int> */
    public array $columns = [];
    public int $leadIdColumn = 0;
    public array $noteColumns = [];
    public array $answerColumns = [];
    public array $headers = [];
    public int $dataRows = 0;
    /** Meta'nın test lead'leri ("<test lead: dummy data…>", test@meta.com) atlanır */
    public int $skippedTestLeads = 0;

    public function parse(string $csv): array
    {
        $rows = $this->readCsv($csv);
        $headerIndex = $this->findHeaderRow($rows);
        if ($headerIndex === null) {
            throw new RuntimeException("Başlık satırı bulunamadı ('created_time' kolonu yok).");
        }

        $this->headers = array_map(fn($h) => trim((string) $h), $rows[$headerIndex]);
        $this->mapColumns($rows, $headerIndex);

        $leads = [];
        $order = [];
        $lastCreated = null; // tarihsiz (elle eklenmiş) satırlar için sıradaki önceki tarih
        foreach ($rows as $i => $r) {
            if ($i === $headerIndex) continue;
            $id = trim((string) ($r[$this->leadIdColumn] ?? ''));
            $manual = false;
            if (!str_starts_with($id, 'l:')) {
                // Başvuru no'su olmayan ama telefon/e-postası olan satır: Meta bağlantısı kesikken elle eklenmiş kayıt
                $manualKey = $this->manualKey($r);
                if ($manualKey === null) continue;
                $manual = true;
            }
            if ($this->isMetaTestLead($r)) { $this->skippedTestLeads++; continue; }
            $this->dataRows++;
            $key = $manual ? $manualKey : substr($id, 2);

            if (!isset($leads[$key])) {
                $leads[$key] = ['id' => $key, 'manual' => $manual, 'date_estimated' => false, 'fields' => [], 'answers' => [], 'outcome_texts' => [], 'notes' => [], 'row_numbers' => []];
                $order[] = $key;
            }
            $lead = &$leads[$key];
            $lead['row_numbers'][] = $i + 1;

            $ct = isset($this->columns['created_time']) ? trim((string) ($r[$this->columns['created_time']] ?? '')) : '';
            if ($this->isPlaceholder($ct)) $ct = '';
            if ($ct !== '') {
                $lastCreated = $ct;
            } elseif (empty($lead['fields']['created_time']) && $lastCreated) {
                // Tarih yok: Sheet'te kendinden önceki tarihli satırın tarihi tahmin olarak kullanılır
                $lead['fields']['created_time'] = $lastCreated;
                $lead['date_estimated'] = true;
            }

            // Alanlar: boş olmayan ilk değer korunur, eksikler sonraki satırlardan tamamlanır
            foreach ($this->columns as $field => $col) {
                if ($field === 'outcome') continue;
                $v = trim((string) ($r[$col] ?? ''));
                if ($this->isMetaError($v)) $v = ''; // yetki hatası metni yerine sonraki satırdaki gerçek değer kullanılsın
                if (!in_array($field, ['full_name', 'phone', 'email'], true) && $this->isPlaceholder($v)) $v = '';
                if ($field === 'created_time' && $v !== '' && $lead['date_estimated']) {
                    // Gerçek tarih sonraki bir satırda geldiyse tahmini tarihi değiştir
                    $lead['fields']['created_time'] = $v;
                    $lead['date_estimated'] = false;
                    continue;
                }
                if ($v !== '' && empty($lead['fields'][$field])) $lead['fields'][$field] = $v;
            }
            foreach ($this->answerColumns as $col) {
                $v = trim((string) ($r[$col] ?? ''));
                if ($v !== '' && empty($lead['answers'][$this->headers[$col]])) $lead['answers'][$this->headers[$col]] = $v;
            }

            // Arama sonucu ve notlar: tüm satırların birleşimi, sıra korunur, tekrarlar atılır
            if (isset($this->columns['outcome'])) {
                $this->pushUnique($lead['outcome_texts'], (string) ($r[$this->columns['outcome']] ?? ''));
            }
            foreach ($this->noteColumns as $col) {
                $this->pushUnique($lead['notes'], (string) ($r[$col] ?? ''));
            }
            unset($lead);
        }

        return array_map(fn($k) => $leads[$k], $order);
    }

    /**
     * Başlık satırı: veri satırı olmayan (ilk hücresi "l:" ile başlamayan) ve bilinen kolon adlarıyla
     * en çok eşleşen satır. Sheet'e sonradan yapıştırılmış başlık kalıntıları (ör. bir veri satırının
     * sağındaki "id, created_time, ad_id…") yanlışlıkla başlık sayılmaz.
     */
    private function findHeaderRow(array $rows): ?int
    {
        $known = array_merge(...array_values(self::FIELD_HEADERS));
        $best = null; $bestScore = 0;
        foreach (array_slice($rows, 0, 20, true) as $i => $r) {
            $first = trim((string) ($r[0] ?? ''));
            if (str_starts_with($first, 'l:')) continue;
            $cells = array_map(fn($c) => mb_strtolower(trim((string) $c)), $r);
            if (!in_array('created_time', $cells, true)) continue;
            $score = count(array_intersect($cells, $known));
            if ($score > $bestScore) { $best = $i; $bestScore = $score; }
        }
        return $best;
    }

    private function mapColumns(array $rows, int $headerIndex): void
    {
        $norm = array_map(fn($h) => mb_strtolower($h), $this->headers);

        foreach (self::FIELD_HEADERS as $field => $candidates) {
            foreach ($candidates as $c) {
                $idx = array_search($c, $norm, true);
                if ($idx !== false) { $this->columns[$field] = $idx; break; }
            }
        }

        // Lead id kolonu: değerleri "l:" ile başlayan kolon
        $sample = array_slice($rows, $headerIndex + 1, 50);
        $best = null; $bestHits = 0;
        foreach (array_keys($this->headers) as $col) {
            $hits = count(array_filter($sample, fn($r) => str_starts_with(trim((string) ($r[$col] ?? '')), 'l:')));
            if ($hits > $bestHits) { $best = $col; $bestHits = $hits; }
        }
        if ($best === null) throw new RuntimeException('Lead id kolonu bulunamadı (değerleri "l:" ile başlayan kolon yok).');
        $this->leadIdColumn = $best;

        // Not kolonları: Priority'den sonraki tüm kolonlar
        $outcomeCol = $this->columns['outcome'] ?? null;
        if ($outcomeCol !== null) {
            for ($c = $outcomeCol + 1; $c < count($this->headers); $c++) $this->noteColumns[] = $c;
        }

        // Form soruları: bilinen alanlar, lead id ve notlar dışında kalan ve '?' içeren / platform ile ad arasında kalan kolonlar
        $known = array_merge(array_values($this->columns), [$this->leadIdColumn], $this->noteColumns);
        foreach ($this->headers as $col => $h) {
            if (in_array($col, $known, true) || $h === '') continue;
            $this->answerColumns[] = $col;
        }
    }

    /** Elle eklenen satırlarda boş kolonlara yazılan yer tutucular ("1", "-", "x") */
    private function isPlaceholder(string $v): bool
    {
        return in_array(mb_strtolower(trim($v)), ['1', '-', 'x', '0', 'null'], true);
    }

    /** Başvuru no'su olmayan satır için kalıcı anahtar: normalize telefon, yoksa e-posta */
    private function manualKey(array $r): ?string
    {
        $phone = isset($this->columns['phone']) ? trim((string) ($r[$this->columns['phone']] ?? '')) : '';
        if ($phone !== '' && !$this->isPlaceholder($phone) && !in_array(mb_strtolower($phone), $this->headerVocab(), true)) {
            $n = \App\Services\Crm\PhoneNormalizer::normalize($phone);
            if ($n) return 'manual:' . $n;
        }
        $email = isset($this->columns['email']) ? mb_strtolower(trim((string) ($r[$this->columns['email']] ?? ''))) : '';
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) return 'manual:' . $email;
        return null;
    }

    private function isMetaTestLead(array $r): bool
    {
        foreach (['full_name', 'phone', 'email'] as $f) {
            if (!isset($this->columns[$f])) continue;
            $v = mb_strtolower(trim((string) ($r[$this->columns[$f]] ?? '')));
            if (str_contains($v, 'test lead') || str_contains($v, 'dummy data') || $v === 'test@meta.com') return true;
        }
        return false;
    }

    private ?array $vocab = null;

    private function headerVocab(): array
    {
        if ($this->vocab === null) {
            $this->vocab = array_values(array_unique(array_merge(
                array_merge(...array_values(self::FIELD_HEADERS)),
                ['id', 'lead_status', 'priority'],
                array_filter(array_map(fn($h) => mb_strtolower($h), $this->headers)),
            )));
        }
        return $this->vocab;
    }

    private function isMetaError(string $v): bool
    {
        if ($v === '') return false;
        $n = TextNormalizer::forCompare($v);
        foreach (config('crm_import_map.meta_error_markers', []) as $m) {
            if (str_contains($n, TextNormalizer::forCompare($m))) return true;
        }
        return false;
    }

    private function pushUnique(array &$list, string $text): void
    {
        $t = trim($text);
        if ($t === '' || $t === '-' || $t === '0') return;
        // Yapıştırılmış başlık kalıntıları ("id", "created_time", "ad_name"…) not değildir
        if (in_array(mb_strtolower($t), $this->headerVocab(), true)) return;
        $n = TextNormalizer::forCompare($t);
        if ($n === '') return;
        foreach ($list as $existing) {
            if (TextNormalizer::forCompare($existing) === $n) return;
        }
        $list[] = $t;
    }

    private function readCsv(string $csv): array
    {
        // UTF-8 BOM temizliği
        if (str_starts_with($csv, "\xEF\xBB\xBF")) $csv = substr($csv, 3);
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $first = fgets($fh) ?: '';
        rewind($fh);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $rows = [];
        while (($r = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            if ($r === [null]) continue;
            $rows[] = $r;
        }
        fclose($fh);
        return $rows;
    }
}
