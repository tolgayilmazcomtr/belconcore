<?php

namespace App\Notifications;

use App\Models\Lead;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class LeadSlaBreached extends Notification
{
    use Queueable;

    public function __construct(public Lead $lead, public int $minutes) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $waited = $this->lead->submitted_at ? (int) $this->lead->submitted_at->diffInMinutes(now()) : $this->minutes;
        $w = $waited >= 120 ? floor($waited / 60) . ' saattir' : "{$waited} dakikadır";
        return [
            'kind'       => 'lead.sla',
            'lead_id'    => $this->lead->id,
            'project_id' => $this->lead->project_id,
            'title'      => '⏰ Aranmayı bekliyor: ' . ($this->lead->full_name ?: $this->lead->title),
            'message'    => "{$w} kimse aramadı" . ($this->lead->priority === 'high' ? ' (High Intent)' : ''),
            'priority'   => $this->lead->priority,
            'url'        => '/crm?lead=' . $this->lead->id,
        ];
    }
}
