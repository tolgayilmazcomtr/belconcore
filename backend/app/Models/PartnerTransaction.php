<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ortak hareketi. Ortağın bakiyesine etkisi (+ ortağın projeden alacağı):
 *   capital_in (+, kasaya girer), expense_on_behalf (+, proje gideri), in_kind (+, ayni katkı),
 *   withdrawal (−, kasadan çıkar), income_kept (−, proje gelirini kendisi aldı),
 *   profit_distribution (−, kasadan çıkar), partner_to_partner (ödeyen +, alan −), adjustment (±).
 */
class PartnerTransaction extends Model
{
    use Concerns\LocksPeriod;

    public const TYPES = [
        'capital_in'          => ['label' => 'Sermaye / para koydu',           'sign' => 1,  'cash' => 'income'],
        'expense_on_behalf'   => ['label' => 'Proje giderini cebinden ödedi',  'sign' => 1,  'cash' => null],
        'in_kind'             => ['label' => 'Ayni katkı (arsa, malzeme)',      'sign' => 1,  'cash' => null],
        'withdrawal'          => ['label' => 'Para çekti',                      'sign' => -1, 'cash' => 'expense'],
        'income_kept'         => ['label' => 'Proje gelirini kendi aldı',       'sign' => -1, 'cash' => null],
        'profit_distribution' => ['label' => 'Kâr payı aldı',                   'sign' => -1, 'cash' => 'expense'],
        'partner_to_partner'  => ['label' => 'Başka ortağa ödedi',              'sign' => 1,  'cash' => null],
        'adjustment'          => ['label' => 'Düzeltme',                        'sign' => 1,  'cash' => null],
    ];

    protected $guarded = ['id'];

    public array $lockDateFields = ['date'];

    protected $casts = ['date' => 'date', 'amount' => 'float'];

    public function partner() { return $this->belongsTo(Partner::class); }
    public function counterPartner() { return $this->belongsTo(Partner::class, 'counter_partner_id'); }
    public function financeAccount() { return $this->belongsTo(FinanceAccount::class); }
    public function costItem() { return $this->belongsTo(CostItem::class); }

    /** Bu hareketin verilen ortağın bakiyesine etkisi */
    public function effectOn(int $partnerId): float
    {
        $sign = self::TYPES[$this->type]['sign'] ?? 1;
        if ($this->type === 'partner_to_partner') {
            if ($this->partner_id === $partnerId) return (float) $this->amount;
            if ($this->counter_partner_id === $partnerId) return -(float) $this->amount;
            return 0;
        }
        return $this->partner_id === $partnerId ? $sign * (float) $this->amount : 0;
    }
}
