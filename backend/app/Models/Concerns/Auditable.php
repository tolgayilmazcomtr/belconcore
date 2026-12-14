<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelde yapılan oluşturma / güncelleme / silme işlemlerini audit_logs tablosuna yazar.
 * Sadece değişen alanlar saklanır. $auditExclude ile alan hariç tutulabilir.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn(Model $m) => static::writeAudit($m, 'created', null, $m->getAttributes()));

        static::updated(function (Model $m) {
            $changes = collect($m->getChanges())->except(array_merge(['updated_at'], $m->auditExclude ?? []));
            if ($changes->isEmpty()) return;
            $before = collect($m->getOriginal())->only($changes->keys())->all();
            static::writeAudit($m, 'updated', $before, $changes->all());
        });

        static::deleted(fn(Model $m) => static::writeAudit($m, 'deleted', $m->getOriginal(), null));
    }

    protected static function writeAudit(Model $m, string $action, ?array $before, ?array $after): void
    {
        AuditLog::create([
            'user_id'    => auth()->id(),
            'project_id' => $m->project_id ?? null,
            'model'      => class_basename($m),
            'model_id'   => $m->getKey(),
            'action'     => $action,
            'before'     => $before,
            'after'      => $after,
            'ip'         => request()?->ip(),
            'created_at' => now(),
        ]);
    }
}
