<?php

namespace App\Observers;

use App\Models\Lead;
use App\Models\LeadStatusHistory;

/**
 * Durum geçmişini tutar ve ilk temas zamanını işaretler.
 */
class LeadObserver
{
    public static ?string $pendingNote = null;

    public function created(Lead $lead): void
    {
        LeadStatusHistory::create([
            'lead_id'     => $lead->id,
            'from_status' => null,
            'to_status'   => $lead->status ?? 'new',
            'user_id'     => auth()->id(),
            'note'        => 'Kayıt oluşturuldu',
            'created_at'  => $lead->created_at ?? now(),
        ]);
    }

    public function updating(Lead $lead): void
    {
        if ($lead->isDirty('status')) {
            $from = $lead->getOriginal('status');
            if ($from === 'new' && $lead->status !== 'new' && !$lead->first_contact_at) {
                $lead->first_contact_at = now();
            }
        }
    }

    public function updated(Lead $lead): void
    {
        if ($lead->wasChanged('status')) {
            LeadStatusHistory::create([
                'lead_id'     => $lead->id,
                'from_status' => $lead->getOriginal('status'),
                'to_status'   => $lead->status,
                'user_id'     => auth()->id(),
                'note'        => self::$pendingNote,
                'created_at'  => now(),
            ]);
            self::$pendingNote = null;
        }
    }
}
