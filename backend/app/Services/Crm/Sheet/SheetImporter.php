<?php

namespace App\Services\Crm\Sheet;

use App\Services\Crm\LeadIngestService;
use App\Services\Crm\PhoneNormalizer;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Google Sheet (Meta Lead Ads export) → CORE aktarımı. Tek seferlik geçmiş aktarımı (Faz 2)
 * ve periyodik senkron (Faz 3) aynı servisi kullanır.
 *
 * dry_run: her şey tek transaction içinde çalışır ve sonunda geri alınır; rapor gerçek çalıştırmayla aynıdır.
 */
class SheetImporter
{
    public function __construct(
        private LeadIngestService $ingest,
        private SheetNoteClassifier $classifier,
    ) {}

    public static function exportUrl(string $sheetIdOrUrl, string $gid = '0'): string
    {
        if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $sheetIdOrUrl, $m)) $id = $m[1];
        else $id = $sheetIdOrUrl;
        if (preg_match('/[#&?]gid=(\d+)/', $sheetIdOrUrl, $g)) $gid = $g[1];
        return "https://docs.google.com/spreadsheets/d/{$id}/export?format=csv&gid={$gid}";
    }

    public function download(string $sheetIdOrUrl, string $gid = '0'): string
    {
        $url = str_contains($sheetIdOrUrl, '/export?') ? $sheetIdOrUrl : self::exportUrl($sheetIdOrUrl, $gid);
        $res = Http::timeout(30)->retry(3, 2000)->get($url);
        if (!$res->successful()) {
            throw new RuntimeException("Sheet indirilemedi (HTTP {$res->status()}). Paylaşım 'bağlantıya sahip herkes görüntüleyebilir' olmalı.");
        }
        $body = $res->body();
        if (str_contains(substr($body, 0, 500), '<html')) {
            throw new RuntimeException('Sheet yerine HTML döndü — dosya herkese açık değil veya giriş gerekiyor.');
        }
        return $body;
    }

    /**
     * @param array{dry_run?: bool, assign?: bool, notify?: bool, since?: ?CarbonInterface, user_id?: ?int, replace?: bool,
     *              assume_contacted_before_notes?: bool, notes_started_at?: ?CarbonInterface} $opt
     *
     * replace: aktarımdan önce projedeki lead'ler silinir (sıfırdan aktarım). Teklifi olan lead'ler
     * silinmez (teklif lead ile birlikte silinirdi); Sheet'teki kayıtlar onlara telefondan eşlenir.
     * Müşteri kartları silinmez, yeni lead'ler mevcut müşterilere bağlanır.
     */
    public function import(string $csv, int $projectId, array $opt = []): array
    {
        $dryRun = (bool) ($opt['dry_run'] ?? false);
        $since = $opt['since'] ?? null;

        $parser = new SheetLeadParser();
        $parsed = $parser->parse($csv);
        // Önce Meta kayıtları, sonra elle eklenenler: elle eklenen kişi Meta'dan da geldiyse ona birleşir
        usort($parsed, fn($a, $b) => (int) !empty($a['manual']) <=> (int) !empty($b['manual']));
        $mapper = new SheetLeadMapper($this->classifier);
        // Varsayılan: not tutmanın başladığı an Sheet'ten otomatik bulunur. false ile kapatılır, tarih ile elle verilir.
        $assume = $opt['assume_contacted_before_notes'] ?? true;
        if ($assume) {
            $mapper->notesStartedAt = $opt['notes_started_at'] ?? $mapper->detectNotesStart($parsed);
        }

        $report = [
            'dry_run'           => $dryRun,
            'rows'              => $parser->dataRows,
            'unique_leads'      => count($parsed),
            'duplicate_rows'    => $parser->dataRows - count($parsed),
            'skipped_test_leads'=> $parser->skippedTestLeads,
            'manual_rows'       => count(array_filter($parsed, fn($p) => !empty($p['manual']))),
            'estimated_dates'   => count(array_filter($parsed, fn($p) => !empty($p['date_estimated']))),
            'processed'         => 0,
            'skipped_by_since'  => 0,
            'leads_created'     => 0,
            'leads_updated'     => 0,
            'leads_unchanged'   => 0,
            'notes_added'       => 0,
            'notes_skipped'     => 0,
            'customers_created' => 0,
            'customers_matched' => 0,
            'matched_by'        => ['external_id' => 0, 'phone' => 0, 'email' => 0],
            'reapplied'         => 0,
            'status_counts'     => [],
            'no_contact'        => [],
            'foreign_phones'    => 0,
            'errors'            => [],
            'unknown_texts'     => [],
            'unknown_ratio'     => 0,
            'replace'           => (bool) ($opt['replace'] ?? false),
            'deleted_leads'     => 0,
            'kept_with_offers'  => 0,
            'warnings'          => [],
            'new_lead_ids'      => [],
            'notes_started_at'  => null,
            'assumed_contacted' => 0,
            'columns'           => [
                'lead_id' => $parser->headers[$parser->leadIdColumn] ?? '',
                'notes'   => array_map(fn($c) => $parser->headers[$c] ?: "#{$c}", $parser->noteColumns),
                'answers' => array_map(fn($c) => $parser->headers[$c], $parser->answerColumns),
            ],
        ];

        if (!isset($parser->columns['outcome'])) {
            $report['warnings'][] = "'Priority' (arama sonucu) kolonu bulunamadı — arama sonuçları ve notlar aktarılmayacak.";
        }
        if (!isset($parser->columns['phone'])) {
            $report['warnings'][] = 'Telefon kolonu bulunamadı — mevcut kayıtlarla eşleşme yapılamaz.';
        }

        $finalStatus = []; // lead id → son durum (benzersiz lead başına dağılım)
        DB::beginTransaction();
        try {
            if ($report['replace']) {
                $withOffers = DB::table('offers')->where('project_id', $projectId)->whereNotNull('lead_id')->distinct()->pluck('lead_id');
                $report['kept_with_offers'] = $withOffers->count();
                $report['deleted_leads'] = DB::table('leads')
                    ->where('project_id', $projectId)
                    ->whereNotIn('id', $withOffers)
                    ->delete(); // aktiviteler ve durum geçmişi FK ile birlikte silinir
                \App\Models\AuditLog::create([
                    'user_id' => $opt['user_id'] ?? null, 'project_id' => $projectId, 'model' => 'Lead', 'model_id' => 0,
                    'action' => 'bulk_deleted', 'after' => ['count' => $report['deleted_leads'], 'reason' => 'Sheet sıfırdan aktarım'],
                    'created_at' => now(),
                ]);
            }

            $total = count($parsed);
            $progress = $opt['progress'] ?? null;
            foreach ($parsed as $idx => $p) {
                if ($progress && ($idx % 25 === 0)) $progress($idx, $total);
                $data = $mapper->map($p, $projectId, 'sheet');
                if (!empty($p['manual']) && $this->ingest->findExisting($data)[0]) {
                    // Zaten var olan kişiye birleşecek: tahmini tarih notu gereksiz
                    $data->notes = array_values(array_filter($data->notes, fn($n) => ($n['subject'] ?? '') !== 'Tahmini tarih'));
                }

                if ($since && $data->submittedAt && $data->submittedAt->lt($since)) {
                    $report['skipped_by_since']++;
                    continue;
                }
                if (!PhoneNormalizer::normalize($data->phone) && !$data->email) {
                    $report['no_contact'][] = ['lead_id' => $p['id'], 'name' => $data->fullName, 'rows' => $p['row_numbers']];
                }
                if (PhoneNormalizer::normalize($data->phone) && !PhoneNormalizer::isTurkish(PhoneNormalizer::normalize($data->phone))) {
                    $report['foreign_phones']++;
                }

                try {
                    DB::transaction(function () use ($data, $opt, &$report, &$finalStatus) {
                        $r = $this->ingest->ingest($data, $opt['user_id'] ?? null, (bool) ($opt['notify'] ?? false), (bool) ($opt['assign'] ?? false));
                        $report['processed']++;
                        $report["leads_{$r->action}"]++;
                        $report['notes_added'] += $r->notesAdded;
                        $report['notes_skipped'] += $r->notesSkipped;
                        if ($r->customerCreated) $report['customers_created']++;
                        if ($r->customerMatched) $report['customers_matched']++;
                        if (isset($report['matched_by'][$r->matchedBy])) $report['matched_by'][$r->matchedBy]++;
                        if ($r->reapplied) $report['reapplied']++;
                        if ($r->lead) $finalStatus[$r->lead->id] = $r->lead->status;
                        if ($r->action === 'created' && $r->lead) $report['new_lead_ids'][] = $r->lead->id;
                    });
                } catch (Throwable $e) {
                    $report['errors'][] = ['lead_id' => $p['id'], 'rows' => $p['row_numbers'], 'error' => $e->getMessage()];
                }
            }

            if ($progress) $progress($total, $total);
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        arsort($mapper->unknownTexts);
        $report['unknown_texts'] = array_slice($mapper->unknownTexts, 0, 100, true);
        $report['unknown_ratio'] = $mapper->textsTotal ? round($mapper->textsUnknown / $mapper->textsTotal, 4) : 0;
        $report['outcome_texts_total'] = $mapper->outcomeTotal;
        $report['outcome_texts_unknown'] = $mapper->outcomeUnknown;
        $report['outcome_unknown_ratio'] = $mapper->outcomeTotal ? round($mapper->outcomeUnknown / $mapper->outcomeTotal, 4) : 0;
        $report['texts_total'] = $mapper->textsTotal;
        $report['texts_unknown'] = $mapper->textsUnknown;
        $report['status_counts'] = array_count_values($finalStatus);
        $report['notes_started_at'] = $mapper->notesStartedAt?->toIso8601String();
        $report['assumed_contacted'] = $mapper->assumedContacted;
        ksort($report['status_counts']);

        return $report;
    }
}
