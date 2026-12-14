<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** Senkronla gelen ve kimseye atanmamış yeni lead'ler için tek özet bildirim */
class NewLeadsDigest extends Notification
{
    use Queueable;

    public function __construct(public int $projectId, public string $projectName, public int $count, public int $highIntent) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind'       => 'lead.digest',
            'project_id' => $this->projectId,
            'title'      => "{$this->count} yeni lead geldi · {$this->projectName}",
            'message'    => $this->highIntent ? "{$this->highIntent} tanesi High Intent" : 'Aranmayı bekliyor',
            'url'        => '/crm/today',
        ];
    }
}
