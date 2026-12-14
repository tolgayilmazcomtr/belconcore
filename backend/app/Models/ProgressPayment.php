<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Taşeron hakedişi. Tutarlar recalc() ile kalemlerden ve oranlardan hesaplanır:
 *   KDV = brüt × KDV oranı; tevkifat = KDV × tevkifat oranı; stopaj = brüt × stopaj oranı;
 *   teminat = brüt × teminat oranı; net ödenecek = brüt + KDV − tevkifat − stopaj − teminat − avans − diğer.
 */
class ProgressPayment extends Model
{
    use Concerns\LocksPeriod;

    protected $guarded = ['id'];

    public array $lockDateFields = ['date', 'paid_date'];

    protected $casts = [
        'date' => 'date', 'period_start' => 'date', 'period_end' => 'date', 'paid_date' => 'date',
        'approved_at' => 'datetime',
        'gross_amount' => 'float', 'kdv_rate' => 'float', 'tevkifat_rate' => 'float', 'stopaj_rate' => 'float',
        'teminat_rate' => 'float', 'advance_deduction' => 'float', 'other_deduction' => 'float',
        'kdv_amount' => 'float', 'tevkifat_amount' => 'float', 'stopaj_amount' => 'float',
        'teminat_amount' => 'float', 'net_payable' => 'float',
    ];

    public function contract() { return $this->belongsTo(Contract::class); }
    public function items() { return $this->hasMany(ProgressPaymentItem::class)->orderBy('sort_order')->orderBy('id'); }
    public function costItem() { return $this->belongsTo(CostItem::class); }
    public function financeAccount() { return $this->belongsTo(FinanceAccount::class); }
    public function approver() { return $this->belongsTo(User::class, 'approved_by'); }

    public function recalc(): void
    {
        $gross = round((float) $this->items()->sum('amount'), 2);
        $kdv = round($gross * $this->kdv_rate, 2);
        $tevkifat = round($kdv * $this->tevkifat_rate, 2);
        $stopaj = round($gross * $this->stopaj_rate, 2);
        $teminat = round($gross * $this->teminat_rate, 2);
        $net = round($gross + $kdv - $tevkifat - $stopaj - $teminat - (float) $this->advance_deduction - (float) $this->other_deduction, 2);
        $this->forceFill([
            'gross_amount' => $gross, 'kdv_amount' => $kdv, 'tevkifat_amount' => $tevkifat,
            'stopaj_amount' => $stopaj, 'teminat_amount' => $teminat, 'net_payable' => $net,
        ])->save();
    }
}
