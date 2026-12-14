<?php

namespace App\Services\Crm;

use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Setting;

/**
 * Yeni lead'e satışçı atar. Kural lead_sources tablosundan okunur:
 *  - fixed: default_assignee_id
 *  - round_robin: assignee_pool içinde sırayla (sayaç settings'te)
 *  - none: atama yapılmaz
 */
class AssignmentService
{
    public function resolveSource(int $projectId, string $type, ?string $externalId = null): ?LeadSource
    {
        $q = LeadSource::withoutGlobalScopes()
            ->where('project_id', $projectId)
            ->where('type', $type)
            ->where('is_active', true);

        if ($externalId) {
            $exact = (clone $q)->where('external_id', $externalId)->first();
            if ($exact) return $exact;
        }
        return $q->orderBy('id')->first();
    }

    public function pickAssignee(?LeadSource $source): ?int
    {
        if (!$source) return null;

        if ($source->assignment_strategy === 'fixed') {
            return $source->default_assignee_id;
        }

        if ($source->assignment_strategy === 'round_robin') {
            $pool = array_values(array_filter($source->assignee_pool ?? []));
            if (!$pool) return $source->default_assignee_id;
            $key = "crm.round_robin.{$source->id}";
            $pointer = (int) Setting::get($key, 0, $source->project_id);
            $userId = (int) $pool[$pointer % count($pool)];
            Setting::put($key, $pointer + 1, $source->project_id);
            return $userId;
        }

        return null;
    }

    /**
     * Lead kaynağı kuralı yoksa: projeye atanmış tek bir "Sales" kullanıcısı varsa ona atanır.
     * İkinci satışçı eklendiğinde bu varsayılan devre dışı kalır (lead_sources ile kural kurulmalı).
     */
    public function soleSalesUser(int $projectId): ?int
    {
        $ids = \App\Models\User::query()
            ->whereHas('projects', fn($q) => $q->where('projects.id', $projectId))
            ->whereHas('roles', fn($q) => $q->where('name', 'Sales'))
            ->limit(2)
            ->pluck('id');
        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    public function assign(Lead $lead, ?LeadSource $source): ?int
    {
        if ($lead->assigned_to) return $lead->assigned_to;
        $userId = $source && $source->assignment_strategy !== 'none'
            ? $this->pickAssignee($source)
            : $this->soleSalesUser((int) $lead->project_id);
        if ($userId) {
            $lead->assigned_to = $userId;
        }
        return $userId;
    }
}
