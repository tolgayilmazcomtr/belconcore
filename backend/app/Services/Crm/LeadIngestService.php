<?php

namespace App\Services\Crm;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\NewLeadAssigned;
use App\Support\TextNormalizer;
use Illuminate\Support\Collection;

/**
 * Dış kaynaktan gelen lead'i CORE'a mükerrer oluşturmadan alır (yol haritası 3.4 + 4.1).
 *
 * Eşleme sırası (proje içinde):
 *   1. external_source + external_id
 *   2. normalize telefon (lead.phone_normalized veya bağlı müşterinin telefonu)
 *   3. e-posta
 * Eşleşme varsa lead yeniden oluşturulmaz: sadece boş alanlar doldurulur, daha önce eklenmemiş notlar eklenir.
 * CORE'da ilerletilmiş durum asla geri alınmaz (yalnızca 'new' durumundaki lead güncellenir).
 */
class LeadIngestService
{
    public function __construct(
        private CustomerMatcher $customers,
        private AssignmentService $assignment,
    ) {}

    /**
     * @param bool $notify  Yeni lead atandığında bildirim gönderilsin mi (toplu geçmiş aktarımında false)
     * @param bool $assign  Yeni lead'e lead kaynağı kuralıyla satışçı atansın mı
     */
    public function ingest(LeadData $d, ?int $userId = null, bool $notify = true, bool $assign = true): IngestResult
    {
        [$lead, $matchedBy] = $this->findExisting($d);

        if ($lead) {
            return $this->mergeInto($lead, $d, $matchedBy, $userId);
        }

        return $this->create($d, $userId, $notify, $assign);
    }

    /** @return array{0: ?Lead, 1: string} */
    public function findExisting(LeadData $d): array
    {
        // Bu projeden başka projeye aktarılmış lead'ler de aranır: Sheet senkronu aynı kişiyi
        // tekrar kaynak projeye yeni lead olarak eklemesin, notlar aktarılan lead'e düşsün.
        $base = fn() => Lead::withoutGlobalScopes()->where(fn($q) => $q
            ->where('project_id', $d->projectId)
            ->orWhere('transferred_from_project_id', $d->projectId));

        if ($d->externalId) {
            $l = $base()->where('external_source', $d->externalSource)->where('external_id', $d->externalId)->first();
            if ($l) return [$l, 'external_id'];
        }

        $phone = PhoneNormalizer::normalize($d->phone);
        if ($phone) {
            $customerIds = Customer::withoutGlobalScopes()->where('project_id', $d->projectId)
                ->where('phone_normalized', $phone)->pluck('id');
            $candidates = $base()->where(function ($q) use ($phone, $customerIds) {
                $q->where('phone_normalized', $phone);
                if ($customerIds->isNotEmpty()) $q->orWhereIn('customer_id', $customerIds);
            })->get();
            if ($l = $this->pickBest($candidates)) return [$l, 'phone'];
        }

        $email = $this->customers->cleanEmail($d->email);
        if ($email) {
            $customerIds = Customer::withoutGlobalScopes()->where('project_id', $d->projectId)
                ->whereRaw('LOWER(email) = ?', [$email])->pluck('id');
            $candidates = $base()->where(function ($q) use ($email, $customerIds) {
                $q->where('email', $email);
                if ($customerIds->isNotEmpty()) $q->orWhereIn('customer_id', $customerIds);
            })->get();
            if ($l = $this->pickBest($candidates)) return [$l, 'email'];
        }

        return [null, 'none'];
    }

    /** Birden fazla aday varsa: en yeni açık lead, yoksa en yeni lead */
    private function pickBest(Collection $candidates): ?Lead
    {
        if ($candidates->isEmpty()) return null;
        $sorted = $candidates->sortByDesc(fn(Lead $l) => [$l->created_at?->timestamp ?? 0, $l->id]);
        return $sorted->first(fn(Lead $l) => !$l->isClosed()) ?? $sorted->first();
    }

    private function create(LeadData $d, ?int $userId, bool $notify, bool $assign = true): IngestResult
    {
        [$customer, $customerCreated] = $this->customers->findOrCreate(
            $d->projectId, $d->fullName, $d->phone, $d->email, $d->sourceLabel ?? $d->externalSource
        );

        $lead = new Lead([
            'project_id'         => $d->projectId,
            'customer_id'        => $customer->id,
            'title'              => $d->title ?: ($d->fullName ?: ($d->phone ?: 'İsimsiz lead')),
            'source'             => $d->sourceLabel ?? $this->defaultSourceLabel($d),
            'status'             => $d->status && in_array($d->status, Lead::STATUSES, true) ? $d->status : 'new',
            'full_name'          => $d->fullName,
            'phone'              => $d->phone ? trim(preg_replace('/^p:/i', '', $d->phone)) : null,
            'email'              => $this->customers->cleanEmail($d->email),
            'external_source'    => $d->externalSource,
            'external_id'        => $d->externalId,
            'platform'           => $d->platform,
            'campaign_id'        => $d->campaignId,
            'campaign_name'      => $d->campaignName,
            'adset_id'           => $d->adsetId,
            'adset_name'         => $d->adsetName,
            'ad_id'              => $d->adId,
            'ad_name'            => $d->adName,
            'form_id'            => $d->formId,
            'form_name'          => $d->formName,
            'purpose'            => $d->purpose,
            'contact_preference' => $d->contactPreference,
            'form_answers'       => $d->formAnswers,
            'priority'           => $d->priority ?: 'normal',
            'last_outcome'       => $d->lastOutcome,
            'lost_reason'        => $d->lostReason,
            'contact_attempts'   => $d->contactAttempts,
            'submitted_at'       => $d->submittedAt ?? now(),
            'tags'               => $d->tags ?: null,
        ]);

        if ($lead->status !== 'new') {
            $lead->first_contact_at = $d->submittedAt ?? now();
            $lead->last_contact_at = $this->lastNoteTime($d) ?? $lead->first_contact_at;
        }

        if ($d->submittedAt) {
            $lead->created_at = $d->submittedAt;
        }

        if ($assign) {
            $source = $this->assignment->resolveSource($d->projectId, $this->sourceType($d), $d->formId);
            $this->assignment->assign($lead, $source);
        }
        $lead->save();

        [$added, $skipped] = $this->addNotes($lead, $d->notes, $userId, $this->noteSource($d));

        if ($notify && $lead->assigned_to) {
            User::find($lead->assigned_to)?->notify(new NewLeadAssigned($lead));
        }

        return new IngestResult('created', $lead, $added, $skipped, $customerCreated, !$customerCreated, 'none');
    }

    private function mergeInto(Lead $lead, LeadData $d, string $matchedBy, ?int $userId): IngestResult
    {
        $result = new IngestResult('unchanged', $lead, matchedBy: $matchedBy);

        // Aynı kaynaktan farklı bir başvuru id'si → tekrar başvuru (yeni lead açılmaz, zaman çizelgesine not düşülür)
        $reapplyNote = null;
        if ($d->externalId && $lead->external_id && $lead->external_source === $d->externalSource && $lead->external_id !== $d->externalId) {
            $result->reapplied = true;
            $when = $d->submittedAt?->timezone(config('app.timezone'))->format('d.m.Y H:i') ?? '';
            $reapplyNote = [
                'text'        => "Formu tekrar doldurdu ({$when}) — başvuru no: {$d->externalId}",
                'occurred_at' => $d->submittedAt,
                'type'        => 'system',
                'subject'     => 'Tekrar başvuru',
            ];
        }

        // ── Boş alanları doldur ──
        $fill = [
            'full_name'          => $d->fullName,
            'phone'              => $d->phone ? trim(preg_replace('/^p:/i', '', $d->phone)) : null,
            'email'              => $this->customers->cleanEmail($d->email),
            'platform'           => $d->platform,
            'campaign_id'        => $d->campaignId,
            'campaign_name'      => $d->campaignName,
            'adset_id'           => $d->adsetId,
            'adset_name'         => $d->adsetName,
            'ad_id'              => $d->adId,
            'ad_name'            => $d->adName,
            'form_id'            => $d->formId,
            'form_name'          => $d->formName,
            'purpose'            => $d->purpose,
            'contact_preference' => $d->contactPreference,
            'form_answers'       => $d->formAnswers,
            'submitted_at'       => $d->submittedAt,
            'last_outcome'       => $d->lastOutcome,
            'lost_reason'        => $d->lostReason,
        ];
        foreach ($fill as $field => $value) {
            if ($value !== null && $value !== '' && ($lead->{$field} === null || $lead->{$field} === '')) {
                $lead->{$field} = $value;
            }
        }

        if (!$lead->external_id && $d->externalId) {
            $lead->external_source = $d->externalSource;
            $lead->external_id = $d->externalId;
        }

        if ($d->tags) {
            $merged = array_values(array_unique(array_merge($lead->tags ?? [], $d->tags)));
            if ($merged !== ($lead->tags ?? [])) $lead->tags = $merged;
        }

        if ($d->priority === 'high' && $lead->priority !== 'high') {
            $lead->priority = 'high';
        }

        if ((int) $lead->contact_attempts === 0 && $d->contactAttempts > 0) {
            $lead->contact_attempts = $d->contactAttempts;
        }

        // Durum: sadece CORE'da hâlâ 'new' ise ilerlet; asla geri alma
        if ($lead->status === 'new' && $d->status && $d->status !== 'new' && in_array($d->status, Lead::STATUSES, true)) {
            $lead->status = $d->status;
            if (!$lead->first_contact_at) $lead->first_contact_at = $d->submittedAt ?? now();
            if (!$lead->last_contact_at) $lead->last_contact_at = $this->lastNoteTime($d) ?? $lead->first_contact_at;
        }

        // Müşteri bağla / boş alanlarını doldur
        if ($lead->customer_id) {
            $customer = Customer::withoutGlobalScopes()->find($lead->customer_id);
            if ($customer) {
                $this->customers->fillBlanks($customer, $d->fullName, $d->phone, $d->email);
                $result->customerMatched = true;
            }
        } else {
            [$customer, $created] = $this->customers->findOrCreate($d->projectId, $d->fullName, $d->phone, $d->email, $d->sourceLabel ?? $d->externalSource);
            $lead->customer_id = $customer->id;
            $result->customerCreated = $created;
            $result->customerMatched = !$created;
        }

        $dirty = $lead->isDirty();
        if ($dirty) $lead->save();

        $notes = $d->notes;
        if ($reapplyNote) array_unshift($notes, $reapplyNote);
        [$added, $skipped] = $this->addNotes($lead, $notes, $userId, $this->noteSource($d));

        $result->notesAdded = $added;
        $result->notesSkipped = $skipped;
        $result->action = ($dirty || $added > 0) ? 'updated' : 'unchanged';
        return $result;
    }

    /**
     * Notları ekler; lead'in mevcut aktivitelerinde (normalize metin olarak) geçen notlar atlanır.
     * @return array{0: int, 1: int} [eklenen, atlanan]
     */
    public function addNotes(Lead $lead, array $notes, ?int $userId, ?string $source): array
    {
        if (!$notes) return [0, 0];

        $existing = Activity::withoutGlobalScopes()->where('lead_id', $lead->id)->get(['subject', 'notes'])
            ->map(fn($a) => TextNormalizer::forCompare(trim(($a->notes ?? '') !== '' ? $a->notes : $a->subject)))
            ->filter()
            ->values()
            ->all();

        $added = 0;
        $skipped = 0;
        foreach ($notes as $i => $note) {
            $text = trim((string) ($note['text'] ?? ''));
            $norm = TextNormalizer::forCompare($text);
            if ($norm === '') continue;

            if ($this->alreadyHas($existing, $norm)) {
                $skipped++;
                continue;
            }

            Activity::create([
                'project_id'   => $lead->project_id,
                'lead_id'      => $lead->id,
                'user_id'      => $userId,
                'type'         => $note['type'] ?? 'note',
                'subject'      => $note['subject'] ?? 'Not',
                'notes'        => $text,
                'outcome'      => $note['outcome'] ?? null,
                'channel'      => ($note['type'] ?? null) === 'call' ? 'phone' : null,
                'occurred_at'  => $note['occurred_at'] ?? null,
                'is_completed' => true,
                'source'       => $source,
            ]);
            $existing[] = $norm;
            $added++;
        }

        return [$added, $skipped];
    }

    /**
     * Not daha önce eklenmiş mi? Birebir eşleşme veya mevcut (birleşik) bir notun içinde geçme.
     * Kısa notlarda ("cvp yok") substring kontrolü yanlış pozitif üretmesin diye sadece birebir eşleşme aranır.
     */
    private function alreadyHas(array $existing, string $norm): bool
    {
        foreach ($existing as $e) {
            if ($e === $norm) return true;
            if (mb_strlen($norm) >= 15 && str_contains($e, $norm)) return true;
        }
        return false;
    }

    private function lastNoteTime(LeadData $d)
    {
        $times = array_filter(array_map(fn($n) => $n['occurred_at'] ?? null, $d->notes));
        if (!$times) return null;
        usort($times, fn($a, $b) => $a <=> $b);
        return end($times);
    }

    private function sourceType(LeadData $d): string
    {
        return match ($d->externalSource) {
            'meta'  => 'meta_form',
            'sheet' => 'sheet',
            default => 'api',
        };
    }

    private function noteSource(LeadData $d): ?string
    {
        return in_array($d->externalSource, ['sheet', 'basak', 'meta', 'api'], true) ? $d->externalSource : null;
    }

    private function defaultSourceLabel(LeadData $d): string
    {
        $platform = match ($d->platform) {
            'ig'    => 'Instagram',
            'fb'    => 'Facebook',
            default => null,
        };
        return match ($d->externalSource) {
            'sheet', 'meta' => 'Meta Reklam' . ($platform ? " ({$platform})" : ''),
            'api'           => 'Entegrasyon',
            default         => 'Manuel',
        };
    }
}
