<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingAccount extends Model
{
    protected $table = 'accounting_accounts';

    protected $fillable = [
        'project_id', 'type', 'name', 'tax_number', 'tax_office',
        'phone', 'email', 'address', 'city', 'category', 'group',
        'balance', 'status', 'is_default', 'notes',
    ];

    protected $casts = [
        'balance'    => 'float',
        'is_default' => 'boolean',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'account_id');
    }

    public function payments()
    {
        return $this->hasMany(AccountingPayment::class, 'account_id');
    }

    /** Recompute balance from invoices and payments */
    /**
     * Cari bakiye = açık satış faturaları (alacağımız) − açık alış faturaları (borcumuz).
     * Pozitif: cari bize borçlu; negatif: biz cariye borçluyuz. İptal faturalar hariç.
     * (Eski formül alış faturalarına yapılan ödemeleri ters yönde düşüyordu.)
     */
    public function recalculateBalance(): void
    {
        $open = fn(string $type) => (float) $this->invoices()->where('type', $type)->where('status', '!=', 'cancelled')
            ->get(['total', 'paid_amount'])->sum(fn($i) => max(0, (float) $i->total - (float) $i->paid_amount));
        $this->update(['balance' => round($open('sales') - $open('purchase'), 2)]);
    }
}
