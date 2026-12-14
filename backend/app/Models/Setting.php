<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Anahtar/değer ayarları. Kapsam: global (project_id=null), proje veya kullanıcı.
 */
class Setting extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['value' => 'array'];

    public static function get(string $key, mixed $default = null, ?int $projectId = null, ?int $userId = null): mixed
    {
        $row = static::where('key', $key)
            ->where('project_id', $projectId)
            ->where('user_id', $userId)
            ->first();

        if (!$row && $projectId !== null && $userId === null) {
            // Proje ayarı yoksa global ayara düş
            $row = static::where('key', $key)->whereNull('project_id')->whereNull('user_id')->first();
        }

        return $row ? ($row->value['v'] ?? $default) : $default;
    }

    public static function put(string $key, mixed $value, ?int $projectId = null, ?int $userId = null): void
    {
        static::updateOrCreate(
            ['key' => $key, 'project_id' => $projectId, 'user_id' => $userId],
            ['value' => ['v' => $value]]
        );
    }
}
