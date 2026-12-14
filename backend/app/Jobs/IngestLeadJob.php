<?php

namespace App\Jobs;

use App\Services\Crm\LeadData;
use App\Services\Crm\LeadIngestService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dış sistemden (API anahtarıyla) gelen lead'i kuyrukta işler.
 */
class IngestLeadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 300];

    public function __construct(public int $projectId, public array $payload) {}

    public function handle(LeadIngestService $service): void
    {
        $p = $this->payload;
        $data = new LeadData(
            projectId: $this->projectId,
            externalSource: $p['external_source'] ?? 'api',
            externalId: $p['external_id'] ?? null,
            fullName: $p['full_name'] ?? null,
            phone: $p['phone'] ?? null,
            email: $p['email'] ?? null,
            title: $p['title'] ?? null,
            sourceLabel: $p['source'] ?? null,
            platform: $p['platform'] ?? null,
            campaignId: $p['campaign_id'] ?? null,
            campaignName: $p['campaign_name'] ?? null,
            adsetId: $p['adset_id'] ?? null,
            adsetName: $p['adset_name'] ?? null,
            adId: $p['ad_id'] ?? null,
            adName: $p['ad_name'] ?? null,
            formId: $p['form_id'] ?? null,
            formName: $p['form_name'] ?? null,
            purpose: $p['purpose'] ?? null,
            contactPreference: $p['contact_preference'] ?? null,
            formAnswers: $p['form_answers'] ?? null,
            priority: $p['priority'] ?? null,
            submittedAt: isset($p['submitted_at']) ? Carbon::parse($p['submitted_at'])->utc() : now(),
            notes: isset($p['note']) && $p['note'] !== '' ? [['text' => $p['note'], 'subject' => 'Entegrasyon notu']] : [],
        );

        $result = DB::transaction(fn() => $service->ingest($data, null, true));

        Log::info('Lead ingest', [
            'project_id' => $this->projectId,
            'action'     => $result->action,
            'lead_id'    => $result->lead?->id,
            'matched_by' => $result->matchedBy,
        ]);
    }
}
