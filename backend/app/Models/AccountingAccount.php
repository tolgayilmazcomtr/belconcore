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
        'tags', 'contact_person', 'iban', 'payment_term_days', 'credit_limit',
    ];

    protected $casts = [
        'balance'    => 'float',
        'is_default' => 'boolean',
        'tags'       => 'array',
        'credit_limit' => 'float',
        'payment_term_days' => 'integer',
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

    public function movements()
    {
        return $this->hasMany(AccountMovement::class, 'accounting_account_id');
    }

    public function vouchers()
    {
        return $this->hasMany(Voucher::class, 'accounting_account_id');
    }

    /**
     * Cari bakiye cari hareket defterinden hesaplanır: Σ borç − Σ alacak.
     * Pozitif: cari bize borçlu; negatif: biz cariye borçluyuz.
     */
    public function recalculateBalance(): void
    {
        $d = (float) $this->movements()->sum('debit');
        $c = (float) $this->movements()->sum('credit');
        $this->forceFill(['balance' => round($d - $c, 2)])->saveQuietly();
    }
}
