<?php

namespace App\Services\Crm;

use App\Models\Activity;
use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Models\Offer;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lead'i başka projeye aktarır (ör. Zenith kampanyasından gelip başka projeyle ilgilenen müşteri).
 *
 *  - Hedef projede aynı kişi (başvuru no / telefon / e-posta) varsa yeni lead açılmaz:
 *    aktiviteler ve durum geçmişi mevcut lead'e taşınır, kaynak lead silinir.
 *  - Yoksa lead hedef projeye taşınır; müşteri hedef projede eşlenir/oluşturulur.
 *  - Kampanya bilgileri (Zenith reklamı vb.) korunur; transferred_from_project_id ile kaynak proje izlenir.
 *  - Teklifi olan lead aktarılmaz (teklif kaynak projenin dairesine bağlıdır).
 */
class LeadTransferService
{
    public function __construct(
        private CustomerMatcher $customers,
        private LeadIngestService $ingest,
    ) {}

    /** @return array{lead: Lead, merged: bool} */
    public function transfer(Lead $lead, Project $target, User $by, ?string $note = null): array
    {
        if ($lead->project_id === $target->id) {
            throw ValidationException::withMessages(['project_id' => 'Lead zaten bu projede.']);
        }
        if (Offer::withoutGlobalScopes()->where('lead_id', $lead->id)->exists()) {
            throw ValidationException::withMessages(['project_id' => 'Teklifi olan lead aktarılamaz. Önce teklifi iptal edin veya hedef projede yeni teklif oluşturun.']);
        }

        $source = Project::find($lead->project_id);
        $sourceName = $source?->name ?? "#{$lead->project_id}";
        $text = "{$sourceName} projesinden {$target->name} projesine aktarıldı." . ($note ? " Not: {$note}" : '');

        return DB::transaction(function () use ($lead, $target, $by, $text, $sourceName) {
            $customer = $lead->customer_id ? \App\Models\Customer::withoutGlobalScopes()->find($lead->customer_id) : null;
            $name = $lead->full_name ?: $customer?->displayName() ?: $lead->title;
            $phone = $lead->phone ?: $customer?->phone;
            $email = $lead->email ?: $customer?->email;

            // Hedef projede aynı kişi var mı?
            $probe = new LeadData(
                projectId: $target->id,
                externalSource: $lead->external_source ?? 'manual',
                externalId: $lead->external_id,
                fullName: $name, phone: $phone, email: $email,
            );
            [$existing] = $this->ingest->findExisting($probe);
            if ($existing && $existing->id === $lead->id) $existing = null;

            if ($existing) {
                Activity::withoutGlobalScopes()->where('lead_id', $lead->id)
                    ->update(['lead_id' => $existing->id, 'project_id' => $target->id]);
                LeadStatusHistory::where('lead_id', $lead->id)->update(['lead_id' => $existing->id]);

                foreach (['platform', 'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name',
                          'form_id', 'form_name', 'purpose', 'contact_preference', 'form_answers', 'last_outcome'] as $f) {
                    if (($existing->{$f} === null || $existing->{$f} === '') && $lead->{$f}) $existing->{$f} = $lead->{$f};
                }
                if ($lead->priority === 'high') $existing->priority = 'high';
                $existing->contact_attempts = (int) $existing->contact_attempts + (int) $lead->contact_attempts;
                $existing->save();

                $this->log($existing, $by, $text . " Hedef projede kayıt bulunduğu için birleştirildi (#{$lead->id}).");
                $lead->delete();

                return ['lead' => $existing->fresh(), 'merged' => true];
            }

            [$targetCustomer] = $this->customers->findOrCreate($target->id, $name, $phone, $email, 'transfer:' . $sourceName);

            $canKeepAssignee = $lead->assigned_to && (
                User::find($lead->assigned_to)?->hasRole('Admin')
                || DB::table('project_user')->where('project_id', $target->id)->where('user_id', $lead->assigned_to)->exists()
            );

            $lead->forceFill([
                'project_id'                  => $target->id,
                'customer_id'                 => $targetCustomer->id,
                'unit_id'                     => null,
                'assigned_to'                 => $canKeepAssignee ? $lead->assigned_to : null,
                'transferred_from_project_id' => $lead->transferred_from_project_id ?? $lead->project_id,
                'transferred_at'              => now(),
                'full_name'                   => $name,
                'phone'                       => $phone,
                'email'                       => $email,
            ])->save();

            Activity::withoutGlobalScopes()->where('lead_id', $lead->id)->update(['project_id' => $target->id]);
            $this->log($lead, $by, $text);

            return ['lead' => $lead->fresh(), 'merged' => false];
        });
    }

    private function log(Lead $lead, User $by, string $text): void
    {
        Activity::create([
            'project_id'   => $lead->project_id,
            'lead_id'      => $lead->id,
            'user_id'      => $by->id,
            'type'         => 'system',
            'subject'      => 'Proje aktarımı',
            'notes'        => $text,
            'occurred_at'  => now(),
            'is_completed' => true,
            'source'       => 'system',
        ]);
    }
}
