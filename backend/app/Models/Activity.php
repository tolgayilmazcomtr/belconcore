<?php

namespace App\Models;

use App\Models\Scopes\ProjectScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    public const TYPES = ['call', 'meeting', 'email', 'note', 'whatsapp', 'visit', 'follow_up', 'status_change', 'system'];

    public const CHANNELS = ['phone', 'whatsapp', 'sms', 'email', 'visit', 'other'];

    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'due_date' => 'datetime',
        'occurred_at' => 'datetime',
        'is_completed' => 'boolean',
    ];

    protected static function booted()
    {
        static::addGlobalScope(new ProjectScope);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
