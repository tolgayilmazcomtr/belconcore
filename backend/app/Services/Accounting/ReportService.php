<?php

namespace App\Services\Accounting;

use App\Models\AccountingAccount;
use App\Models\AccountingPayment;
use App\Models\Check;
use App\Models\Contract;
use App\Models\ContractInstallment;
use App\Models\CostItem;
use App\Models\CostSetting;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Invoice;
use App\Models\ProgressPayment;
use App\Models\Unit;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sunucu taraflı muhasebe raporları (yol haritası 7.7). Tüm tutarlar TL.
 * Veri hacmi (bir proje için binlerce kayıt) PHP'de toplanabilecek düzeyde olduğundan
 * veritabanına özgü tarih fonksiyonları kullanılmaz (PostgreSQL ve SQLite'ta aynı sonuç).
 */
class ReportService
{
    private const OPEN_INSTALLMENT = ['pending', 'overdue'];

    private static function month($d): string
    {
        return Carbon::parse($d)->format('Y-m');
    }

    private static function r($v): float
    {
        return round((float) $v, 2);
    }

    /** @return string[] from..to arası ay anahtarları */
    private static function months(CarbonInterface $from, CarbonInterface $to): array
    {
        $out = [];
        for ($m = $from->copy()->startOfMonth(); $m->lte($to); $m->addMonth()) $out[] = $m->format('Y-m');
        return $out;
    }

    // ── 1. Gelir – gider ──────────────────────────────────────────────────────

    public function pnl(int $pid, CarbonInterface $from, CarbonInterface $to): array
    {
        $inv = Invoice::where('project_id', $pid)->where('status', '!=', 'cancelled')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->with('costItem:id,category')->get();
        // Ortak sermayesi / çekişi / kâr dağıtımı finansman hareketidir, gelir-gidere girmez
        $tx = FinanceTransaction::where('project_id', $pid)->where('type', '!=', 'transfer')
            ->where(fn($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', 'partner'))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->with('costItem:id,category')->get();

        $rows = [];
        foreach (self::months($from, $to) as $m) {
            $mi = $inv->filter(fn($i) => self::month($i->date) === $m);
            $mt = $tx->filter(fn($t) => self::month($t->date) === $m);
            $rev = $mi->where('type', 'sales')->sum('subtotal');
            $cost = $mi->where('type', 'purchase')->sum('subtotal');
            $in = $mt->where('type', 'income')->sum('amount');
            $out = $mt->where('type', 'expense')->sum('amount');
            $rows[] = [
                'month' => $m, 'revenue' => self::r($rev), 'cost' => self::r($cost), 'profit' => self::r($rev - $cost),
                'cash_in' => self::r($in), 'cash_out' => self::r($out), 'cash_net' => self::r($in - $out),
            ];
        }

        $cat = fn($x) => $x->costItem?->category ?: ($x->category ?: 'Kategorisiz');
        $expenseCats = collect()
            ->merge($inv->where('type', 'purchase')->groupBy($cat)->map(fn($g, $k) => ['category' => $k, 'invoiced' => $g->sum('subtotal'), 'paid' => 0]))
            ->values();
        $paidByCat = $tx->where('type', 'expense')->groupBy($cat)->map->sum('amount');
        $cats = $expenseCats->keyBy('category');
        foreach ($paidByCat as $k => $v) {
            $row = $cats[$k] ?? ['category' => $k, 'invoiced' => 0, 'paid' => 0];
            $row['paid'] = $v;
            $cats[$k] = $row;
        }
        $expenseCats = $cats->map(fn($r) => ['category' => $r['category'], 'invoiced' => self::r($r['invoiced']), 'paid' => self::r($r['paid'])])
            ->sortByDesc(fn($r) => max($r['invoiced'], $r['paid']))->values();

        $incomeCats = $tx->where('type', 'income')->groupBy(fn($t) => $t->category ?: 'Kategorisiz')
            ->map(fn($g, $k) => ['category' => $k, 'amount' => self::r($g->sum('amount'))])->sortByDesc('amount')->values();

        $totals = [
            'revenue' => self::r(collect($rows)->sum('revenue')), 'cost' => self::r(collect($rows)->sum('cost')),
            'cash_in' => self::r(collect($rows)->sum('cash_in')), 'cash_out' => self::r(collect($rows)->sum('cash_out')),
        ];
        $totals['profit'] = self::r($totals['revenue'] - $totals['cost']);
        $totals['cash_net'] = self::r($totals['cash_in'] - $totals['cash_out']);
        $totals['margin'] = $totals['revenue'] > 0 ? round($totals['profit'] / $totals['revenue'], 4) : null;

        return ['months' => $rows, 'expense_categories' => $expenseCats, 'income_categories' => $incomeCats, 'totals' => $totals];
    }

    // ── 2. Nakit akışı: geçmiş gerçekleşen + 12 ay tahmin ────────────────────

    public function cashflow(int $pid, int $monthsAhead = 12, int $monthsBack = 6): array
    {
        $today = now()->startOfDay();
        $thisMonth = $today->format('Y-m');
        $horizon = $today->copy()->startOfMonth()->addMonths($monthsAhead - 1)->endOfMonth();
        $keys = self::months($today, $horizon);
        $bucket = fn($date) => ($d = Carbon::parse($date))->lt($today) ? 'overdue' : (($k = $d->format('Y-m')) <= end($keys) ? $k : null);

        $plan = [];
        foreach ($keys as $k) $plan[$k] = ['installments_in' => 0, 'checks_in' => 0, 'invoices_in' => 0, 'installments_out' => 0, 'checks_out' => 0, 'invoices_out' => 0, 'progress_out' => 0];
        $overdue = ['in' => 0, 'out' => 0];
        $add = function (?string $b, string $field, float $v, bool $isIn) use (&$plan, &$overdue) {
            if ($v <= 0 || $b === null) return;
            if ($b === 'overdue') { $overdue[$isIn ? 'in' : 'out'] += $v; return; }
            $plan[$b][$field] += $v;
        };

        $inst = ContractInstallment::where('project_id', $pid)->whereIn('status', self::OPEN_INSTALLMENT)
            ->where('payment_type', '!=', 'apartment')->with('contract:id,type')->get();
        foreach ($inst as $i) {
            $rem = (float) $i->amount - (float) $i->paid_amount;
            $isIn = $i->contract?->type === 'customer_sale';
            $add($bucket($i->due_date), $isIn ? 'installments_in' : 'installments_out', $rem, $isIn);
        }
        foreach (Check::where('project_id', $pid)->where('status', 'pending')->get() as $c) {
            $isIn = $c->type === 'received';
            $add($bucket($c->due_date), $isIn ? 'checks_in' : 'checks_out', (float) $c->amount, $isIn);
        }
        $openInv = Invoice::where('project_id', $pid)->whereNotIn('status', ['cancelled', 'paid'])->whereNull('installment_id')->get();
        foreach ($openInv as $i) {
            $rem = (float) $i->total - (float) $i->paid_amount;
            $isIn = $i->type === 'sales';
            $add($bucket($i->due_date ?? $i->date), $isIn ? 'invoices_in' : 'invoices_out', $rem, $isIn);
        }
        foreach (ProgressPayment::where('project_id', $pid)->where('status', 'approved')->get() as $pp) {
            $plan[$thisMonth]['progress_out'] += (float) $pp->net_payable; // onaylı ödenmemiş hakediş: bu ay
        }

        $opening = (float) FinanceAccount::where('project_id', $pid)->where('status', 'active')->sum('balance');
        // Gecikmiş alacak/borç bu aya eklenir (tahsil/ödeme bekleniyor varsayımı)
        $balance = $opening;
        $months = [];
        foreach ($plan as $k => $d) {
            $in = $d['installments_in'] + $d['checks_in'] + $d['invoices_in'] + ($k === $thisMonth ? $overdue['in'] : 0);
            $out = $d['installments_out'] + $d['checks_out'] + $d['invoices_out'] + $d['progress_out'] + ($k === $thisMonth ? $overdue['out'] : 0);
            $balance += $in - $out;
            $months[] = ['month' => $k, 'in' => self::r($in), 'out' => self::r($out), 'net' => self::r($in - $out), 'balance' => self::r($balance),
                'details' => array_map(fn($v) => self::r($v), $d)];
        }

        $unscheduled = CostItem::where('project_id', $pid)->whereNotIn('status', ['completed', 'cancelled'])->get()
            ->sum(fn($c) => max(0, (float) $c->planned_total - (float) $c->actual_total));

        $histFrom = $today->copy()->startOfMonth()->subMonths($monthsBack);
        $tx = FinanceTransaction::where('project_id', $pid)->where('type', '!=', 'transfer')
            ->whereBetween('date', [$histFrom->toDateString(), $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()])->get();
        $history = [];
        foreach (self::months($histFrom, $today->copy()->subMonthNoOverflow()->endOfMonth()) as $k) {
            $mt = $tx->filter(fn($t) => self::month($t->date) === $k);
            $history[] = ['month' => $k, 'in' => self::r($mt->where('type', 'income')->sum('amount')), 'out' => self::r($mt->where('type', 'expense')->sum('amount'))];
        }

        return [
            'opening_balance' => self::r($opening),
            'overdue' => ['in' => self::r($overdue['in']), 'out' => self::r($overdue['out'])],
            'months' => $months,
            'closing_balance' => self::r($balance),
            'lowest' => collect($months)->sortBy('balance')->first(),
            'unscheduled_costs' => self::r($unscheduled),
            'history' => $history,
        ];
    }

    // ── 3. Alacak / borç yaşlandırma ─────────────────────────────────────────

    public function aging(int $pid, string $side): array
    {
        $receivable = $side === 'receivable';
        $today = now()->startOfDay();
        $items = collect();

        $invs = Invoice::where('project_id', $pid)->where('type', $receivable ? 'sales' : 'purchase')
            ->whereNotIn('status', ['cancelled', 'paid'])->whereNull('installment_id')->with('account:id,name')->get();
        foreach ($invs as $i) {
            $rem = (float) $i->total - (float) $i->paid_amount;
            if ($rem <= 0.009) continue;
            $items->push(['kind' => 'invoice', 'id' => $i->id, 'counterparty' => $i->account?->name ?: 'Cari belirtilmemiş',
                'ref' => $i->invoice_no ?: ('Fatura #' . $i->id), 'due_date' => ($i->due_date ?? $i->date)?->toDateString(), 'amount' => $rem]);
        }
        $inst = ContractInstallment::where('project_id', $pid)->whereIn('status', self::OPEN_INSTALLMENT)
            ->with('contract:id,type,title,counterparty')->get()
            ->filter(fn($i) => ($i->contract?->type === 'customer_sale') === $receivable);
        foreach ($inst as $i) {
            $rem = (float) $i->amount - (float) $i->paid_amount;
            if ($rem <= 0.009) continue;
            $items->push(['kind' => 'installment', 'id' => $i->id, 'counterparty' => $i->contract?->counterparty ?: ($i->contract?->title ?? '—'),
                'ref' => ($i->contract?->title ?? 'Sözleşme') . ' · ' . ($i->description ?: $i->installment_no . '. taksit'),
                'due_date' => $i->due_date?->toDateString(), 'amount' => $rem]);
        }

        $bucketOf = function (?string $due) use ($today) {
            if (!$due) return 'not_due';
            $days = (int) Carbon::parse($due)->startOfDay()->diffInDays($today, false); // pozitif: gecikme
            return match (true) { $days <= 0 => 'not_due', $days <= 30 => 'd1_30', $days <= 60 => 'd31_60', $days <= 90 => 'd61_90', default => 'd90p' };
        };
        $items = $items->map(fn($x) => $x + ['bucket' => $bucketOf($x['due_date']), 'days_overdue' => $x['due_date'] ? max(0, (int) Carbon::parse($x['due_date'])->diffInDays($today, false)) : 0]);

        $empty = ['not_due' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90p' => 0, 'total' => 0];
        $groups = $items->groupBy('counterparty')->map(function ($g, $k) use ($empty) {
            $row = ['counterparty' => $k] + $empty;
            foreach ($g as $x) { $row[$x['bucket']] += $x['amount']; $row['total'] += $x['amount']; }
            return array_map(fn($v) => is_float($v) || is_int($v) ? self::r($v) : $v, $row) + ['count' => $g->count()];
        })->sortByDesc('total')->values();

        $totals = $empty;
        foreach ($items as $x) { $totals[$x['bucket']] += $x['amount']; $totals['total'] += $x['amount']; }

        return [
            'side' => $side,
            'totals' => array_map(fn($v) => self::r($v), $totals),
            'counterparties' => $groups,
            'items' => $items->sortByDesc('days_overdue')->values()->map(fn($x) => array_merge($x, ['amount' => self::r($x['amount'])])),
        ];
    }

    // ── 4. Bütçe – taahhüt – gerçekleşen, m² maliyet ─────────────────────────

    public function budget(int $pid): array
    {
        $items = CostItem::where('project_id', $pid)->where('status', '!=', 'cancelled')->orderBy('sort_order')->get();
        $invoiced = Invoice::where('project_id', $pid)->where('type', 'purchase')->where('status', '!=', 'cancelled')
            ->whereNotNull('cost_item_id')->get()->groupBy('cost_item_id')->map->sum('subtotal');
        $paid = FinanceTransaction::where('project_id', $pid)->where('type', 'expense')->whereNotNull('cost_item_id')
            ->get()->groupBy('cost_item_id')->map->sum('amount');
        $progress = DB::table('progress_payment_items')
            ->join('progress_payments', 'progress_payments.id', '=', 'progress_payment_items.progress_payment_id')
            ->where('progress_payments.project_id', $pid)->whereIn('progress_payments.status', ['approved', 'paid'])
            ->whereNotNull('progress_payment_items.cost_item_id')
            ->select('progress_payment_items.cost_item_id', 'progress_payment_items.amount')->get()
            ->groupBy('cost_item_id')->map(fn($g) => $g->sum('amount'));
        $committed = Contract::where('project_id', $pid)->where('type', '!=', 'customer_sale')->where('status', '!=', 'cancelled')
            ->whereNotNull('cost_item_id')->get()->groupBy('cost_item_id')->map->sum('total_value');

        $rows = $items->map(function ($c) use ($invoiced, $paid, $progress, $committed) {
            $planned = (float) $c->planned_total;
            $realized = max((float) $c->actual_total, (float) ($invoiced[$c->id] ?? 0), (float) ($progress[$c->id] ?? 0));
            return [
                'id' => $c->id, 'name' => $c->name, 'category' => $c->category ?: 'Kategorisiz', 'status' => $c->status,
                'planned' => self::r($planned),
                'committed' => self::r($committed[$c->id] ?? ($c->status !== 'planned' ? $c->actual_total : 0)),
                'realized' => self::r($realized),
                'invoiced' => self::r($invoiced[$c->id] ?? 0),
                'progress' => self::r($progress[$c->id] ?? 0),
                'paid' => self::r($paid[$c->id] ?? 0),
                'remaining' => self::r($planned - $realized),
                'variance_rate' => $planned > 0 ? round(($realized - $planned) / $planned, 4) : null,
            ];
        });

        $sum = fn(Collection $g, string $f) => self::r($g->sum($f));
        $categories = $rows->groupBy('category')->map(fn($g, $k) => [
            'category' => $k, 'planned' => $sum($g, 'planned'), 'committed' => $sum($g, 'committed'), 'realized' => $sum($g, 'realized'),
            'paid' => $sum($g, 'paid'), 'remaining' => $sum($g, 'remaining'), 'items' => $g->values(),
        ])->values();

        $settings = CostSetting::where('project_id', $pid)->first();
        $area = (float) ($settings?->gross_area_m2 ?: Unit::where('project_id', $pid)->sum('gross_area'));
        $unitCount = (int) ($settings?->unit_count ?: Unit::where('project_id', $pid)->count());
        $totals = ['planned' => $sum($rows, 'planned'), 'committed' => $sum($rows, 'committed'), 'realized' => $sum($rows, 'realized'),
            'paid' => $sum($rows, 'paid'), 'remaining' => $sum($rows, 'remaining')];
        $unlinkedExpense = (float) FinanceTransaction::where('project_id', $pid)->where('type', 'expense')->whereNull('cost_item_id')->sum('amount');

        return [
            'categories' => $categories,
            'totals' => $totals,
            'area_m2' => self::r($area),
            'unit_count' => $unitCount,
            'per_m2' => $area > 0 ? ['planned' => self::r($totals['planned'] / $area), 'realized' => self::r($totals['realized'] / $area), 'paid' => self::r($totals['paid'] / $area)] : null,
            'per_unit' => $unitCount > 0 ? ['planned' => self::r($totals['planned'] / $unitCount), 'realized' => self::r($totals['realized'] / $unitCount)] : null,
            'unlinked_expense' => self::r($unlinkedExpense),
        ];
    }

    // ── 5. Daire bazlı satış – tahsilat ──────────────────────────────────────

    public function unitSales(int $pid): array
    {
        $today = now()->startOfDay();
        $units = Unit::where('project_id', $pid)->with(['block:id,name'])->orderBy('block_id')->orderBy('unit_no')->get();
        $contracts = Contract::where('project_id', $pid)->where('type', 'customer_sale')->where('status', '!=', 'cancelled')
            ->whereNotNull('unit_id')->with('installments')->get()->groupBy('unit_id');

        $rows = $units->map(function ($u) use ($contracts, $today) {
            $cs = $contracts[$u->id] ?? collect();
            $inst = $cs->flatMap->installments->where('status', '!=', 'cancelled');
            $price = (float) $cs->sum('total_value');
            $paid = (float) $inst->sum('paid_amount');
            $planned = (float) $inst->sum('amount');
            $overdue = $inst->filter(fn($i) => $i->due_date && $i->due_date->lt($today) && $i->amount - $i->paid_amount > 0.009)
                ->sum(fn($i) => $i->amount - $i->paid_amount);
            $next = $inst->filter(fn($i) => $i->due_date && $i->due_date->gte($today) && $i->amount - $i->paid_amount > 0.009)->sortBy('due_date')->first();
            return [
                'unit_id' => $u->id, 'block' => $u->block?->name, 'unit_no' => $u->unit_no, 'unit_type' => $u->unit_type,
                'gross_area' => (float) $u->gross_area, 'status' => $u->status, 'list_price' => self::r($u->list_price),
                'owner' => $u->owner_name ?? null, 'contract_title' => $cs->pluck('title')->implode(', ') ?: null,
                'sale_price' => self::r($price), 'paid' => self::r($paid), 'remaining' => self::r(max(0, $price - $paid)),
                'unscheduled' => self::r(max(0, $price - $planned)), 'overdue' => self::r($overdue),
                'next_due_date' => $next?->due_date?->toDateString(), 'next_due_amount' => $next ? self::r($next->amount - $next->paid_amount) : null,
                'collection_rate' => $price > 0 ? round($paid / $price, 4) : null,
            ];
        });

        $sold = $rows->whereIn('status', ['sold', 'reserved']);
        return [
            'units' => $rows->values(),
            'totals' => [
                'units' => $rows->count(), 'sold' => $rows->where('status', 'sold')->count(), 'reserved' => $rows->where('status', 'reserved')->count(),
                'available' => $rows->where('status', 'available')->count(),
                'sale_price' => self::r($rows->sum('sale_price')), 'paid' => self::r($rows->sum('paid')), 'remaining' => self::r($rows->sum('remaining')),
                'overdue' => self::r($rows->sum('overdue')),
                'stock_list_value' => self::r($rows->where('status', 'available')->sum('list_price')),
                'sold_without_contract' => $sold->where('sale_price', 0)->count(),
            ],
        ];
    }

    // ── 6. KDV ───────────────────────────────────────────────────────────────

    public function vat(int $pid, CarbonInterface $from, CarbonInterface $to): array
    {
        $lines = DB::table('invoice_items')->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.project_id', $pid)->where('invoices.status', '!=', 'cancelled')->whereNull('invoices.deleted_at')
            ->whereBetween('invoices.date', [$from->toDateString(), $to->toDateString()])
            ->get(['invoices.type', 'invoices.date', 'invoice_items.tax_rate', 'invoice_items.tax_amount', 'invoice_items.total', 'invoice_items.quantity', 'invoice_items.unit_price']);

        $months = [];
        foreach (self::months($from, $to) as $m) {
            $ml = $lines->filter(fn($l) => self::month($l->date) === $m);
            $out = $ml->where('type', 'sales')->sum('tax_amount');
            $in = $ml->where('type', 'purchase')->sum('tax_amount');
            $months[] = ['month' => $m, 'output_vat' => self::r($out), 'input_vat' => self::r($in), 'payable' => self::r($out - $in)];
        }
        $byRate = $lines->groupBy(fn($l) => (string) (float) $l->tax_rate)->map(fn($g, $rate) => [
            'rate' => (float) $rate,
            'sales_base' => self::r($g->where('type', 'sales')->sum(fn($l) => $l->quantity * $l->unit_price)),
            'sales_vat' => self::r($g->where('type', 'sales')->sum('tax_amount')),
            'purchase_base' => self::r($g->where('type', 'purchase')->sum(fn($l) => $l->quantity * $l->unit_price)),
            'purchase_vat' => self::r($g->where('type', 'purchase')->sum('tax_amount')),
        ])->sortBy('rate')->values();
        $tot = ['output_vat' => self::r(collect($months)->sum('output_vat')), 'input_vat' => self::r(collect($months)->sum('input_vat'))];
        $tot['payable'] = self::r($tot['output_vat'] - $tot['input_vat']);
        return ['months' => $months, 'by_rate' => $byRate, 'totals' => $tot];
    }

    // ── 7. Cari ekstre ────────────────────────────────────────────────────────

    /**
     * Borç (debit): cari bize borçlandı (satış faturası, alış faturasına yaptığımız ödeme).
     * Alacak (credit): biz cariye borçlandık veya cari ödedi (alış faturası, satış tahsilatı).
     * Bakiye > 0: cari bize borçlu; < 0: biz cariye borçluyuz.
     */
    public function statement(int $pid, int $accountId, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $acc = AccountingAccount::where('project_id', $pid)->findOrFail($accountId);
        $moves = collect();
        foreach (Invoice::where('project_id', $pid)->where('account_id', $acc->id)->where('status', '!=', 'cancelled')->get() as $i) {
            $sales = $i->type === 'sales';
            $moves->push(['date' => $i->date->toDateString(), 'kind' => 'invoice', 'ref' => $i->invoice_no ?: "Fatura #{$i->id}",
                'description' => ($sales ? 'Satış faturası' : 'Alış faturası') . ($i->description ? ' — ' . $i->description : ''),
                'debit' => $sales ? (float) $i->total : 0, 'credit' => $sales ? 0 : (float) $i->total, 'sort' => 0]);
        }
        $pays = AccountingPayment::where('project_id', $pid)->whereIn('invoice_id', Invoice::where('account_id', $acc->id)->pluck('id'))->with('invoice:id,type,invoice_no')->get();
        foreach ($pays as $p) {
            $sales = $p->invoice?->type === 'sales';
            $moves->push(['date' => $p->date->toDateString(), 'kind' => 'payment', 'ref' => $p->receipt_no ?: $p->reference_no ?: "Ödeme #{$p->id}",
                'description' => ($sales ? 'Tahsilat' : 'Ödeme') . ($p->invoice?->invoice_no ? ' — fatura ' . $p->invoice->invoice_no : ''),
                'debit' => $sales ? 0 : (float) $p->amount, 'credit' => $sales ? (float) $p->amount : 0, 'sort' => 1]);
        }
        $moves = $moves->sortBy([['date', 'asc'], ['sort', 'asc']])->values();

        $opening = 0.0;
        if ($from) {
            $opening = $moves->filter(fn($m) => $m['date'] < $from->toDateString())->sum(fn($m) => $m['debit'] - $m['credit']);
            $moves = $moves->filter(fn($m) => $m['date'] >= $from->toDateString());
        }
        if ($to) $moves = $moves->filter(fn($m) => $m['date'] <= $to->toDateString());

        $bal = $opening;
        $rows = $moves->values()->map(function ($m) use (&$bal) {
            $bal += $m['debit'] - $m['credit'];
            unset($m['sort']);
            return array_merge($m, ['debit' => self::r($m['debit']), 'credit' => self::r($m['credit']), 'balance' => self::r($bal)]);
        });

        return [
            'account' => ['id' => $acc->id, 'name' => $acc->name, 'type' => $acc->type, 'tax_number' => $acc->tax_number, 'phone' => $acc->phone],
            'from' => $from?->toDateString(), 'to' => $to?->toDateString(),
            'opening_balance' => self::r($opening),
            'rows' => $rows,
            'totals' => ['debit' => self::r($rows->sum('debit')), 'credit' => self::r($rows->sum('credit'))],
            'closing_balance' => self::r($bal),
        ];
    }
}
