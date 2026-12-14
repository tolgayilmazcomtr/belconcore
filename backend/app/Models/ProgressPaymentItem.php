<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProgressPaymentItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'amount' => 'float'];

    public function progressPayment() { return $this->belongsTo(ProgressPayment::class); }
    public function costItem() { return $this->belongsTo(CostItem::class); }
}
