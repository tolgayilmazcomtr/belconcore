<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Dış sistemler (n8n, Zapier, Make) için proje bazlı API anahtarı.
 * Düz anahtar yalnızca oluşturulurken bir kez döner; veritabanında sha256 hash saklanır.
 */
class Integration extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['hashed_key'];

    protected $casts = [
        'scopes'       => 'array',
        'is_active'    => 'boolean',
        'last_used_at' => 'datetime',
    ];

    /** @return array{0: Integration, 1: string} */
    public static function issue(int $projectId, string $name, array $scopes = ['leads:write'], ?int $userId = null): array
    {
        $plain = 'bc_' . Str::random(40);
        $integration = static::create([
            'project_id' => $projectId,
            'name'       => $name,
            'key_prefix' => substr($plain, 0, 10),
            'hashed_key' => hash('sha256', $plain),
            'scopes'     => $scopes,
            'created_by' => $userId,
        ]);
        return [$integration, $plain];
    }

    public static function findByKey(string $plain): ?self
    {
        return static::where('hashed_key', hash('sha256', $plain))->where('is_active', true)->first();
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }
}
