<?php

namespace App\Models\Concerns;

use App\Services\Accounting\PeriodLock;
use Illuminate\Database\Eloquent\Model;

/**
 * Modelde $lockDateFields ile belirtilen tarihler kilitli döneme düşüyorsa kaydetme/silmeyi engeller.
 * Hem eski hem yeni tarih kontrol edilir (kilitli dönemden çıkarmak da yasak).
 */
trait LocksPeriod
{
    public static function bootLocksPeriod(): void
    {
        static::saving(function (Model $m) {
            if ($m->exists && !$m->isDirty()) return;
            $dates = [];
            foreach ($m->lockDateFields ?? [] as $f) {
                $dates[] = $m->getAttribute($f);
                if ($m->exists) $dates[] = $m->getOriginal($f);
            }
            PeriodLock::assertOpen($m->project_id ?? null, $dates);
        });

        static::deleting(function (Model $m) {
            $dates = array_map(fn($f) => $m->getOriginal($f), $m->lockDateFields ?? []);
            PeriodLock::assertOpen($m->project_id ?? null, $dates);
        });
    }
}
