<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\Crm\Sheet\SheetImporter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Google Sheet → CRM periyodik senkron (yol haritası Faz 3). Scheduler her 10 dakikada çalıştırır.
 *
 * Hedef proje: arayüzden "Kayıtlı Google Sheet" ile gerçek aktarım yapılan proje (settings: crm.sheet_project_id)
 * veya CRM_SHEET_PROJECT_ID ortam değişkeni. Sheet içeriği değişmediyse hiçbir şey yapılmaz.
 * Silme yapmaz; yalnızca yeni lead'leri ve yeni notları ekler (mükerrersiz).
 */
class SyncSheetLeads extends Command
{
    protected $signature = 'leads:sync-sheet {--force : İçerik değişmemiş olsa da çalıştır}';

    protected $description = 'Google Sheet\'teki yeni lead\'leri ve notları CRM\'e otomatik aktarır';

    public function handle(SheetImporter $importer): int
    {
        $sheetId = config('crm.sheet_id');
        $projectId = Setting::get('crm.sheet_project_id') ?? config('crm.sheet_project_id');

        if (!$sheetId || !$projectId) {
            $this->line('Sheet senkronu kapalı (CRM_SHEET_ID veya hedef proje tanımlı değil).');
            return self::SUCCESS;
        }

        $started = now();
        try {
            $csv = $importer->download($sheetId, (string) config('crm.sheet_gid', '0'));
            $hash = hash('sha256', $csv);
            if (!$this->option('force') && $hash === Setting::get('crm.sheet_last_hash')) {
                Setting::put('crm.sheet_last_check', $started->toIso8601String());
                $this->line('Değişiklik yok.');
                return self::SUCCESS;
            }

            $r = $importer->import($csv, (int) $projectId, ['assign' => true, 'notify' => true]);

            if ($r['warnings']) {
                // Yapı bozuksa (ör. Priority/telefon kolonu kayıp) hash kaydedilmez, bir sonraki turda tekrar denenir
                throw new \RuntimeException(implode(' ', $r['warnings']));
            }

            Setting::put('crm.sheet_last_hash', $hash);
            Setting::put('crm.sheet_last_check', $started->toIso8601String());
            Setting::put('crm.sheet_last_sync', [
                'at'            => $started->toIso8601String(),
                'project_id'    => (int) $projectId,
                'leads_created' => $r['leads_created'],
                'leads_updated' => $r['leads_updated'],
                'notes_added'   => $r['notes_added'],
                'skipped_test_leads' => $r['skipped_test_leads'],
                'errors'        => count($r['errors']),
                'ok'            => true,
            ]);
            $this->info("Yeni lead: {$r['leads_created']}, güncellenen: {$r['leads_updated']}, eklenen not: {$r['notes_added']}");
            return self::SUCCESS;
        } catch (Throwable $e) {
            Setting::put('crm.sheet_last_check', $started->toIso8601String());
            Setting::put('crm.sheet_last_sync', [
                'at' => $started->toIso8601String(), 'project_id' => (int) $projectId, 'ok' => false, 'error' => $e->getMessage(),
            ]);
            report($e);
            $this->error('Senkron hatası: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
