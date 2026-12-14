<?php

namespace App\Services\Accounting;

use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Dönem kilidi: projenin muhasebesi belirlenen tarihe kadar (dahil) kapatılır.
 * Kilitli tarihteki kayıt oluşturulamaz, değiştirilemez, silinemez.
 */
class PeriodLock
{
    public const KEY = 'accounting.locked_until';

    public static function lockedUntil(?int $projectId): ?Carbon
    {
        if (!$projectId) return null;
        $v = Setting::get(self::KEY, null, $projectId);
        return $v ? Carbon::parse($v)->endOfDay() : null;
    }

    public static function set(int $projectId, ?string $date): void
    {
        Setting::put(self::KEY, $date, $projectId);
    }

    /** @param array<int, mixed> $dates */
    public static function assertOpen(?int $projectId, array $dates): void
    {
        $until = self::lockedUntil($projectId);
        if (!$until) return;
        foreach ($dates as $d) {
            if (!$d) continue;
            $dt = $d instanceof \DateTimeInterface ? Carbon::instance($d) : Carbon::parse($d);
            if ($dt->lte($until)) {
                throw ValidationException::withMessages([
                    'date' => 'Muhasebe dönemi ' . $until->format('d.m.Y') . ' tarihine kadar kilitli. Bu tarihteki kayıt değiştirilemez.',
                ]);
            }
        }
    }
}
