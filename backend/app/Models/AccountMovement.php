<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cari hareket defteri satırı. Borç (debit): cari bize borçlandı; alacak (credit): biz cariye borçlandık
 * veya cari bize ödedi. Cari bakiyesi = Σ borç − Σ alacak (pozitif: cari bize borçlu).
 */
class AccountMovement extends Model
{
    use Concerns\LocksPeriod;

    public const TYPES = [
        'invoice'        => 'Fatura',
        'invoice_return' => 'İade faturası',
        'receipt'        => 'Tahsilat',
        'payment'        => 'Ödeme',
        'legacy_payment' => 'Fatura ödemesi',
        'check_bounce'   => 'Karşılıksız / iade çek',
        'barter'         => 'Daire ile ödeme (barter)',
        'opening'        => 'Açılış bakiyesi',
        'transfer'       => 'Virman',
        'adjustment'     => 'Düzeltme',
        'sale'           => 'Satış bedeli (sözleşme)',
    ];

    protected $guarded = ['id'];

    public array $lockDateFields = ['date'];

    protected $casts = ['date' => 'date', 'due_date' => 'date', 'debit' => 'float', 'credit' => 'float', 'tags' => 'array'];

    public function account() { return $this->belongsTo(AccountingAccount::class, 'accounting_account_id'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
