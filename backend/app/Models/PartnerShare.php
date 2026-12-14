<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerShare extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['share_pct' => 'float', 'effective_from' => 'date'];

    public function partner() { return $this->belongsTo(Partner::class); }
}
