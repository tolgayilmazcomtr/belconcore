<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    public function shares() { return $this->hasMany(PartnerShare::class)->orderBy('effective_from'); }
    public function transactions() { return $this->hasMany(PartnerTransaction::class); }

    /** Verilen tarihte geçerli pay oranı (0–100) */
    public function shareAt($date): float
    {
        $d = \Carbon\Carbon::parse($date)->toDateString();
        return (float) ($this->shares->filter(fn($s) => $s->effective_from->toDateString() <= $d)->last()?->share_pct ?? 0);
    }
}
