<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ProgressPayment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Taşeron hakedişleri (yol haritası 7.3).
 * Akış: taslak → onaylandı → ödendi. Ödenince seçilen kasa/bankadan gider hareketi otomatik oluşur.
 */
class ProgressPaymentController extends Controller
{
    private const MANAGE_ROLES = ['Admin', 'Accounting', 'Project Manager'];

    /** Projedeki tüm hakedişler (opsiyonel sözleşme filtresi) */
    public function index(Request $request)
    {
        $q = ProgressPayment::with(['contract:id,title,counterparty,total_value,type', 'financeAccount:id,name'])
            ->where('project_id', $this->projectId($request));
        if ($request->filled('contract_id')) $q->where('contract_id', $request->query('contract_id'));
        if ($request->filled('status')) $q->where('status', $request->query('status'));
        return response()->json(['data' => $q->orderByDesc('date')->orderByDesc('id')->get()]);
    }

    /** Bir sözleşmenin hakedişleri + kümülatif özet (sözleşme bedeline göre ilerleme) */
    public function forContract(Request $request, int $contractId)
    {
        $contract = $this->contract($request, $contractId);
        $list = ProgressPayment::with('items')->where('contract_id', $contract->id)->orderBy('no')->get();
        $approved = $list->whereIn('status', ['approved', 'paid']);
        return response()->json(['data' => $list, 'summary' => [
            'contract_total'     => (float) $contract->total_value,
            'gross_approved'     => round($approved->sum('gross_amount'), 2),
            'net_approved'       => round($approved->sum('net_payable'), 2),
            'paid'               => round($list->where('status', 'paid')->sum('net_payable'), 2),
            'teminat_held'       => round($approved->sum('teminat_amount'), 2),
            'remaining_work'     => round(max(0, (float) $contract->total_value - $approved->sum('gross_amount')), 2),
            'progress_rate'      => $contract->total_value > 0 ? round($approved->sum('gross_amount') / $contract->total_value, 4) : null,
            'last_rates'         => $list->last()?->only(['kdv_rate', 'tevkifat_rate', 'stopaj_rate', 'teminat_rate']),
        ]]);
    }

    public function store(Request $request, int $contractId)
    {
        $this->authorizeManage($request);
        $contract = $this->contract($request, $contractId);
        abort_if($contract->type === 'customer_sale', 422, 'Hakediş yalnızca taşeron / tedarikçi sözleşmeleri içindir.');
        $data = $request->validate($this->rules());

        $pp = DB::transaction(function () use ($contract, $data, $request) {
            $pp = ProgressPayment::create([
                ...collect($data)->except('items')->all(),
                'project_id' => $contract->project_id,
                'contract_id' => $contract->id,
                'no' => (int) ProgressPayment::where('contract_id', $contract->id)->max('no') + 1,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);
            $this->saveItems($pp, $data['items']);
            $pp->recalc();
            return $pp;
        });

        return response()->json(['data' => $pp->fresh('items')], 201);
    }

    public function update(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $pp = $this->find($request, $id);
        abort_unless($pp->status === 'draft', 422, 'Yalnızca taslak hakediş düzenlenebilir. Önce onayı geri alın.');
        $data = $request->validate($this->rules());

        DB::transaction(function () use ($pp, $data) {
            $pp->update(collect($data)->except('items')->all());
            $pp->items()->delete();
            $this->saveItems($pp, $data['items']);
            $pp->recalc();
        });

        return response()->json(['data' => $pp->fresh('items')]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $pp = $this->find($request, $id);
        abort_unless($pp->status === 'draft', 422, 'Yalnızca taslak hakediş silinebilir.');
        $pp->delete();
        return response()->noContent();
    }

    public function approve(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $pp = $this->find($request, $id);
        abort_unless($pp->status === 'draft', 422, 'Hakediş zaten onaylı.');
        abort_if($pp->items()->count() === 0, 422, 'Kalemi olmayan hakediş onaylanamaz.');
        $pp->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
        return response()->json(['data' => $pp->fresh('items')]);
    }

    public function unapprove(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $pp = $this->find($request, $id);
        abort_unless($pp->status === 'approved', 422, 'Yalnızca onaylı (ödenmemiş) hakedişin onayı geri alınabilir.');
        $pp->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]);
        return response()->json(['data' => $pp->fresh('items')]);
    }

    public function pay(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $pp = $this->find($request, $id);
        abort_unless($pp->status === 'approved', 422, 'Yalnızca onaylı hakediş ödenebilir.');
        $data = $request->validate([
            'finance_account_id' => 'required|exists:finance_accounts,id',
            'paid_date'          => 'required|date',
        ]);
        $pp->update(['status' => 'paid'] + $data); // gözlemci kasa/banka gider hareketini oluşturur
        return response()->json(['data' => $pp->fresh(['items', 'financeAccount'])]);
    }

    public function unpay(Request $request, int $id)
    {
        $this->authorizeManage($request);
        $pp = $this->find($request, $id);
        abort_unless($pp->status === 'paid', 422, 'Hakediş ödenmemiş.');
        $pp->update(['status' => 'approved', 'paid_date' => null]); // gözlemci kasa hareketini siler
        return response()->json(['data' => $pp->fresh('items')]);
    }

    public function pdf(Request $request, int $id)
    {
        $pp = $this->find($request, $id)->load(['items.costItem', 'contract.project', 'approver', 'financeAccount']);
        $previous = ProgressPayment::where('contract_id', $pp->contract_id)->where('no', '<', $pp->no)
            ->whereIn('status', ['approved', 'paid'])->get();
        $html = view('pdf.progress_payment', [
            'pp' => $pp, 'contract' => $pp->contract, 'project' => $pp->contract->project,
            'prevGross' => (float) $previous->sum('gross_amount'), 'prevNet' => (float) $previous->sum('net_payable'),
        ])->render();
        return Pdf::loadHTML($html)->setPaper('a4')->stream("hakedis-{$pp->contract_id}-{$pp->no}.pdf");
    }

    private function rules(): array
    {
        return [
            'date'                 => 'required|date',
            'period_start'         => 'nullable|date',
            'period_end'           => 'nullable|date|after_or_equal:period_start',
            'kdv_rate'             => 'required|numeric|min:0|max:1',
            'tevkifat_rate'        => 'nullable|numeric|min:0|max:1',
            'stopaj_rate'          => 'nullable|numeric|min:0|max:1',
            'teminat_rate'         => 'nullable|numeric|min:0|max:1',
            'advance_deduction'    => 'nullable|numeric|min:0',
            'other_deduction'      => 'nullable|numeric|min:0',
            'other_deduction_note' => 'nullable|string|max:255',
            'cost_item_id'         => 'nullable|exists:cost_items,id',
            'notes'                => 'nullable|string',
            'items'                => 'required|array|min:1',
            'items.*.description'  => 'required|string|max:255',
            'items.*.unit'         => 'nullable|string|max:20',
            'items.*.quantity'     => 'required|numeric|min:0',
            'items.*.unit_price'   => 'required|numeric|min:0',
            'items.*.cost_item_id' => 'nullable|exists:cost_items,id',
        ];
    }

    private function saveItems(ProgressPayment $pp, array $items): void
    {
        foreach (array_values($items) as $i => $it) {
            $pp->items()->create([
                'description' => $it['description'], 'unit' => $it['unit'] ?? null,
                'quantity' => $it['quantity'], 'unit_price' => $it['unit_price'],
                'amount' => round((float) $it['quantity'] * (float) $it['unit_price'], 2),
                'cost_item_id' => $it['cost_item_id'] ?? null, 'sort_order' => $i,
            ]);
        }
    }

    private function contract(Request $request, int $id): Contract
    {
        return Contract::where('project_id', $this->projectId($request))->findOrFail($id);
    }

    private function find(Request $request, int $id): ProgressPayment
    {
        return ProgressPayment::where('project_id', $this->projectId($request))->findOrFail($id);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->hasAnyRole(self::MANAGE_ROLES), 403, 'Hakediş işlemleri için muhasebe veya yönetici yetkisi gerekir.');
    }
}
