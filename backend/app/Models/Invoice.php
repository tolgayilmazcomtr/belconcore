<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use SoftDeletes, Concerns\LocksPeriod;

    protected $fillable = [
        'project_id', 'account_id', 'type', 'invoice_no', 'date', 'due_date',
        'description', 'category', 'currency', 'document_type',
        'subtotal', 'tax_total', 'total', 'paid_amount', 'remaining',
        'status', 'notes', 'cost_item_id', 'installment_id',
        'kind', 'fx_rate', 'discount_total', 'tevkifat_total', 'stopaj_rate', 'stopaj_amount', 'tags',
        'attachment_path', 'attachment_name',
    ];

    public array $lockDateFields = ['date'];

    protected $casts = [
        'date'        => 'date',
        'due_date'    => 'date',
        'fx_rate'     => 'float',
        'discount_total' => 'float',
        'tevkifat_total' => 'float',
        'stopaj_rate' => 'float',
        'stopaj_amount' => 'float',
        'tags'        => 'array',
        'subtotal'    => 'float',
        'tax_total'   => 'float',
        'total'       => 'float',
        'paid_amount' => 'float',
        'remaining'   => 'float',
    ];

    public function project()    { return $this->belongsTo(Project::class); }
    public function account()    { return $this->belongsTo(AccountingAccount::class, 'account_id'); }
    public function items()      { return $this->hasMany(InvoiceItem::class)->orderBy('sort_order'); }
    public function payments()   { return $this->hasMany(AccountingPayment::class); }
    public function creator()    { return $this->belongsTo(User::class, 'created_by'); }

    /** Recalculate totals from items, update paid/remaining */
    public function recalculate(): void
    {
        $subtotal  = $this->items()->sum(\DB::raw('quantity * unit_price'));
        $taxTotal  = $this->items()->sum('tax_amount');
        $total     = $subtotal + $taxTotal;
        $paid      = $this->payments()->sum('amount');
        $remaining = max(0, $total - $paid);
        $status    = match (true) {
            $remaining <= 0   => 'paid',
            $paid > 0         => 'partial',
            $this->status === 'cancelled' => 'cancelled',
            default           => $this->status,
        };
        $this->update(compact('subtotal', 'taxTotal', 'total', 'paid', 'remaining', 'status'));
    }

    public function costItem() { return $this->belongsTo(CostItem::class); }
    public function installment() { return $this->belongsTo(ContractInstallment::class); }

    public function allocations() { return $this->hasMany(VoucherAllocation::class); }

    /** TL karşılığı toplam (döviz faturalarda kur ile) */
    public function totalTry(): float
    {
        return round((float) $this->total * ((float) $this->fx_rate ?: 1), 2);
    }

    /**
     * Ödenen / kalan / durum: eski tekil ödemeler + fiş dağıtımları.
     * Taslak ve iptal durumları korunur; diğerleri tutara göre (sent / partial / paid) belirlenir.
     */
    public function recalcPaid(): void
    {
        $paid = round((float) $this->payments()->sum('amount') + (float) $this->allocations()->sum('amount'), 2);
        $remaining = round(max(0, (float) $this->total - $paid), 2);
        $status = $this->status;
        if ($status !== 'cancelled') {
            $status = $remaining <= 0.009 && (float) $this->total > 0 ? 'paid' : ($paid > 0 ? 'partial' : ($status === 'draft' ? 'draft' : 'sent'));
        }
        $this->forceFill(['paid_amount' => $paid, 'remaining' => $remaining, 'status' => $status])->saveQuietly();
    }
}
