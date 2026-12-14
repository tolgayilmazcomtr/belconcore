<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\Crm\Sheet\SheetImporter;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Google Sheet'teki Meta lead'lerini CORE'a aktarır (yol haritası Faz 2).
 *
 *   php artisan leads:import-sheet --project=1 --dry-run
 *   php artisan leads:import-sheet storage/app/leads.csv --project=1 --dry-run
 *   php artisan leads:import-sheet --project=1            (gerçek çalıştırma, onay ister)
 */
class ImportSheetLeads extends Command
{
    protected $signature = 'leads:import-sheet
        {path? : Yerel CSV dosyası. Verilmezse --sheet adresinden indirilir}
        {--project= : Hedef proje id (zorunlu)}
        {--sheet= : Google Sheet id veya URL (varsayılan: config crm.sheet_id)}
        {--gid=0 : Sekme gid}
        {--since= : Sadece bu tarihten (Y-m-d) sonra gelen lead\'ler}
        {--assign : Yeni lead\'lere lead kaynağı kuralıyla satışçı ata}
        {--notify : Atanan satışçıya bildirim gönder}
        {--replace : Önce projedeki lead\'leri sil (teklifi olanlar hariç), sonra sıfırdan aktar}
        {--notes-from= : Not tutulmaya başlanan tarih (Y-m-d). Verilmezse Sheet\'ten otomatik bulunur}
        {--no-assume-contacted : Not öncesi dönemdeki notsuz lead\'leri "Görüşüldü" sayma}
        {--dry-run : Hiçbir şey yazmadan rapor üret}
        {--force : Onay sormadan çalıştır}';

    protected $description = 'Google Sheet (Meta Lead Ads export) lead\'lerini mükerrersiz olarak CRM\'e aktarır';

    public function handle(SheetImporter $importer): int
    {
        $projectId = (int) $this->option('project');
        $project = Project::find($projectId);
        if (!$project) {
            $this->error('Geçerli bir --project id verin.');
            return self::FAILURE;
        }

        $path = $this->argument('path');
        if ($path) {
            if (!is_file($path)) { $this->error("Dosya bulunamadı: {$path}"); return self::FAILURE; }
            $csv = file_get_contents($path);
        } else {
            $sheet = $this->option('sheet') ?: config('crm.sheet_id');
            if (!$sheet) { $this->error('CSV yolu veya --sheet verin.'); return self::FAILURE; }
            $this->info('Sheet indiriliyor…');
            $csv = $importer->download($sheet, (string) $this->option('gid'));
        }

        $dry = (bool) $this->option('dry-run');
        if (!$dry && !$this->option('force') && !$this->confirm("\"{$project->name}\" projesine GERÇEK aktarım yapılacak. Devam edilsin mi?")) {
            return self::FAILURE;
        }

        $report = $importer->import($csv, $projectId, [
            'dry_run' => $dry,
            'assign'  => (bool) $this->option('assign'),
            'notify'  => (bool) $this->option('notify'),
            'replace' => (bool) $this->option('replace'),
            'assume_contacted_before_notes' => !$this->option('no-assume-contacted'),
            'notes_started_at' => $this->option('notes-from') ? Carbon::parse($this->option('notes-from'))->startOfDay()->utc() : null,
            'user_id' => null,
            'since'   => $this->option('since') ? Carbon::parse($this->option('since'))->startOfDay() : null,
        ]);

        $this->printReport($report);

        $file = 'imports/sheet-import-' . now()->format('Ymd-His') . ($dry ? '-dry' : '') . '.json';
        Storage::disk('local')->put($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->line('Ayrıntılı rapor: ' . Storage::disk('local')->path($file));

        return $report['errors'] ? self::FAILURE : self::SUCCESS;
    }

    private function printReport(array $r): void
    {
        $this->newLine();
        $this->info($r['dry_run'] ? '── DENEME ÇALIŞTIRMASI (hiçbir şey kaydedilmedi) ──' : '── AKTARIM TAMAMLANDI ──');
        $this->table(['Ölçüm', 'Değer'], [
            ['Silinen mevcut lead (sıfırdan aktarım)', $r['deleted_leads'] . ($r['kept_with_offers'] ? " (teklifli {$r['kept_with_offers']} korundu)" : '')],
            ['Not tutmanın başladığı an', $r['notes_started_at'] ?? '—'],
            ['Bu tarihten önce notsuz → Görüşüldü', $r['assumed_contacted']],
            ['Sheet satırı', $r['rows']],
            ['Elle eklenmiş (başvuru no\'suz) kayıt / tahmini tarih', $r['manual_rows'] . ' / ' . $r['estimated_dates']],
            ['Atlanan Meta test lead\'i', $r['skipped_test_leads']],
            ['Benzersiz lead', $r['unique_leads']],
            ['Birleştirilen mükerrer satır', $r['duplicate_rows']],
            ['Yeni lead', $r['leads_created']],
            ['Mevcut lead (güncellendi)', $r['leads_updated']],
            ['Mevcut lead (değişiklik yok)', $r['leads_unchanged']],
            ['Eklenen not', $r['notes_added']],
            ['Zaten var olduğu için atlanan not', $r['notes_skipped']],
            ['Yeni müşteri', $r['customers_created']],
            ['Eşleşen müşteri', $r['customers_matched']],
            ['Eşleşme: başvuru no / telefon / e-posta', implode(' / ', $r['matched_by'])],
            ['Tekrar başvuru', $r['reapplied']],
            ['Yurt dışı telefon', $r['foreign_phones']],
            ['Telefonu ve e-postası olmayan', count($r['no_contact'])],
            ['Tanınmayan arama sonucu (Priority)', round($r['outcome_unknown_ratio'] * 100, 1) . '%  (' . $r['outcome_texts_unknown'] . '/' . $r['outcome_texts_total'] . ')'],
            ['Tanınmayan metin (tümü, notlar dahil)', round($r['unknown_ratio'] * 100, 1) . '%  (' . $r['texts_unknown'] . '/' . $r['texts_total'] . ')'],
            ['Hata', count($r['errors'])],
        ]);

        foreach ($r['warnings'] as $w) $this->warn('UYARI: ' . $w);
        $this->line('Durum dağılımı: ' . collect($r['status_counts'])->map(fn($v, $k) => "{$k}={$v}")->implode(', '));

        if ($r['unknown_texts']) {
            $this->line('En sık tanınmayan metinler (ilk 15):');
            foreach (array_slice($r['unknown_texts'], 0, 15, true) as $t => $n) $this->line("  {$n}× {$t}");
        }
        foreach (array_slice($r['errors'], 0, 10) as $e) {
            $this->error("  {$e['lead_id']} (satır " . implode(',', $e['rows']) . "): {$e['error']}");
        }
    }
}
