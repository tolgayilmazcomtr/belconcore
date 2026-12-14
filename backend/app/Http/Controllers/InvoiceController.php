<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\AccountingAccount;
use App\Services\Accounting\InvoiceCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Faturalar (satış / alış, normal / iade). Satır bazında iskonto, KDV, tevkifat; fatura bazında stopaj; döviz kuru;
 * etiketler; belge eki. Cari hareketi LedgerObserver ile otomatik oluşur, ödenen/kalan fiş dağıtımlarıyla hesaplanır.
 */
class InvoiceController extends Controller
{
    private const RELATIONS = ['account:id,name,type,tax_number,phone,payment_term_days', 'items.costItem:id,name,category', 'costItem:id,name,category'];

    public function index(Request $request)
    {
        $projectId = $this->projectId($request);
        $query = Invoice::with(['account:id,name,type'])->where('project_id', $projectId);

        if ($request->filled('type')) $query->where('type', $request->type);
        if ($request->filled('kind')) $query->where('kind', $request->kind);
        if ($request->filled('status') && $request->status !== 'all') {
            match ($request->status) {
                'open'    => $query->whereNotIn('status', ['paid', 'cancelled'])->where('remaining', '>', 0),
                'overdue' => $query->whereNotIn('status', ['paid', 'cancelled'])->where('remaining', '>', 0)->whereNotNull('due_date')->where('due_date', '<', now()->toDateString()),
                default   => $query->where('status', $request->status),
            };
        }
        if ($request->filled('account_id')) $query->where('account_id', $request->account_id);
        if ($request->filled('cost_item_id')) $query->where('cost_item_id', $request->cost_item_id);
        if ($request->filled('date_from')) $query->where('date', '>=', $request->date_from);
        if ($request->filled('date_to'))   $query->where('date', '<=', $request->date_to);
        if ($request->filled('tag')) $query->whereJsonContains('tags', $request->tag);
        if ($request->filled('search')) {
            $s = mb_strtolower($request->search);
            $query->where(function ($q) use ($s) {
                $q->whereRaw('LOWER(invoice_no) LIKE ?', ["%{$s}%"])
                  ->orWhereRaw('LOWER(description) LIKE ?', ["%{$s}%"])
                  ->orWhereHas('account', fn($aq) => $aq->whereRaw('LOWER(name) LIKE ?', ["%{$s}%"]));
            });
        }

        // Liste toplamları (iptaller hariç, TL karşılığı)
        $sumQ = (clone $query)->where('status', '!=', 'cancelled')->get(['total', 'remaining', 'fx_rate', 'kind', 'tax_total', 'due_date', 'status']);
        $sign = fn($i) => $i->kind === 'return' ? -1 : 1;
        $summary = [
            'count'     => $sumQ->count(),
            'total'     => round($sumQ->sum(fn($i) => $sign($i) * $i->total * ($i->fx_rate ?: 1)), 2),
            'tax_total' => round($sumQ->sum(fn($i) => $sign($i) * $i->tax_total * ($i->fx_rate ?: 1)), 2),
            'remaining' => round($sumQ->sum(fn($i) => $sign($i) * $i->remaining * ($i->fx_rate ?: 1)), 2),
            'overdue'   => round($sumQ->filter(fn($i) => $i->due_date && $i->due_date->lt(now()->startOfDay()) && $i->remaining > 0)->sum(fn($i) => $i->remaining * ($i->fx_rate ?: 1)), 2),
        ];

        $perPage = min((int) ($request->per_page ?? 50), 1000);
        $invoices = $query->orderByDesc('date')->orderByDesc('id')->paginate($perPage);
        return response()->json(array_merge($invoices->toArray(), ['summary' => $summary]));
    }

    public function store(Request $request)
    {
        $v = $request->validate($this->rules(true));
        $projectId = (int) $v['active_project_id'];
        $this->assertAccount($projectId, $v['account_id'] ?? null);

        $invoice = DB::transaction(function () use ($v, $projectId) {
            $calc = InvoiceCalculator::compute($v['items'], (float) ($v['stopaj_rate'] ?? 0));
            $invoice = Invoice::create($this->header($v, $calc) + [
                'project_id' => $projectId,
                'type'       => $v['type'],
                'kind'       => $v['kind'] ?? 'normal',
                'paid_amount'=> 0,
                'remaining'  => $calc['total'],
                'status'     => !empty($v['draft']) ? 'draft' : 'sent',
            ]);
            $this->saveItems($invoice, $v['items'], $calc);
            return $invoice;
        });

        return response()->json(['message' => 'Fatura kaydedildi.', 'data' => $invoice->fresh(self::RELATIONS)], 201);
    }

    public function show(Request $request, string $id)
    {
        $invoice = $this->find($request, $id)->load(array_merge(self::RELATIONS, ['payments.creator', 'allocations.voucher:id,no,date,direction']));
        return response()->json(['data' => $invoice]);
    }

    public function update(Request $request, string $id)
    {
        $invoice = $this->find($request, $id);
        $v = $request->validate($this->rules(false));
        if (array_key_exists('account_id', $v)) $this->assertAccount($invoice->project_id, $v['account_id']);

        DB::transaction(function () use ($invoice, $v) {
            if (!empty($v['items'])) {
                $calc = InvoiceCalculator::compute($v['items'], (float) ($v['stopaj_rate'] ?? $invoice->stopaj_rate));
                if ($calc['total'] + 0.009 < (float) $invoice->paid_amount) {
                    abort(422, 'Yeni fatura toplamı, faturaya yapılmış ödemelerin altında kalıyor. Önce ödemeleri düzenleyin.');
                }
                $invoice->fill($this->header($v + $invoice->only(['account_id', 'invoice_no', 'date', 'due_date', 'description', 'category', 'cost_item_id', 'currency', 'fx_rate', 'document_type', 'notes', 'tags']), $calc));
                $invoice->items()->delete();
                $this->saveItems($invoice, $v['items'], $calc);
            } else {
                $invoice->fill(collect($v)->only(['account_id', 'invoice_no', 'date', 'due_date', 'description', 'category', 'cost_item_id', 'document_type', 'notes', 'tags', 'fx_rate'])->all());
            }
            if (isset($v['status']) && in_array($v['status'], ['draft', 'sent'], true) && (float) $invoice->paid_amount <= 0) {
                $invoice->status = $v['status'];
            }
            $invoice->save();
            $invoice->recalcPaid();
        });

        return response()->json(['message' => 'Fatura güncellendi.', 'data' => $invoice->fresh(self::RELATIONS)]);
    }

    /** Fatura iptali: cari hareketi kalkar; ödemesi olan fatura iptal edilemez */
    public function cancel(Request $request, string $id)
    {
        $invoice = $this->find($request, $id);
        abort_if((float) $invoice->paid_amount > 0, 422, 'Ödemesi / tahsilatı olan fatura iptal edilemez. Önce ilgili fişi silin.');
        $invoice->update(['status' => 'cancelled']);
        return response()->json(['message' => 'Fatura iptal edildi.', 'data' => $invoice->fresh(self::RELATIONS)]);
    }

    public function destroy(Request $request, string $id)
    {
        $invoice = $this->find($request, $id);
        abort_if((float) $invoice->paid_amount > 0, 422, 'Ödemesi / tahsilatı olan fatura silinemez. Önce ilgili ödemeleri silin.');
        abort_if($invoice->allocations()->where('role', 'offset')->exists(), 422, 'Barter faturası ödeme fişinden silinir.');
        if ($invoice->attachment_path) Storage::disk('public')->delete($invoice->attachment_path);
        $invoice->delete();
        return response()->json(['message' => 'Fatura silindi.']);
    }

    /** Fatura görseli / PDF eki (tek dosya, 10 MB) */
    public function uploadAttachment(Request $request, string $id)
    {
        $invoice = $this->find($request, $id);
        $request->validate(['file' => 'required|file|mimes:pdf,jpg,jpeg,png,xml|max:10240']);
        if ($invoice->attachment_path) Storage::disk('public')->delete($invoice->attachment_path);
        $file = $request->file('file');
        $invoice->forceFill([
            'attachment_path' => $file->store("invoices/{$invoice->project_id}", 'public'),
            'attachment_name' => $file->getClientOriginalName(),
        ])->saveQuietly();
        return response()->json(['data' => ['attachment_url' => Storage::url($invoice->attachment_path), 'attachment_name' => $invoice->attachment_name]]);
    }

    public function deleteAttachment(Request $request, string $id)
    {
        $invoice = $this->find($request, $id);
        if ($invoice->attachment_path) Storage::disk('public')->delete($invoice->attachment_path);
        $invoice->forceFill(['attachment_path' => null, 'attachment_name' => null])->saveQuietly();
        return response()->noContent();
    }

    /** Önceki fatura satırlarından açıklama önerileri (otomatik tamamlama) */
    public function itemSuggestions(Request $request)
    {
        $q = mb_strtolower((string) $request->query('q', ''));
        $rows = InvoiceItem::query()->whereIn('invoice_id', Invoice::where('project_id', $this->projectId($request))->where('type', $request->query('type', 'purchase'))->select('id'))
            ->when($q !== '', fn($w) => $w->whereRaw('LOWER(description) LIKE ?', ["%{$q}%"]))
            ->orderByDesc('id')->limit(200)->get(['description', 'unit', 'unit_price', 'tax_rate', 'tevkifat_rate', 'cost_item_id'])
            ->unique('description')->take(15)->values();
        return response()->json(['data' => $rows]);
    }

    // ── Yardımcılar ──

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'active_project_id'   => ($creating ? 'required' : 'nullable') . '|exists:projects,id',
            'account_id'          => 'nullable|exists:accounting_accounts,id',
            'type'                => "{$req}|in:sales,purchase",
            'kind'                => 'nullable|in:normal,return',
            'invoice_no'          => 'nullable|string|max:100',
            'date'                => "{$req}|date",
            'due_date'            => 'nullable|date',
            'description'         => 'nullable|string',
            'category'            => 'nullable|string|max:100',
            'cost_item_id'        => 'nullable|exists:cost_items,id',
            'currency'            => 'nullable|string|in:TRY,USD,EUR,GBP',
            'fx_rate'             => 'nullable|numeric|min:0.000001',
            'document_type'       => 'nullable|in:paper,e-invoice,e-archive',
            'stopaj_rate'         => 'nullable|numeric|min:0|max:1',
            'tags'                => 'nullable|array',
            'tags.*'              => 'string|max:40',
            'notes'               => 'nullable|string',
            'status'              => 'nullable|in:draft,sent',
            'draft'               => 'nullable|boolean',
            'items'               => ($creating ? 'required' : 'sometimes') . '|array|min:1',
            'items.*.description' => 'required_with:items|string|max:500',
            'items.*.quantity'    => 'required_with:items|numeric|min:0',
            'items.*.unit'        => 'nullable|string|max:20',
            'items.*.unit_price'  => 'required_with:items|numeric|min:0',
            'items.*.tax_rate'    => 'required_with:items|numeric|in:0,1,8,10,18,20',
            'items.*.discount_rate' => 'nullable|numeric|min:0|max:100',
            'items.*.tevkifat_rate' => 'nullable|numeric|min:0|max:1',
            'items.*.cost_item_id'  => 'nullable|exists:cost_items,id',
        ];
    }

    private function header(array $v, array $calc): array
    {
        $currency = $v['currency'] ?? 'TRY';
        return [
            'account_id'     => $v['account_id'] ?? null,
            'invoice_no'     => $v['invoice_no'] ?? null,
            'date'           => $v['date'],
            'due_date'       => $v['due_date'] ?? null,
            'description'    => $v['description'] ?? null,
            'category'       => $v['category'] ?? null,
            'cost_item_id'   => $v['cost_item_id'] ?? null,
            'currency'       => $currency,
            'fx_rate'        => $currency === 'TRY' ? 1 : (float) ($v['fx_rate'] ?? 1),
            'document_type'  => $v['document_type'] ?? 'paper',
            'notes'          => $v['notes'] ?? null,
            'tags'           => $v['tags'] ?? null,
            'stopaj_rate'    => (float) ($v['stopaj_rate'] ?? 0),
            'subtotal'       => $calc['subtotal'],
            'discount_total' => $calc['discount_total'],
            'tax_total'      => $calc['tax_total'],
            'tevkifat_total' => $calc['tevkifat_total'],
            'stopaj_amount'  => $calc['stopaj_amount'],
            'total'          => $calc['total'],
        ];
    }

    private function saveItems(Invoice $invoice, array $items, array $calc): void
    {
        foreach (array_values($items) as $i => $item) {
            InvoiceItem::create([
                'invoice_id'    => $invoice->id,
                'description'   => $item['description'],
                'quantity'      => $item['quantity'],
                'unit'          => $item['unit'] ?? 'Adet',
                'unit_price'    => $item['unit_price'],
                'tax_rate'      => $item['tax_rate'],
                'discount_rate' => $item['discount_rate'] ?? 0,
                'tevkifat_rate' => $item['tevkifat_rate'] ?? 0,
                'cost_item_id'  => $item['cost_item_id'] ?? null,
                'sort_order'    => $i,
            ] + $calc['lines'][$i]);
        }
    }

    private function assertAccount(int $projectId, $accountId): void
    {
        if ($accountId && !AccountingAccount::where('project_id', $projectId)->whereKey($accountId)->exists()) {
            abort(422, 'Seçilen cari bu projeye ait değil.');
        }
    }

    private function find(Request $request, string $id): Invoice
    {
        return Invoice::where('project_id', $this->projectId($request))->findOrFail($id);
    }

    public function generatePdf(Request $request, string $id)
    {
        // Support token via query string for direct browser downloads
        if ($request->query('token')) {
            $user = \Laravel\Sanctum\PersonalAccessToken::findToken($request->query('token'))?->tokenable;
            if (!$user) return response()->json(['message' => 'Unauthorized'], 401);
            auth()->setUser($user);
        }

        $invoice = Invoice::with(['account', 'items', 'payments', 'project', 'allocations.voucher'])->findOrFail($id);
        $u = auth()->user();
        abort_unless($u && ($u->hasRole('Admin') || $u->projects()->where('projects.id', $invoice->project_id)->exists()), 403);

        $typeLabel = ($invoice->type === 'sales' ? 'SATIŞ' : 'ALIŞ') . ($invoice->kind === 'return' ? ' İADE' : '') . ' FATURASI';
        $statusLabels = ['draft' => 'Taslak', 'sent' => 'Gönderildi', 'paid' => 'Ödendi', 'partial' => 'Kısmi Ödeme', 'cancelled' => 'İptal'];
        $methodLabels = ['cash' => 'Nakit', 'bank' => 'Banka', 'check' => 'Çek', 'credit_card' => 'Kredi Kartı', 'other' => 'Diğer'];
        $statusLabel = $statusLabels[$invoice->status] ?? $invoice->status;

        $html = view('pdf.invoice', compact('invoice', 'typeLabel', 'statusLabel', 'methodLabels'))->render();

        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'portrait');
        $filename = 'fatura-' . ($invoice->invoice_no ?? $invoice->id) . '.pdf';

        return $pdf->download($filename);
    }
}
