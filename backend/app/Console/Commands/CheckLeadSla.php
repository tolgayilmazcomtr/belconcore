<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\LeadSlaBreached;
use App\Services\Crm\CrmRecipients;
use Illuminate\Console\Command;

/**
 * Yeni gelip belirlenen sürede aranmayan lead'ler için uyarı (yol haritası 5.5).
 * Mesai saatlerinde (09:00–20:00, Türkiye) çalışır; her lead için bir kez uyarır.
 * Yalnızca son 48 saatte gelen lead'lere bakılır (geçmiş aktarım bildirim yağmuruna dönmesin).
 */
class CheckLeadSla extends Command
{
    protected $signature = 'crm:sla-check {--ignore-hours : Mesai saati kontrolünü atla}';

    protected $description = 'Süresi içinde aranmayan yeni lead\'ler için yöneticilere bildirim gönderir';

    public function handle(): int
    {
        $local = now('Europe/Istanbul');
        if (!$this->option('ignore-hours') && ($local->hour < 9 || $local->hour >= 20)) {
            $this->line('Mesai dışı, kontrol yapılmadı.');
            return self::SUCCESS;
        }

        $sent = 0;
        foreach (Project::all(['id', 'name']) as $project) {
            if (!Setting::get('crm.sla_enabled', true, $project->id)) continue;
            $minutes = (int) Setting::get('crm.first_contact_sla_minutes', 30, $project->id);

            $leads = Lead::withoutGlobalScopes()
                ->where('project_id', $project->id)
                ->where('status', 'new')
                ->where('contact_attempts', 0)
                ->whereNull('sla_alerted_at')
                ->where('submitted_at', '<=', now()->subMinutes($minutes))
                ->where('submitted_at', '>=', now()->subHours(48))
                ->get();
            if ($leads->isEmpty()) continue;

            $managers = CrmRecipients::managers($project->id);
            foreach ($leads as $lead) {
                $to = $managers->keyBy('id');
                if ($lead->assigned_to && ($u = User::find($lead->assigned_to))) $to[$u->id] = $u;
                foreach ($to as $user) $user->notify(new LeadSlaBreached($lead, $minutes));
                $lead->forceFill(['sla_alerted_at' => now()])->saveQuietly();
                $sent++;
            }
        }

        $this->info("{$sent} lead için uyarı gönderildi.");
        return self::SUCCESS;
    }
}
