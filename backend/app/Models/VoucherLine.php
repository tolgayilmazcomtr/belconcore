<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VoucherLine extends Model
{
    public const METHODS = [
        'cash'        => 'Nakit',
        'bank'        => 'Banka / havale-EFT',
        'credit_card' => 'Kredi kartı',
        'check'       => 'Çek',
        'note'        => 'Senet',
        'endorse'     => 'Müşteri çeki ciro',
        'barter'      => 'Daire (barter)',
    ];

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'float', 'due_date' => 'date', 'create_invoice' => 'boolean', 'kdv_rate' => 'float'];

    public function voucher() { return $this->belongsTo(Voucher::class); }
    public function financeAccount() { return $this->belongsTo(FinanceAccount::class); }
    public function check() { return $this->belongsTo(Check::class); }
    public function unit() { return $this->belongsTo(Unit::class); }
    public function barterContract() { return $this->belongsTo(Contract::class, 'barter_contract_id'); }
    public function barterInvoice() { return $this->belongsTo(Invoice::class, 'barter_invoice_id'); }
}
