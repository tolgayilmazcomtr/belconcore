<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FinanceTransaction extends Model
{
    use SoftDeletes, \App\Models\Concerns\LocksPeriod;

    protected $fillable = [
        'project_id', 'account_id', 'transfer_to_account_id', 'invoice_id',
        'type', 'amount', 'date', 'description', 'category', 'reference', 'created_by',
        'cost_item_id', 'accounting_account_id', 'source_type', 'source_id',
    ];

    /** Dönem kilidi kontrolünde kullanılan tarih alanları */
    public array $lockDateFields = ['date'];

    protected $casts = [
        'amount' => 'float',
        'date'   => 'date',
    ];

    public function account()         { return $this->belongsTo(FinanceAccount::class, 'account_id'); }
    public function transferTo()      { return $this->belongsTo(FinanceAccount::class, 'transfer_to_account_id'); }
    public function invoice()         { return $this->belongsTo(Invoice::class); }
    public function creator()         { return $this->belongsTo(User::class, 'created_by'); }
    public function costItem()        { return $this->belongsTo(CostItem::class); }
    public function counterparty()    { return $this->belongsTo(AccountingAccount::class, 'accounting_account_id'); }

    /** Otomatik oluşturulmuş (ödeme/taksit/çek/hakediş kaynaklı) hareket mi? */
    public function isLinked(): bool { return $this->source_type !== null; }
}
