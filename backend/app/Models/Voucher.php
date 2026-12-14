<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tahsilat (receipt) veya ödeme (payment) fişi — birden çok ödeme şekli içerebilir */
class Voucher extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['date' => 'date', 'total' => 'float', 'tags' => 'array'];

    public function account() { return $this->belongsTo(AccountingAccount::class, 'accounting_account_id'); }
    public function lines() { return $this->hasMany(VoucherLine::class)->orderBy('sort_order')->orderBy('id'); }
    public function allocations() { return $this->hasMany(VoucherAllocation::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function project() { return $this->belongsTo(Project::class); }
}
