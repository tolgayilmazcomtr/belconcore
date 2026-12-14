<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoucherAllocation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount' => 'float'];

    public function voucher() { return $this->belongsTo(Voucher::class); }
    public function invoice() { return $this->belongsTo(Invoice::class); }
    public function installment() { return $this->belongsTo(ContractInstallment::class, 'installment_id'); }
}
