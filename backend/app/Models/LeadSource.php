<?php

namespace App\Models;

use App\Models\Scopes\ProjectScope;
use Illuminate\Database\Eloquent\Model;

class LeadSource extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'assignee_pool' => 'array',
        'field_mapping' => 'array',
        'is_active'     => 'boolean',
    ];

    protected static function booted()
    {
        static::addGlobalScope(new ProjectScope);
    }

    public function defaultAssignee()
    {
        return $this->belongsTo(User::class, 'default_assignee_id');
    }
}
