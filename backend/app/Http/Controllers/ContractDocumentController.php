<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ContractRevision;
use App\Models\ContractTemplate;
use App\Models\Setting;
use App\Services\Contracts\ContractComposer;
use App\Services\Contracts\ContractVariables;
use App\Services\Contracts\HtmlSanitizer;
use App\Services\Contracts\TemplateLibrary;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sözleşme modülü: şablonlar, sihirbazla oluşturma, metin düzenleme, revizyon ve PDF/Word çıktısı.
 */
class ContractDocumentController extends Controller
{
    public function __construct(private ContractComposer $composer) {}

    private function contract(Request $r, int $id): Contract
    {
        return Contract::where('project_id', $this->projectId($r))->findOrFail($id);
    }

    private function tpl(Request $r, int $id): ContractTemplate
    {
        return ContractTemplate::visibleTo($this->projectId($r))->findOrFail($id);
    }

    // ─── Şablonlar ───────────────────────────────────────────────────────────

    public function templates(Request $request)
    {
        $q = ContractTemplate::visibleTo($this->projectId($request))->withCount('contracts')->orderByDesc('is_system')->orderBy('type')->orderBy('name');
        if ($request->filled('type')) $q->where('type', $request->query('type'));
        if (!$request->boolean('all')) $q->where('is_active', true);
        return response()->json(['data' => $q->get()->makeHidden('body'), 'types' => ContractTemplate::TYPES]);
    }

    public function showTemplate(Request $request, int $id)
    {
        return response()->json(['data' => $this->tpl($request, $id)]);
    }

    private function templateRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';
        return [
            'name' => "$req|string|max:255", 'type' => "$req|in:" . implode(',', array_keys(ContractTemplate::TYPES)),
            'category' => 'nullable|string|max:100', 'description' => 'nullable|string|max:2000', 'body' => "$req|string",
            'fields' => 'nullable|array', 'fields.*.key' => 'required_with:fields|string|max:60|regex:/^[a-z0-9_]+$/',
            'fields.*.label' => 'required_with:fields|string|max:150', 'fields.*.type' => 'nullable|in:text,textarea,money,number,percent,date',
            'fields.*.default' => 'nullable|string', 'fields.*.help' => 'nullable|string|max:300',
            'is_active' => 'sometimes|boolean', 'shared' => 'sometimes|boolean',
        ];
    }

    public function storeTemplate(Request $request)
    {
        $d = $request->validate($this->templateRules(true));
        $t = ContractTemplate::create([
            ...collect($d)->except('shared')->all(),
            'body' => HtmlSanitizer::clean($d['body']),
            'project_id' => ($d['shared'] ?? true) ? null : $this->projectId($request),
            'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
        ]);
        return response()->json(['data' => $t, 'message' => 'Şablon oluşturuldu.'], 201);
    }

    public function updateTemplate(Request $request, int $id)
    {
        $t = $this->tpl($request, $id);
        $d = $request->validate($this->templateRules(false));
        if (isset($d['body'])) $d['body'] = HtmlSanitizer::clean($d['body']);
        unset($d['shared']);
        $t->fill($d);
        if ($t->isDirty('body') || $t->isDirty('fields')) $t->version++;
        $t->updated_by = $request->user()->id;
        $t->save();
        return response()->json(['data' => $t, 'message' => 'Şablon kaydedildi.']);
    }

    public function destroyTemplate(Request $request, int $id)
    {
        $t = $this->tpl($request, $id);
        if ($t->is_system) return response()->json(['message' => 'Sistem şablonu silinemez; pasife alabilir veya kopyalayabilirsiniz.'], 422);
        $t->delete();
        return response()->json(['message' => 'Şablon silindi.']);
    }

    public function duplicateTemplate(Request $request, int $id)
    {
        $t = $this->tpl($request, $id);
        $copy = $t->replicate(['slug', 'is_system', 'contracts_count']);
        $copy->fill(['name' => $t->name . ' (kopya)', 'is_system' => false, 'slug' => null, 'version' => 1,
            'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $copy->save();
        return response()->json(['data' => $copy, 'message' => 'Şablon kopyalandı.'], 201);
    }

    public function resetTemplate(Request $request, int $id)
    {
        $t = $this->tpl($request, $id);
        $meta = TemplateLibrary::all()[$t->slug] ?? null;
        if (!$t->is_system || !$meta) return response()->json(['message' => 'Yalnızca sistem şablonları varsayılana döndürülebilir.'], 422);
        $t->update(['body' => TemplateLibrary::body($t->slug), 'fields' => $meta['fields'], 'name' => $meta['name'], 'description' => $meta['description'], 'updated_by' => null, 'version' => $t->version + 1]);
        return response()->json(['data' => $t, 'message' => 'Şablon varsayılan metne döndürüldü.']);
    }

    /** Değişken kataloğu (editör kenar çubuğu) */
    public function variables()
    {
        $groups = [];
        foreach (ContractVariables::CATALOG as $g => $items) {
            $groups[] = ['group' => $g, 'items' => collect($items)->map(fn($v, $k) => ['key' => $k, 'label' => $v[0], 'sample' => $v[1]])->values()];
        }
        return response()->json(['data' => $groups, 'methods' => ContractVariables::METHODS]);
    }

    /** Şablon editörü önizlemesi: örnek veya gerçek proje ayarlarıyla */
    public function previewTemplate(Request $request)
    {
        $d = $request->validate(['body' => 'required|string', 'fields' => 'nullable|array']);
        $vars = ContractVariables::samples();
        $real = ContractVariables::build($this->projectId($request), ['fields' => []]);
        foreach ($real as $k => $v) if ((str_starts_with($k, 'firma.') || str_starts_with($k, 'proje.')) && $v) $vars[$k] = $v;
        foreach ((array) ($d['fields'] ?? []) as $f) {
            if (empty($f['key'])) continue;
            $val = (string) ($f['default'] ?? '');
            if (str_contains($val, "\n")) { $vars['alan.' . $f['key']] = ContractVariables::paragraphs($val); $vars['__raw'][] = 'alan.' . $f['key']; }
            else $vars['alan.' . $f['key']] = $val !== '' ? $val : null;
        }
        $missing = [];
        $html = ContractVariables::render(HtmlSanitizer::clean($d['body']), $vars, $missing);
        return response()->json(['data' => ['html' => $html, 'missing' => array_values($missing)]]);
    }

    // ─── Sözleşme ayarları (firma/proje bilgileri) ───────────────────────────

    public function settings(Request $request)
    {
        return response()->json(['data' => ContractVariables::settings($this->projectId($request))]);
    }

    public function updateSettings(Request $request)
    {
        $keys = ['firma_unvan', 'firma_adres', 'firma_vergi_dairesi', 'firma_vergi_no', 'firma_telefon', 'firma_eposta', 'yetkili', 'yetki_belge_no', 'firma_iban',
            'proje_konum', 'ada_parsel', 'proje_tanim', 'ruhsat_no', 'ruhsat_tarihi', 'teslim_tarihi', 'mahkeme', 'tapu_mudurlugu'];
        $d = $request->validate(collect($keys)->mapWithKeys(fn($k) => [$k => 'nullable|string|max:500'])->all());
        Setting::put(ContractVariables::SETTINGS_KEY, collect($d)->only($keys)->all(), $this->projectId($request));
        return response()->json(['data' => ContractVariables::settings($this->projectId($request)), 'message' => 'Sözleşme bilgileri kaydedildi.']);
    }

    // ─── Sihirbaz ────────────────────────────────────────────────────────────

    private function composeRules(): array
    {
        return [
            'template_id' => 'nullable|integer', 'title' => 'nullable|string|max:255', 'status' => 'nullable|in:draft,active,completed,cancelled',
            'contract_date' => 'nullable|date', 'start_date' => 'nullable|date', 'end_date' => 'nullable|date',
            'customer_id' => 'nullable|integer', 'accounting_account_id' => 'nullable|integer', 'unit_id' => 'nullable|integer', 'cost_item_id' => 'nullable|integer',
            'total_value' => 'nullable|numeric|min:0', 'description' => 'nullable|string', 'tags' => 'nullable|array', 'mark_unit' => 'nullable|boolean',
            'party' => 'nullable|array', 'parties' => 'nullable|array|max:50', 'unit_overrides' => 'nullable|array', 'fields' => 'nullable|array',
            'payment_plan' => 'nullable|array|max:240', 'payment_plan.*.amount' => 'nullable|numeric|min:0', 'payment_plan.*.date' => 'nullable|date',
            'payment_plan.*.label' => 'nullable|string|max:255', 'payment_plan.*.method' => 'nullable|string|max:20', 'payment_plan.*.status' => 'nullable|in:paid,pending',
            'barter_units' => 'nullable|array|max:50', 'distribution' => 'nullable|array|max:500',
        ];
    }

    private function checkRefs(Request $r, array $d): void
    {
        $pid = $this->projectId($r);
        foreach (['customer_id' => \App\Models\Customer::class, 'accounting_account_id' => \App\Models\AccountingAccount::class, 'unit_id' => \App\Models\Unit::class] as $k => $cls) {
            if (!empty($d[$k]) && !$cls::where('project_id', $pid)->whereKey($d[$k])->exists()) abort(422, 'Seçilen kayıt bu projeye ait değil.');
        }
    }

    public function composePreview(Request $request)
    {
        $d = $request->validate($this->composeRules() + ['body' => 'nullable|string', 'contract_id' => 'nullable|integer']);
        $this->checkRefs($request, $d);
        $existing = !empty($d['contract_id']) ? $this->contract($request, (int) $d['contract_id']) : null;
        return response()->json(['data' => $this->composer->preview($this->projectId($request), $d, $existing)]);
    }

    public function compose(Request $request)
    {
        $d = $request->validate($this->composeRules() + ['template_id' => 'required|integer']);
        $this->checkRefs($request, $d);
        $c = $this->composer->save($this->projectId($request), $d, $request->user()->id);
        return response()->json(['data' => $c, 'message' => "Sözleşme {$c->contract_no} oluşturuldu."], 201);
    }

    public function recompose(Request $request, int $id)
    {
        $c = $this->contract($request, $id);
        $d = $request->validate($this->composeRules());
        $this->checkRefs($request, $d);
        $c = $this->composer->save($this->projectId($request), $d, $request->user()->id, $c);
        return response()->json(['data' => $c, 'message' => 'Sözleşme güncellendi.']);
    }

    // ─── Sözleşme metni ──────────────────────────────────────────────────────

    public function show(Request $request, int $id)
    {
        $c = $this->contract($request, $id)->load(['installments', 'accountingAccount:id,name,type,phone', 'customer:id,first_name,last_name,company_name,type,phone',
            'unit.block:id,name,code', 'template:id,name,type,version,fields', 'creator:id,name']);
        $c->paid_amount = round($c->installments->sum('paid_amount'), 2);
        $c->revision_count = ContractRevision::where('contract_id', $c->id)->count();
        return response()->json(['data' => $c]);
    }

    public function updateBody(Request $request, int $id)
    {
        $c = $this->contract($request, $id);
        $d = $request->validate(['body' => 'required|string', 'note' => 'nullable|string|max:255']);
        $this->composer->updateBody($c, $d['body'], $d['note'] ?? null, $request->user()->id);
        return response()->json(['data' => ['body' => $c->body], 'message' => 'Metin kaydedildi.']);
    }

    public function status(Request $request, int $id)
    {
        $c = $this->contract($request, $id);
        $d = $request->validate(['status' => 'required|in:draft,active,completed,cancelled', 'signed_at' => 'nullable|date']);
        $this->composer->setStatus($c, $d['status'], $d['signed_at'] ?? null);
        return response()->json(['data' => $c->fresh(), 'message' => 'Durum güncellendi.']);
    }

    public function revisions(Request $request, int $id)
    {
        $c = $this->contract($request, $id);
        return response()->json(['data' => $c->revisions()->with('creator:id,name')->get()]);
    }

    public function restoreRevision(Request $request, int $id, int $revisionId)
    {
        $c = $this->contract($request, $id);
        $rev = ContractRevision::where('contract_id', $c->id)->findOrFail($revisionId);
        $this->composer->updateBody($c, $rev->body, 'Revizyon geri yüklenmeden önceki metin', $request->user()->id);
        return response()->json(['data' => ['body' => $c->body], 'message' => 'Revizyon geri yüklendi.']);
    }

    public function duplicate(Request $request, int $id)
    {
        $c = $this->contract($request, $id);
        $vars = (array) $c->variables;
        $vars['status'] = 'draft';
        $vars['title'] = null;
        $vars['template_id'] = $c->template_id;
        if ($c->type === 'customer_sale') { unset($vars['unit_id'], $vars['customer_id'], $vars['party']); }
        return response()->json(['data' => $vars]);
    }

    // ─── Çıktılar ────────────────────────────────────────────────────────────

    private function fileName(Contract $c, string $ext): string
    {
        return Str::slug(($c->contract_no ?: 'sozlesme') . '-' . Str::limit($c->title, 60, '')) . '.' . $ext;
    }

    public function pdf(Request $request, int $id)
    {
        $c = $this->contract($request, $id)->load('project');
        $html = view('pdf.contract', ['c' => $c, 'body' => $c->body ?: '<p>Bu sözleşmenin metni yok.</p>', 'draft' => $c->status === 'draft'])->render();
        $pdf = Pdf::loadHTML($html)->setPaper('a4');
        $pdf->render();
        $dom = $pdf->getDomPDF();
        $canvas = $dom->getCanvas();
        $font = $dom->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 118, $canvas->get_height() - 47, 'Sayfa {PAGE_NUM} / {PAGE_COUNT}', $font, 7, [0.39, 0.45, 0.55]);
        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $this->fileName($c, 'pdf') . '"',
        ]);
    }

    /** Word (.doc) — Word, LibreOffice ve Google Dokümanlar'da düzenlenebilir HTML belgesi */
    public function word(Request $request, int $id)
    {
        $c = $this->contract($request, $id)->load('project');
        $html = view('pdf.contract_word', ['c' => $c, 'body' => $c->body ?: ''])->render();
        return response("\xEF\xBB\xBF" . $html, 200, [
            'Content-Type' => 'application/msword; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $this->fileName($c, 'doc') . '"',
        ]);
    }
}
