<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportBatch extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['summary' => 'array', 'reverted_at' => 'datetime'];

    public function records() { return $this->hasMany(ImportRecord::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
