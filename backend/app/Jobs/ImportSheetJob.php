<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Services\Crm\Sheet\SheetImporter;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Sheet aktarımını HTTP yanıtı gönderildikten sonra aynı süreçte çalıştırır (dispatchAfterResponse).
 * Uzun aktarımlar proxy zaman aşımına (504 / CORS hatası) takılmaz; durum settings tablosundan izlenir.
 * Kuyruk kullanılmaz: worker'a bağımlı değildir ve retry_after nedeniyle iş iki kez çalışmaz.
 */
class ImportSheetJob
{
    use Dispatchable, Queueable;

    public function __construct(
        public string $jobId,
        public int $projectId,
        public array $options, // source, csv_path, sheet, dry_run, assign, replace, assume, notes_started_at, user_id
    ) {}

    public static function statusKey(string $id): string
    {
        return "crm.import_job.{$id}";
    }

    public static function progressKey(string $id): string
    {
        return "crm.import_job.{$id}.progress";
    }

    public static function setStatus(string $id, array $data): void
    {
        $current = Setting::get(self::statusKey($id), []) ?: [];
        Setting::put(self::statusKey($id), array_merge($current, $data, ['updated_at' => now()->toIso8601String()]));
    }

    public function handle(SheetImporter $importer): void
    {
        // Aynı iş iki kez çalışmasın (yalnızca 'queued' durumundan başlar)
        $claimed = \Illuminate\Support\Facades\DB::transaction(function () {
            $row = Setting::where('key', self::statusKey($this->jobId))->whereNull('project_id')->whereNull('user_id')->lockForUpdate()->first();
            if (!$row || (($row->value['v']['status'] ?? null) !== 'queued')) return false;
            self::setStatus($this->jobId, ['status' => 'running', 'started_at' => now()->toIso8601String()]);
            return true;
        });
        if (!$claimed) return;

        @set_time_limit(1800);
        @ignore_user_abort(true);
        $o = $this->options;

        try {
            if ($o['source'] === 'csv') {
                $csv = Storage::disk('local')->get($o['csv_path']);
            } else {
                self::setStatus($this->jobId, ['phase' => 'Sheet indiriliyor']);
                $csv = $importer->download($o['sheet'] ?: config('crm.sheet_id'), (string) config('crm.sheet_gid', '0'));
            }

            $lastWrite = 0;
            $report = $importer->import($csv, $this->projectId, [
                'dry_run'  => $o['dry_run'],
                'assign'   => $o['assign'],
                'replace'  => $o['replace'],
                'user_id'  => $o['user_id'],
                'assume_contacted_before_notes' => $o['assume'],
                'notes_started_at' => $o['notes_started_at'] ? Carbon::parse($o['notes_started_at']) : null,
                // İlerleme aktarım transaction'ının dışında (cache) tutulur; deneme çalıştırmasında geri alınmaz
                'progress' => function (int $done, int $total) use (&$lastWrite) {
                    if ($done === $total || $done - $lastWrite >= 50) {
                        $lastWrite = $done;
                        \Illuminate\Support\Facades\Cache::put(self::progressKey($this->jobId), ['processed' => $done, 'total' => $total], 7200);
                    }
                },
            ]);

            // Kayıtlı Sheet ile gerçek aktarım yapılan proje otomatik senkronun hedefi olur
            if (!$o['dry_run'] && $o['source'] === 'sheet' && empty($o['sheet'])) {
                Setting::put('crm.sheet_project_id', $this->projectId);
                Setting::put('crm.sheet_last_hash', null);
            }

            unset($report['new_lead_ids']);
            $report['no_contact'] = array_slice($report['no_contact'], 0, 50);
            $report['errors'] = array_slice($report['errors'], 0, 50);
            $report['unknown_texts'] = array_slice($report['unknown_texts'], 0, 30, true);

            $p = \Illuminate\Support\Facades\Cache::get(self::progressKey($this->jobId), []);
            self::setStatus($this->jobId, ['status' => 'done', 'finished_at' => now()->toIso8601String(), 'report' => $report] + $p);
        } catch (Throwable $e) {
            report($e);
            self::setStatus($this->jobId, ['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()->toIso8601String()]);
        } finally {
            if (!empty($o['csv_path'])) Storage::disk('local')->delete($o['csv_path']);
        }
    }
}
