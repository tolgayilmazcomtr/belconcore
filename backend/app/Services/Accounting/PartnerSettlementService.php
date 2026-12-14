<?php

namespace App\Services\Accounting;

use App\Models\Contract;
use App\Models\CostItem;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerTransaction;
use App\Models\Unit;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Ortak hesapları (yol haritası 8.2).
 *
 *  Bakiye (ortağın projeden alacağı) = koyduğu + cebinden ödediği + ayni katkı − çektiği − kendi aldığı gelir − kâr payı (± ortaklar arası, düzeltme)
 *  Olması gereken katkı = her proje gideri × o tarihteki pay oranı   (yöntem 'expense', varsayılan)
 *                        veya (gider − gelir) × o tarihteki pay oranı  (yöntem 'net_funding')
 *  Fark = bakiye − olması gereken. Projede kullanılmadan duran tutar (Σ fark) güncel paylara göre ayrılır;
 *  kalan farklar en az sayıda ortaklar arası transferle denkleştirilir.
 */
class PartnerSettlementService
{
    public function report(int $pid, ?CarbonInterface $asOf = null, string $method = 'expense'): array
    {
        $asOf = ($asOf ?? now())->copy()->endOfDay();
        $partners = Partner::where('project_id', $pid)->with('shares')->orderBy('id')->get();
        $txs = PartnerTransaction::where('project_id', $pid)->where('date', '<=', $asOf->toDateString())->get();

        // ── Proje gider / gelir olayları (tarihli) ──
        $finance = FinanceTransaction::where('project_id', $pid)->where('type', '!=', 'transfer')
            ->where(fn($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', 'partner'))
            ->where('date', '<=', $asOf->toDateString())->get(['type', 'amount', 'date']);
        $events = collect();
        foreach ($finance as $f) $events->push(['date' => $f->date, 'amount' => (float) $f->amount, 'kind' => $f->type === 'expense' ? 'expense' : 'income']);
        foreach ($txs->whereIn('type', ['expense_on_behalf', 'in_kind']) as $t) $events->push(['date' => $t->date, 'amount' => (float) $t->amount, 'kind' => 'expense']);
        foreach ($txs->where('type', 'income_kept') as $t) $events->push(['date' => $t->date, 'amount' => (float) $t->amount, 'kind' => 'income']);

        $totalExpense = $events->where('kind', 'expense')->sum('amount');
        $totalIncome = $events->where('kind', 'income')->sum('amount');
        $base = $method === 'net_funding' ? $totalExpense - $totalIncome : $totalExpense;

        $rows = $partners->map(function (Partner $p) use ($txs, $events, $method, $asOf) {
            $mine = $txs->filter(fn($t) => $t->partner_id === $p->id || $t->counter_partner_id === $p->id);
            $by = fn(string $type) => (float) $mine->where('type', $type)->where('partner_id', $p->id)->sum('amount');
            $p2pPaid = (float) $mine->where('type', 'partner_to_partner')->where('partner_id', $p->id)->sum('amount');
            $p2pReceived = (float) $mine->where('type', 'partner_to_partner')->where('counter_partner_id', $p->id)->sum('amount');

            $required = 0.0;
            foreach ($events as $e) {
                $share = $p->shareAt($e['date']) / 100;
                if ($e['kind'] === 'expense') $required += $e['amount'] * $share;
                elseif ($method === 'net_funding') $required -= $e['amount'] * $share;
            }

            $balance = $mine->sum(fn($t) => $t->effectOn($p->id));
            return [
                'partner_id'          => $p->id,
                'name'                => $p->name,
                'share_pct'           => $p->shareAt($asOf),
                'capital_in'          => self::r($by('capital_in')),
                'expense_on_behalf'   => self::r($by('expense_on_behalf')),
                'in_kind'             => self::r($by('in_kind')),
                'withdrawal'          => self::r($by('withdrawal')),
                'income_kept'         => self::r($by('income_kept')),
                'profit_distribution' => self::r($by('profit_distribution')),
                'paid_to_partners'    => self::r($p2pPaid),
                'received_from_partners' => self::r($p2pReceived),
                'adjustment'          => self::r($by('adjustment')),
                'contributed'         => self::r($by('capital_in') + $by('expense_on_behalf') + $by('in_kind')),
                'taken'               => self::r($by('withdrawal') + $by('income_kept') + $by('profit_distribution')),
                'balance'             => self::r($balance),
                'required'            => self::r($required),
                'difference'          => self::r($balance - $required),
            ];
        })->values();

        // Kullanılmadan duran (veya eksik) tutar: Σ fark → güncel paylara göre ayrılır
        $residual = $rows->sum('difference');
        $shareSum = $rows->sum('share_pct');
        $rows = $rows->map(function ($r) use ($residual, $shareSum) {
            $alloc = $shareSum > 0 ? $residual * $r['share_pct'] / $shareSum : 0;
            $r['residual_share'] = self::r($alloc);
            $r['settlement_position'] = self::r($r['difference'] - $alloc); // + alacaklı, − borçlu
            return $r;
        });

        return [
            'as_of'     => $asOf->toDateString(),
            'method'    => $method,
            'shares_ok' => abs($shareSum - 100) < 0.01,
            'share_sum' => self::r($shareSum),
            'project'   => [
                'total_expense' => self::r($totalExpense),
                'total_income'  => self::r($totalIncome),
                'base'          => self::r($base),
                'partner_balance_total' => self::r($rows->sum('balance')),
                'residual'      => self::r($residual),
            ],
            'partners'  => $rows->values(),
            'transfers' => $this->transfers($rows),
            'matrix'    => $this->matrix($rows),
            'profit'    => $this->profit($pid, $rows, $totalExpense, $totalIncome),
        ];
    }

    /** Ortak ekstresi: hareketler ve yürüyen bakiye */
    public function statement(int $pid, Partner $p): array
    {
        $txs = PartnerTransaction::where('project_id', $pid)
            ->where(fn($q) => $q->where('partner_id', $p->id)->orWhere('counter_partner_id', $p->id))
            ->with(['partner:id,name', 'counterPartner:id,name', 'financeAccount:id,name'])
            ->orderBy('date')->orderBy('id')->get();
        $bal = 0.0;
        $rows = $txs->map(function ($t) use ($p, &$bal) {
            $effect = $t->effectOn($p->id);
            $bal += $effect;
            $label = PartnerTransaction::TYPES[$t->type]['label'] ?? $t->type;
            if ($t->type === 'partner_to_partner') {
                $label = $t->partner_id === $p->id ? 'Ödedi → ' . ($t->counterPartner?->name ?? '') : 'Aldı ← ' . ($t->partner?->name ?? '');
            }
            return [
                'id' => $t->id, 'date' => $t->date->toDateString(), 'type' => $t->type, 'label' => $label,
                'description' => $t->description, 'finance_account' => $t->financeAccount?->name,
                'plus' => $effect > 0 ? self::r($effect) : 0, 'minus' => $effect < 0 ? self::r(-$effect) : 0,
                'balance' => self::r($bal),
            ];
        });
        return ['partner' => ['id' => $p->id, 'name' => $p->name], 'rows' => $rows, 'balance' => self::r($bal)];
    }

    /** En az transferle denkleştirme: en borçlu → en alacaklı */
    private function transfers(Collection $rows): array
    {
        $cred = $rows->filter(fn($r) => $r['settlement_position'] > 0.5)->map(fn($r) => ['id' => $r['partner_id'], 'name' => $r['name'], 'v' => $r['settlement_position']])->values()->all();
        $debt = $rows->filter(fn($r) => $r['settlement_position'] < -0.5)->map(fn($r) => ['id' => $r['partner_id'], 'name' => $r['name'], 'v' => -$r['settlement_position']])->values()->all();
        $out = [];
        while ($cred && $debt) {
            usort($cred, fn($a, $b) => $b['v'] <=> $a['v']);
            usort($debt, fn($a, $b) => $b['v'] <=> $a['v']);
            $amt = min($cred[0]['v'], $debt[0]['v']);
            $out[] = ['from_partner_id' => $debt[0]['id'], 'from' => $debt[0]['name'], 'to_partner_id' => $cred[0]['id'], 'to' => $cred[0]['name'], 'amount' => self::r($amt)];
            $cred[0]['v'] -= $amt;
            $debt[0]['v'] -= $amt;
            if ($cred[0]['v'] <= 0.5) array_shift($cred);
            if ($debt[0]['v'] <= 0.5) array_shift($debt);
        }
        return $out;
    }

    /** Ortak × ortak: satırdaki ortak sütundaki ortağa ne kadar ödemeli */
    private function matrix(Collection $rows): array
    {
        $t = $this->transfers($rows);
        $m = [];
        foreach ($rows as $a) foreach ($rows as $b) $m[$a['partner_id']][$b['partner_id']] = 0;
        foreach ($t as $x) $m[$x['from_partner_id']][$x['to_partner_id']] += $x['amount'];
        return $m;
    }

    private function profit(int $pid, Collection $rows, float $totalExpense, float $totalIncome): array
    {
        $realized = $totalIncome - $totalExpense;
        $sales = (float) Contract::where('project_id', $pid)->where('type', 'customer_sale')->where('status', '!=', 'cancelled')->sum('total_value');
        $stock = (float) Unit::where('project_id', $pid)->where('status', 'available')->sum('list_price');
        $budget = (float) CostItem::where('project_id', $pid)->where('status', '!=', 'cancelled')->sum('planned_total');
        $costEstimate = max($budget, $totalExpense);
        $projected = $sales + $stock - $costEstimate;
        $shareSum = max(0.0001, $rows->sum('share_pct'));

        return [
            'realized'        => self::r($realized),
            'projected'       => self::r($projected),
            'sales_contracts' => self::r($sales),
            'unsold_stock'    => self::r($stock),
            'cost_estimate'   => self::r($costEstimate),
            'per_partner'     => $rows->map(fn($r) => [
                'partner_id' => $r['partner_id'], 'name' => $r['name'], 'share_pct' => $r['share_pct'],
                'realized_share' => self::r($realized * $r['share_pct'] / $shareSum),
                'projected_share' => self::r($projected * $r['share_pct'] / $shareSum),
                'distributed' => $r['profit_distribution'],
                'remaining_projected' => self::r($projected * $r['share_pct'] / $shareSum - $r['profit_distribution']),
            ])->values(),
        ];
    }

    private static function r($v): float
    {
        return round((float) $v, 2);
    }
}
