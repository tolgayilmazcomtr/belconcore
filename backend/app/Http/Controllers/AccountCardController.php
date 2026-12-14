<?php

namespace App\Http\Controllers;

use App\Models\AccountingAccount;
use App\Models\AccountMovement;
use App\Models\Check;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Voucher;
use App\Services\Accounting\AccountLedger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cari kartı: özet, hareketler (yürüyen bakiye), açık faturalar, fişler, çekler, sözleşmeler;
 * açılış bakiyesi, virman, mutabakat mektubu, hesap özeti (tüm cariler).
 */
class AccountCardController extends Controller
{
    public function card(Request $request, int $id)
    {
        $acc = $this->account($request, $id);
        $today = now()->startOfDay();
        $mv = $acc->movements()->get(['debit', 'credit', 'date']);

        $openInvoices = Invoice::where('account_id', $acc->id)->whereNotIn('status', ['cancelled', 'paid'])->where('remaining', '>', 0)
            ->where('kind', 'normal')->orderByRaw('COALESCE(due_date, date)')->get(['id', 'type', 'invoice_no', 'date', 'due_date', 'total', 'remaining', 'currency', 'fx_rate', 'description']);
        $aging = ['not_due' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90p' => 0];
        foreach ($openInvoices as $i) {
            $due = $i->due_date ?? $i->date;
            $days = (int) Carbon::parse($due)->startOfDay()->diffInDays($today, false);
            $k = match (true) { $days <= 0 => 'not_due', $days <= 30 => 'd1_30', $days <= 60 => 'd31_60', $days <= 90 => 'd61_90', default => 'd90p' };
            $aging[$k] += ($i->type === 'sales' ? 1 : -1) * (float) $i->remaining * ((float) $i->fx_rate ?: 1);
        }

        $months = [];
        for ($m = $today->copy()->startOfMonth()->subMonths(11); $m->lte($today); $m->addMonth()) {
            $k = $m->format('Y-m');
            $g = $mv->filter(fn($x) => $x->date->format('Y-m') === $k);
            $months[] = ['month' => $k, 'debit' => round($g->sum('debit'), 2), 'credit' => round($g->sum('credit'), 2)];
        }

        $checks = Check::where('project_id', $acc->project_id)->where(fn($q) => $q->where('accounting_account_id', $acc->id)->orWhere('endorsed_to_account_id', $acc->id))
            ->orderByDesc('due_date')->get(['id', 'type', 'document_type', 'check_no', 'amount', 'due_date', 'status', 'bank_name', 'endorsed_to_account_id']);

        return response()->json(['data' => [
            'account' => $acc,
            'summary' => [
                'debit' => round($mv->sum('debit'), 2),
                'credit' => round($mv->sum('credit'), 2),
                'balance' => round($mv->sum('debit') - $mv->sum('credit'), 2),
                'overdue' => round(array_sum(array_slice($aging, 1)), 2),
                'aging' => array_map(fn($v) => round($v, 2), $aging),
                'open_sales' => round($openInvoices->where('type', 'sales')->sum(fn($i) => $i->remaining * ($i->fx_rate ?: 1)), 2),
                'open_purchases' => round($openInvoices->where('type', 'purchase')->sum(fn($i) => $i->remaining * ($i->fx_rate ?: 1)), 2),
                'pending_checks_in' => round($checks->where('type', 'received')->where('status', 'pending')->sum('amount'), 2),
                'pending_checks_out' => round($checks->where('type', 'given')->where('status', 'pending')->sum('amount'), 2),
                'last_movement' => $acc->movements()->max('date'),
                'credit_limit_exceeded' => $acc->credit_limit ? ($mv->sum('debit') - $mv->sum('credit')) > $acc->credit_limit : false,
            ],
            'months' => $months,
            'open_invoices' => $openInvoices,
            'vouchers' => Voucher::where('accounting_account_id', $acc->id)->with('lines:id,voucher_id,method,amount')->orderByDesc('date')->orderByDesc('id')->limit(100)->get(),
            'checks' => $checks,
            'contracts' => Contract::where('accounting_account_id', $acc->id)->withSum('installments as installments_total', 'amount')
                ->withSum('installments as installments_paid', 'paid_amount')->orderByDesc('id')->get(['id', 'type', 'title', 'total_value', 'status', 'unit_id']),
        ]]);
    }

    /** Hareketler: tarih filtresi, devreden bakiye, yürüyen bakiye */
    public function movements(Request $request, int $id)
    {
        $acc = $this->account($request, $id);
        $from = $request->filled('from') ? Carbon::parse($request->query('from'))->toDateString() : null;
        $to = $request->filled('to') ? Carbon::parse($request->query('to'))->toDateString() : null;

        $opening = 0.0;
        if ($from) {
            $o = $acc->movements()->where('date', '<', $from);
            $opening = (float) $o->sum('debit') - (float) $acc->movements()->where('date', '<', $from)->sum('credit');
        }
        $q = $acc->movements()->with('creator:id,name');
        if ($from) $q->where('date', '>=', $from);
        if ($to) $q->where('date', '<=', $to);
        if ($request->filled('type')) $q->where('type', $request->query('type'));
        $rows = $q->orderBy('date')->orderBy('id')->get();

        $bal = $opening;
        $rows = $rows->map(function ($m) use (&$bal) {
            $bal += $m->debit - $m->credit;
            return $m->toArray() + ['balance' => round($bal, 2), 'type_label' => AccountMovement::TYPES[$m->type] ?? $m->type];
        });

        return response()->json(['data' => [
            'opening_balance' => round($opening, 2),
            'rows' => $rows,
            'totals' => ['debit' => round($rows->sum('debit'), 2), 'credit' => round($rows->sum('credit'), 2)],
            'closing_balance' => round($bal, 2),
        ]]);
    }

    /** Açılış bakiyesi (devir): borç = cari bize borçlu, alacak = biz cariye borçluyuz */
    public function opening(Request $request, int $id)
    {
        $acc = $this->account($request, $id);
        $data = $request->validate(['date' => 'required|date', 'amount' => 'required|numeric|min:0.01', 'side' => 'required|in:debit,credit', 'description' => 'nullable|string|max:255']);
        AccountMovement::create([
            'project_id' => $acc->project_id, 'accounting_account_id' => $acc->id, 'date' => $data['date'], 'type' => 'opening',
            'debit' => $data['side'] === 'debit' ? $data['amount'] : 0, 'credit' => $data['side'] === 'credit' ? $data['amount'] : 0,
            'description' => $data['description'] ?? 'Açılış bakiyesi (devir)', 'created_by' => $request->user()->id,
        ]);
        $acc->recalculateBalance();
        return response()->json(['message' => 'Açılış bakiyesi kaydedildi.', 'data' => $acc->fresh()], 201);
    }

    /** Virman: bir carinin bakiyesinin başka cariye aktarılması (ör. borcun üçüncü kişiye devri) */
    public function transfer(Request $request, int $id)
    {
        $from = $this->account($request, $id);
        $data = $request->validate(['to_account_id' => 'required|integer|different:id', 'date' => 'required|date', 'amount' => 'required|numeric|min:0.01', 'description' => 'nullable|string|max:255']);
        $to = $this->account($request, (int) $data['to_account_id']);
        abort_if($to->id === $from->id, 422, 'Aynı cariye virman yapılamaz.');
        DB::transaction(function () use ($from, $to, $data, $request) {
            $desc = $data['description'] ?? "Virman: {$from->name} → {$to->name}";
            AccountMovement::create(['project_id' => $from->project_id, 'accounting_account_id' => $from->id, 'date' => $data['date'], 'type' => 'transfer',
                'debit' => 0, 'credit' => $data['amount'], 'description' => $desc, 'ref' => 'Virman', 'created_by' => $request->user()->id]);
            AccountMovement::create(['project_id' => $to->project_id, 'accounting_account_id' => $to->id, 'date' => $data['date'], 'type' => 'transfer',
                'debit' => $data['amount'], 'credit' => 0, 'description' => $desc, 'ref' => 'Virman', 'created_by' => $request->user()->id]);
        });
        $from->recalculateBalance();
        $to->recalculateBalance();
        return response()->json(['message' => 'Virman kaydedildi.'], 201);
    }

    /** Elle girilmiş hareketi sil (yalnızca açılış / virman / düzeltme) */
    public function deleteMovement(Request $request, int $id, int $movementId)
    {
        $acc = $this->account($request, $id);
        $m = $acc->movements()->findOrFail($movementId);
        abort_unless(in_array($m->type, ['opening', 'transfer', 'adjustment'], true) && !$m->source_type, 422, 'Bu hareket kaynağından (fatura / fiş) silinir.');
        $m->delete();
        $acc->recalculateBalance();
        return response()->noContent();
    }

    /** Mutabakat mektubu (PDF): belirtilen tarih itibarıyla bakiye teyidi */
    public function reconciliation(Request $request, int $id)
    {
        $acc = $this->account($request, $id)->load('project');
        $asOf = $request->filled('as_of') ? Carbon::parse($request->query('as_of')) : now();
        $mv = $acc->movements()->where('date', '<=', $asOf->toDateString());
        $bal = round((float) $mv->sum('debit') - (float) $acc->movements()->where('date', '<=', $asOf->toDateString())->sum('credit'), 2);
        $html = view('pdf.reconciliation', ['acc' => $acc, 'project' => $acc->project, 'asOf' => $asOf, 'balance' => $bal])->render();
        return Pdf::loadHTML($html)->setPaper('a4')->stream("mutabakat-{$acc->id}.pdf");
    }

    /** Hesap özeti: tüm carilerin borç / alacak / bakiye / gecikmiş tutarları */
    public function balances(Request $request)
    {
        $pid = $this->projectId($request);
        $accounts = AccountingAccount::where('project_id', $pid)
            ->when($request->filled('type') && $request->type !== 'all', fn($q) => $q->where('type', $request->type))
            ->when($request->filled('category'), fn($q) => $q->where('category', $request->category))
            ->when($request->filled('tag'), fn($q) => $q->whereJsonContains('tags', $request->tag))
            ->orderBy('name')->get();
        $sums = AccountMovement::where('project_id', $pid)->selectRaw('accounting_account_id, SUM(debit) d, SUM(credit) c, MAX(date) last')
            ->groupBy('accounting_account_id')->get()->keyBy('accounting_account_id');
        $today = now()->toDateString();
        $overdue = Invoice::where('project_id', $pid)->whereNotIn('status', ['cancelled', 'paid'])->where('remaining', '>', 0)->where('kind', 'normal')
            ->whereNotNull('due_date')->where('due_date', '<', $today)->get(['account_id', 'type', 'remaining', 'fx_rate'])
            ->groupBy('account_id')->map(fn($g) => $g->sum(fn($i) => ($i->type === 'sales' ? 1 : -1) * $i->remaining * ($i->fx_rate ?: 1)));

        $rows = $accounts->map(fn($a) => [
            'id' => $a->id, 'name' => $a->name, 'type' => $a->type, 'category' => $a->category, 'tags' => $a->tags ?? [],
            'phone' => $a->phone, 'status' => $a->status,
            'debit' => round((float) ($sums[$a->id]->d ?? 0), 2),
            'credit' => round((float) ($sums[$a->id]->c ?? 0), 2),
            'balance' => round((float) ($sums[$a->id]->d ?? 0) - (float) ($sums[$a->id]->c ?? 0), 2),
            'overdue' => round((float) ($overdue[$a->id] ?? 0), 2),
            'last_movement' => $sums[$a->id]->last ?? null,
        ]);
        if ($request->query('side') === 'receivable') $rows = $rows->filter(fn($r) => $r['balance'] > 0.009);
        if ($request->query('side') === 'payable') $rows = $rows->filter(fn($r) => $r['balance'] < -0.009);
        if (!$request->boolean('include_zero')) $rows = $rows->filter(fn($r) => abs($r['balance']) > 0.009 || $r['debit'] > 0 || $r['credit'] > 0 || $request->filled('search'));
        if ($request->filled('search')) {
            $s = mb_strtolower($request->search);
            $rows = $rows->filter(fn($r) => str_contains(mb_strtolower($r['name']), $s));
        }
        $rows = $rows->values();

        return response()->json(['data' => [
            'rows' => $rows,
            'totals' => [
                'receivable' => round($rows->where('balance', '>', 0)->sum('balance'), 2),
                'payable' => round(-$rows->where('balance', '<', 0)->sum('balance'), 2),
                'net' => round($rows->sum('balance'), 2),
                'overdue_receivable' => round($rows->where('overdue', '>', 0)->sum('overdue'), 2),
                'overdue_payable' => round(-$rows->where('overdue', '<', 0)->sum('overdue'), 2),
            ],
        ]]);
    }

    private function account(Request $request, int $id): AccountingAccount
    {
        return AccountingAccount::where('project_id', $this->projectId($request))->findOrFail($id);
    }
}
