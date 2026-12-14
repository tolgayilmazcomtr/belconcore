<?php

namespace App\Http\Controllers;

use App\Models\Check;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Services\Accounting\VoucherService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * Tahsilat / ödeme fişleri (karma: nakit + banka + çek + senet + ciro + daire).
 */
class VoucherController extends Controller
{
    private const RELATIONS = ['account:id,name,type', 'lines.check:id,check_no,due_date,status,amount,bank_name', 'lines.unit:id,unit_no,unit_type,block_id', 'lines.unit.block:id,name',
        'lines.financeAccount:id,name,type', 'allocations.invoice:id,invoice_no,date,due_date,total,remaining,type', 'allocations.installment:id,contract_id,installment_no,amount,due_date', 'creator:id,name'];

    public function __construct(private VoucherService $service) {}

    public function index(Request $request)
    {
        $q = Voucher::with(['account:id,name', 'lines:id,voucher_id,method,amount'])->where('project_id', $this->projectId($request));
        if ($request->filled('direction')) $q->where('direction', $request->direction);
        if ($request->filled('account_id')) $q->where('accounting_account_id', $request->account_id);
        if ($request->filled('date_from')) $q->where('date', '>=', $request->date_from);
        if ($request->filled('date_to')) $q->where('date', '<=', $request->date_to);
        if ($request->filled('tag')) $q->whereJsonContains('tags', $request->tag);
        if ($request->filled('search')) {
            $s = mb_strtolower($request->search);
            $q->where(fn($w) => $w->whereRaw('LOWER(no) LIKE ?', ["%{$s}%"])->orWhereRaw('LOWER(description) LIKE ?', ["%{$s}%"])
                ->orWhereHas('account', fn($a) => $a->whereRaw('LOWER(name) LIKE ?', ["%{$s}%"])));
        }
        $sum = (clone $q)->get(['direction', 'total']);
        $page = $q->orderByDesc('date')->orderByDesc('id')->paginate($this->perPage($request, 50, 500));
        return response()->json(array_merge($page->toArray(), ['summary' => [
            'receipts' => round($sum->where('direction', 'receipt')->sum('total'), 2),
            'payments' => round($sum->where('direction', 'payment')->sum('total'), 2),
        ]]));
    }

    public function show(Request $request, int $id)
    {
        return response()->json(['data' => $this->find($request, $id)->load(self::RELATIONS)]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $v = $this->service->create((int) $this->projectId($request), $data, $request->user()->id);
        return response()->json(['message' => "Fiş {$v->no} kaydedildi.", 'data' => $v->load(self::RELATIONS)], 201);
    }

    public function update(Request $request, int $id)
    {
        $voucher = $this->find($request, $id);
        $data = $request->validate($this->rules());
        $v = $this->service->update($voucher, $data, $request->user()->id);
        return response()->json(['message' => "Fiş {$v->no} güncellendi.", 'data' => $v->load(self::RELATIONS)]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->service->delete($this->find($request, $id));
        return response()->json(['message' => 'Fiş ve tüm etkileri geri alındı.']);
    }

    /** Tahsilat makbuzu / ödeme fişi PDF */
    public function pdf(Request $request, int $id)
    {
        $v = $this->find($request, $id)->load(array_merge(self::RELATIONS, ['project']));
        $html = view('pdf.voucher', ['v' => $v, 'methods' => VoucherLine::METHODS])->render();
        return Pdf::loadHTML($html)->setPaper('a5', 'landscape')->stream("fis-{$v->no}.pdf");
    }

    /** Ciro edilebilecek müşteri çekleri (portföy) */
    public function portfolioChecks(Request $request)
    {
        $checks = Check::where('project_id', $this->projectId($request))->where('type', 'received')->where('status', 'pending')
            ->orderBy('due_date')->get(['id', 'check_no', 'document_type', 'amount', 'due_date', 'bank_name', 'counterparty']);
        return response()->json(['data' => $checks]);
    }

    private function rules(): array
    {
        return [
            'accounting_account_id'     => 'required|integer',
            'direction'                 => 'required|in:receipt,payment',
            'date'                      => 'required|date',
            'description'               => 'nullable|string|max:255',
            'tags'                      => 'nullable|array',
            'tags.*'                    => 'string|max:40',
            'lines'                     => 'required|array|min:1|max:50',
            'lines.*.method'            => 'required|in:' . implode(',', array_keys(VoucherLine::METHODS)),
            'lines.*.amount'            => 'nullable|numeric|min:0',
            'lines.*.finance_account_id'=> 'nullable|integer',
            'lines.*.check_id'          => 'nullable|integer',
            'lines.*.check_no'          => 'nullable|string|max:100',
            'lines.*.bank_name'         => 'nullable|string|max:255',
            'lines.*.due_date'          => 'nullable|date',
            'lines.*.unit_id'           => 'nullable|integer',
            'lines.*.create_invoice'    => 'nullable|boolean',
            'lines.*.kdv_rate'          => 'nullable|numeric|in:0,1,8,10,18,20',
            'lines.*.description'       => 'nullable|string|max:255',
            'auto_allocate'             => 'nullable|boolean',
            'allocations'               => 'nullable|array',
            'allocations.*.invoice_id'  => 'nullable|integer',
            'allocations.*.installment_id' => 'nullable|integer',
            'allocations.*.amount'      => 'required_with:allocations|numeric|min:0',
        ];
    }

    private function find(Request $request, int $id): Voucher
    {
        return Voucher::where('project_id', $this->projectId($request))->findOrFail($id);
    }
}
