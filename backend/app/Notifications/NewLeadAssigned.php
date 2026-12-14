<?php

namespace App\Notifications;

use App\Models\Lead;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class NewLeadAssigned extends Notification
{
    use Queueable;

    public function __construct(public Lead $lead) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $high = $this->lead->priority === 'high';
        return [
            'kind'       => 'lead.assigned',
            'lead_id'    => $this->lead->id,
            'project_id' => $this->lead->project_id,
            'title'      => ($high ? '🔥 ' : '') . 'Yeni lead: ' . $this->lead->title,
            'message'    => trim(($this->lead->phone ?? '') . ' · ' . ($this->lead->source ?? ''), ' ·'),
            'priority'   => $this->lead->priority,
            'url'        => '/crm?lead=' . $this->lead->id,
        ];
    }
}
