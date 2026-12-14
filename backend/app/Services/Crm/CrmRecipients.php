<?php

namespace App\Services\Crm;

use App\Models\User;
use Illuminate\Support\Collection;

class CrmRecipients
{
    /** Projenin yöneticileri: Admin rolündekiler + projeye atanmış Project Manager'lar */
    public static function managers(int $projectId): Collection
    {
        return User::query()
            ->where(fn($q) => $q
                ->whereHas('roles', fn($r) => $r->where('name', 'Admin'))
                ->orWhere(fn($w) => $w->whereHas('roles', fn($r) => $r->where('name', 'Project Manager'))
                    ->whereHas('projects', fn($p) => $p->where('projects.id', $projectId))))
            ->get();
    }
}
