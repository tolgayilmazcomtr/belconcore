<?php

namespace App\Http\Controllers;

use App\Models\Partner;
use App\Models\PartnerShare;
use App\Models\PartnerTransaction;
use App\Services\Accounting\PartnerSettlementService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ortaklar modülü (yol haritası Faz 6). Hassas veri: yalnızca Admin ve Accounting.
 */
class PartnerController extends Controller
{
    public function __construct(private PartnerSettlementService $settlement) {}

    // ── Ortaklar ──

    public function index(Request $request)
    {
        $this->authorizeAccess($request);
        $pid = (int) $this->projectId($request);
        $report = $this->settlement->report($pid);
        $byId = collect($report['partners'])->keyBy('partner_id');
        $partners = Partner::where('project_id', $pid)->with('shares')->orderBy('id')->get()->map(fn($p) => $p->toArray() + [
            'current_share' => $p->shareAt(now()),
            'balance' => $byId[$p->id]['balance'] ?? 0,
        ]);
        return response()->json(['data' => $partners, 'share_sum' => $report['share_sum']]);
    }

    public function store(Request $request)
    {
        $this->authorizeAccess($request);
        $data = $request->validate($this->partnerRules());
        $p = Partner::create($data + ['project_id' => (int) $this->projectId($request)]);
        return response()->json(['data' => $p], 201);
    }

    public function update(Request $request, int $id)
    {
        $this->authorizeAccess($request);
        $p = $this->partner($request, $id);
        $p->update($request->validate($this->partnerRules(false)));
        return response()->json(['data' => $p]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorizeAccess($request);
        $p = $this->partner($request, $id);
        if (PartnerTransaction::where('partner_id', $p->id)->orWhere('counter_partner_id', $p->id)->exists()) {
            return response()->json(['message' => 'Hareketi olan ortak silinemez; pasife alın.'], 422);
        }
        $p->delete();
        return response()->noContent();
    }

    // ── Pay oranları (tarihli) ──

    /** Belirli bir tarihten itibaren geçerli pay oranları; aktif ortakların toplamı %100 olmalı */
    public function updateShares(Request $request)
    {
        $this->authorizeAccess($request);
        $pid = (int) $this->projectId($request);
        $data = $request->validate([
            'effective_from'      => 'required|date',
            'shares'              => 'required|array|min:1',
            'shares.*.partner_id' => 'required|integer',
            'shares.*.share_pct'  => 'required|numeric|min:0|max:100',
        ]);
        $ids = Partner::where('project_id', $pid)->pluck('id')->all();
        foreach ($data['shares'] as $s) {
            if (!in_array((int) $s['partner_id'], $ids, true)) throw ValidationException::withMessages(['shares' => 'Bu projeye ait olmayan ortak.']);
        }
        $sum = array_sum(array_column($data['shares'], 'share_pct'));
        if (abs($sum - 100) > 0.01) {
            throw ValidationException::withMessages(['shares' => 'Pay oranlarının toplamı %100 olmalı (şu an %' . round($sum, 2) . ').']);
        }

        DB::transaction(function () use ($data, $ids) {
            $given = collect($data['shares'])->keyBy('partner_id');
            foreach ($ids as $id) {
                PartnerShare::updateOrCreate(
                    ['partner_id' => $id, 'effective_from' => $data['effective_from']],
                    ['share_pct' => (float) ($given[$id]['share_pct'] ?? 0)]
                );
            }
        });

        return $this->index($request);
    }

    // ── Hareketler ──

    public function transactions(Request $request)
    {
        $this->authorizeAccess($request);
        $q = PartnerTransaction::where('project_id', (int) $this->projectId($request))
            ->with(['partner:id,name', 'counterPartner:id,name', 'financeAccount:id,name', 'costItem:id,name']);
        if ($request->filled('partner_id')) {
            $id = (int) $request->query('partner_id');
            $q->where(fn($w) => $w->where('partner_id', $id)->orWhere('counter_partner_id', $id));
        }
        if ($request->filled('type')) $q->where('type', $request->query('type'));
        if ($request->filled('from')) $q->where('date', '>=', $request->query('from'));
        if ($request->filled('to')) $q->where('date', '<=', $request->query('to'));
        return response()->json(['data' => $q->orderByDesc('date')->orderByDesc('id')->get(), 'types' => collect(PartnerTransaction::TYPES)->map(fn($t) => $t['label'])]);
    }

    public function storeTransaction(Request $request)
    {
        $this->authorizeAccess($request);
        $pid = (int) $this->projectId($request);
        $data = $this->validateTransaction($request, $pid);
        $t = PartnerTransaction::create($data + ['project_id' => $pid, 'created_by' => $request->user()->id]);
        return response()->json(['data' => $t->load(['partner:id,name', 'counterPartner:id,name', 'financeAccount:id,name'])], 201);
    }

    public function updateTransaction(Request $request, int $id)
    {
        $this->authorizeAccess($request);
        $pid = (int) $this->projectId($request);
        $t = PartnerTransaction::where('project_id', $pid)->findOrFail($id);
        $t->update($this->validateTransaction($request, $pid));
        return response()->json(['data' => $t->fresh(['partner:id,name', 'counterPartner:id,name', 'financeAccount:id,name'])]);
    }

    public function destroyTransaction(Request $request, int $id)
    {
        $this->authorizeAccess($request);
        PartnerTransaction::where('project_id', (int) $this->projectId($request))->findOrFail($id)->delete();
        return response()->noContent();
    }

    // ── Denkleştirme, ekstre, kâr dağıtımı ──

    public function settlement(Request $request)
    {
        $this->authorizeAccess($request);
        $request->validate(['as_of' => 'nullable|date', 'method' => 'nullable|in:expense,net_funding', 'format' => 'nullable|in:json,pdf']);
        $pid = (int) $this->projectId($request);
        $report = $this->settlement->report($pid, $request->filled('as_of') ? Carbon::parse($request->query('as_of')) : null, $request->query('method', 'expense'));

        if ($request->query('format') === 'pdf') {
            $html = view('pdf.partner_settlement', ['r' => $report, 'project' => \App\Models\Project::find($pid)])->render();
            return Pdf::loadHTML($html)->setPaper('a4', 'landscape')->stream('ortak-hesaplari-' . $report['as_of'] . '.pdf');
        }
        return response()->json(['data' => $report]);
    }

    /** Önerilen transfer yapıldı: ortaklar arası ödeme kaydı oluşturur */
    public function settle(Request $request)
    {
        $this->authorizeAccess($request);
        $pid = (int) $this->projectId($request);
        $data = $request->validate([
            'from_partner_id' => 'required|integer|different:to_partner_id',
            'to_partner_id'   => 'required|integer',
            'amount'          => 'required|numeric|min:0.01',
            'date'            => 'required|date',
            'description'     => 'nullable|string|max:255',
        ]);
        $this->partner($request, $data['from_partner_id']);
        $this->partner($request, $data['to_partner_id']);
        $t = PartnerTransaction::create([
            'project_id' => $pid, 'partner_id' => $data['from_partner_id'], 'counter_partner_id' => $data['to_partner_id'],
            'type' => 'partner_to_partner', 'amount' => $data['amount'], 'date' => $data['date'],
            'description' => $data['description'] ?? 'Ortak hesabı denkleştirme', 'created_by' => $request->user()->id,
        ]);
        return response()->json(['data' => $t], 201);
    }

    public function statement(Request $request, int $id)
    {
        $this->authorizeAccess($request);
        $p = $this->partner($request, $id);
        $st = $this->settlement->statement((int) $this->projectId($request), $p);
        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($st) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['Tarih', 'İşlem', 'Açıklama', 'Kasa/Banka', 'Ortağın lehine (+)', 'Ortağın aleyhine (−)', 'Bakiye'], ';');
                foreach ($st['rows'] as $r) {
                    fputcsv($out, [$r['date'], $r['label'], $r['description'], $r['finance_account'],
                        number_format($r['plus'], 2, ',', ''), number_format($r['minus'], 2, ',', ''), number_format($r['balance'], 2, ',', '')], ';');
                }
                fclose($out);
            }, 'ortak-ekstre-' . $p->id . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        return response()->json(['data' => $st]);
    }

    // ── Yardımcılar ──

    private function validateTransaction(Request $request, int $pid): array
    {
        $data = $request->validate([
            'partner_id'         => 'required|integer',
            'type'               => 'required|in:' . implode(',', array_keys(PartnerTransaction::TYPES)),
            'date'               => 'required|date',
            'amount'             => 'required|numeric|not_in:0',
            'counter_partner_id' => 'nullable|integer|required_if:type,partner_to_partner|different:partner_id',
            'finance_account_id' => 'nullable|exists:finance_accounts,id',
            'cost_item_id'       => 'nullable|exists:cost_items,id',
            'description'        => 'nullable|string|max:255',
        ]);
        $this->partner($request, (int) $data['partner_id']);
        if (!empty($data['counter_partner_id'])) $this->partner($request, (int) $data['counter_partner_id']);
        if ($data['type'] !== 'adjustment' && $data['amount'] < 0) {
            throw ValidationException::withMessages(['amount' => 'Tutar pozitif olmalı (yalnızca düzeltmede eksi girilebilir).']);
        }
        if (!(PartnerTransaction::TYPES[$data['type']]['cash'] ?? null)) $data['finance_account_id'] = null;
        if ($data['type'] !== 'partner_to_partner') $data['counter_partner_id'] = null;
        return $data;
    }

    private function partner(Request $request, int $id): Partner
    {
        return Partner::where('project_id', (int) $this->projectId($request))->findOrFail($id);
    }

    private function partnerRules(bool $creating = true): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'name'       => "{$req}|string|max:255",
            'type'       => 'nullable|in:person,company',
            'tax_number' => 'nullable|string|max:50',
            'phone'      => 'nullable|string|max:50',
            'email'      => 'nullable|email|max:255',
            'iban'       => 'nullable|string|max:34',
            'notes'      => 'nullable|string',
            'is_active'  => 'nullable|boolean',
        ];
    }

    private function authorizeAccess(Request $request): void
    {
        abort_unless($request->user()->hasAnyRole(['Admin', 'Accounting']), 403, 'Ortak hesapları yalnızca yönetici ve muhasebe tarafından görülebilir.');
    }
}
