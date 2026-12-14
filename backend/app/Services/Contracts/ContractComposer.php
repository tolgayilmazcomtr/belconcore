<?php

namespace App\Services\Contracts;

use App\Models\Contract;
use App\Models\ContractInstallment;
use App\Models\ContractRevision;
use App\Models\ContractTemplate;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Şablon + sihirbaz verisinden sözleşme üretir.
 * - Metin, kayıt anındaki değerlerle sabitlenir (body); sonradan elle düzenlenebilir, her değişiklik revizyon olarak saklanır.
 * - Ödeme planı sözleşme taksitlerine, satış sözleşmesinde seçilen daire satış durumuna yansır.
 */
class ContractComposer
{
    public const PAYMENT_TYPE_MAP = ['cash' => 'cash', 'bank' => 'bank', 'check' => 'check', 'note' => 'check', 'apartment' => 'apartment',
        'vehicle' => 'other', 'credit' => 'bank', 'other' => 'other'];

    public function template(int $projectId, ?int $id): ?ContractTemplate
    {
        return $id ? ContractTemplate::visibleTo($projectId)->find($id) : null;
    }

    /** Şablon alanlarının varsayılanlarını ve sözleşme tarihini eksikse doldurur */
    public function withDefaults(array $d, ?ContractTemplate $tpl): array
    {
        $d['contract_date'] = $d['contract_date'] ?? now()->toDateString();
        $f = (array) ($d['fields'] ?? []);
        foreach ((array) ($tpl?->fields ?? []) as $def) {
            $k = $def['key'] ?? null;
            if ($k && (!array_key_exists($k, $f) || $f[$k] === null) && ($def['default'] ?? '') !== '') $f[$k] = $def['default'];
        }
        $d['fields'] = $f;
        return $d;
    }

    /** @return array{html:string, missing:array} */
    public function preview(int $projectId, array $d, ?Contract $existing = null): array
    {
        $tpl = $this->template($projectId, $d['template_id'] ?? null) ?? $existing?->template;
        $d = $this->withDefaults($d, $tpl);
        $body = $d['body'] ?? $tpl?->body ?? '';
        $type = $d['type'] ?? $tpl?->type ?? $existing?->type ?? 'other';
        $vars = ContractVariables::build($projectId, $d, $existing?->contract_no ?? $this->nextNo($projectId, true), $type);
        $missing = [];
        $html = ContractVariables::render(HtmlSanitizer::clean($body), $vars, $missing);
        return ['html' => $html, 'missing' => $missing];
    }

    public function nextNo(int $projectId, bool $peek = false): string
    {
        $year = now()->format('Y');
        $last = Contract::where('project_id', $projectId)->where('contract_no', 'like', "SZ-$year-%")->orderByDesc('contract_no')->value('contract_no');
        $n = $last ? ((int) substr($last, -4)) + 1 : 1;
        return sprintf('SZ-%s-%04d', $year, $n);
    }

    public function save(int $projectId, array $d, int $userId, ?Contract $contract = null): Contract
    {
        $tpl = $this->template($projectId, $d['template_id'] ?? null);
        if (!$tpl && !$contract) throw ValidationException::withMessages(['template_id' => 'Şablon seçin.']);
        $type = $d['type'] ?? $tpl?->type ?? $contract?->type ?? 'other';
        $d = $this->withDefaults($d, $tpl ?? $contract?->template);

        return DB::transaction(function () use ($projectId, $d, $userId, $contract, $tpl, $type) {
            $isNew = !$contract;
            $contract ??= new Contract(['project_id' => $projectId, 'created_by' => $userId, 'contract_no' => $this->nextNo($projectId)]);
            $oldUnitId = $contract->unit_id;
            $oldStatus = $contract->status;

            $vars = ContractVariables::build($projectId, $d, $contract->contract_no, $type);
            $missing = [];
            $source = $tpl?->body ?? $contract->template?->body ?? '';
            $body = HtmlSanitizer::clean(ContractVariables::render(HtmlSanitizer::clean($source), $vars, $missing, true));

            $counterparty = match ($type) {
                'customer_sale' => $vars['alici.ad_soyad'],
                'land_share' => collect($d['parties'] ?? [])->pluck('ad_soyad')->filter()->implode(', ') ?: null,
                default => $vars['cari.unvan'] ?: $vars['alici.ad_soyad'],
            };
            $title = trim((string) ($d['title'] ?? '')) ?: trim(($tpl?->name ?? 'Sözleşme') . ($counterparty ? ' — ' . $counterparty : '') . ($vars['daire.kod'] && $type === 'customer_sale' ? ' (' . $vars['daire.kod'] . ')' : ''));

            if (!$isNew && $contract->body && $contract->body !== $body) {
                ContractRevision::create(['contract_id' => $contract->id, 'body' => $contract->body, 'note' => 'Sihirbazla yeniden oluşturulmadan önceki metin', 'created_by' => $userId]);
            }

            $store = $d;
            unset($store['body']);
            $contract->fill([
                'type' => $type,
                'template_id' => $tpl?->id ?? $contract->template_id,
                'title' => mb_substr($title, 0, 255),
                'counterparty' => $counterparty ? mb_substr($counterparty, 0, 255) : null,
                'customer_id' => $d['customer_id'] ?? null,
                'accounting_account_id' => $d['accounting_account_id'] ?? null,
                'unit_id' => $d['unit_id'] ?? null,
                'cost_item_id' => $d['cost_item_id'] ?? $contract->cost_item_id,
                'total_value' => (float) ($d['total_value'] ?? 0),
                'contract_date' => $d['contract_date'] ?? now()->toDateString(),
                'start_date' => $d['start_date'] ?? null,
                'end_date' => $d['end_date'] ?? null,
                'status' => $d['status'] ?? $contract->status ?? 'draft',
                'description' => $d['description'] ?? $contract->description,
                'tags' => $d['tags'] ?? $contract->tags,
                'parties' => array_values(array_filter((array) ($d['parties'] ?? []), fn($r) => !empty($r['ad_soyad']))),
                'variables' => $store,
                'body' => $body,
            ]);
            if ($contract->status === 'active' && !$contract->signed_at) $contract->signed_at = $contract->contract_date;
            $contract->save();

            if (array_key_exists('payment_plan', $d)) $this->syncInstallments($contract, (array) $d['payment_plan'], $userId);
            $this->syncUnits($contract, $oldUnitId, $oldStatus, (bool) ($d['mark_unit'] ?? true));
            return $contract->fresh(['installments', 'accountingAccount', 'customer', 'unit.block', 'template']);
        });
    }

    /** Ödenmemiş ve faturalanmamış taksitleri plana göre yeniler; ödenmiş olanlara dokunmaz. */
    public function syncInstallments(Contract $c, array $plan, int $userId): void
    {
        $existing = $c->installments()->get();
        $invoiced = Invoice::whereIn('installment_id', $existing->pluck('id'))->pluck('installment_id')->all();
        foreach ($existing as $i) {
            if ($i->status !== 'paid' && (float) $i->paid_amount == 0.0 && !$i->finance_transaction_id && !in_array($i->id, $invoiced)) $i->delete();
        }
        $kept = $c->installments()->get();
        $no = (int) $kept->max('installment_no');
        foreach ($plan as $r) {
            $amount = (float) ($r['amount'] ?? 0);
            if ($amount <= 0 || empty($r['date'])) continue;
            $paid = ($r['status'] ?? '') === 'paid';
            $dup = $kept->first(fn($i) => abs((float) $i->amount - $amount) < 0.01 && $i->due_date?->toDateString() === substr($r['date'], 0, 10));
            if ($dup) continue;
            ContractInstallment::create([
                'contract_id' => $c->id, 'project_id' => $c->project_id, 'installment_no' => ++$no,
                'description' => mb_substr($r['label'] ?? ($no . '. ödeme'), 0, 255), 'amount' => $amount, 'due_date' => $r['date'],
                'payment_type' => self::PAYMENT_TYPE_MAP[$r['method'] ?? 'cash'] ?? 'other', 'unit_id' => $r['unit_id'] ?? null,
                'status' => $paid ? 'paid' : 'pending', 'paid_amount' => $paid ? $amount : 0, 'paid_date' => $paid ? $r['date'] : null,
                'notes' => $r['method'] ?? null, 'created_by' => $userId,
            ]);
        }
    }

    /**
     * Satış sözleşmesi: taslak → daire "rezerve", yürürlükte/tamamlandı → "satıldı" ve müşteri bağlanır; iptal → serbest.
     * Taşeron/tedarik barter daireleri: yürürlükte iken "rezerve" (sahibi cari). Başkasına bağlı daireye dokunulmaz.
     */
    public function syncUnits(Contract $c, ?int $oldUnitId, ?string $oldStatus, bool $mark = true): void
    {
        if (!$mark) return;
        if ($c->type === 'customer_sale') {
            if ($oldUnitId && $oldUnitId !== $c->unit_id) $this->release($oldUnitId, $c);
            if (!$c->unit_id) return;
            $u = Unit::where('project_id', $c->project_id)->find($c->unit_id);
            if (!$u) return;
            if ($c->status === 'cancelled') { $this->release($u->id, $c); return; }
            if ($u->customer_id && $c->customer_id && $u->customer_id !== $c->customer_id && $u->status === 'sold') {
                throw ValidationException::withMessages(['unit_id' => 'Bu daire başka bir müşteriye satılmış görünüyor.']);
            }
            $cust = $c->customer_id ? Customer::find($c->customer_id) : null;
            $u->update([
                'status' => $c->status === 'draft' ? ($u->status === 'sold' ? 'sold' : 'reserved') : 'sold',
                'customer_id' => $c->customer_id ?: $u->customer_id,
                'owner_name' => $c->counterparty ?: $u->owner_name,
                'owner_phone' => $cust?->phone ?: $u->owner_phone,
                'owner_note' => trim(($u->owner_note ? $u->owner_note . "\n" : '') . "Sözleşme {$c->contract_no}"),
            ]);
            return;
        }
        if (in_array($c->type, ['contractor', 'supplier', 'land_share'])) {
            $ids = collect($c->variables['barter_units'] ?? [])->pluck('unit_id')->filter()->all();
            if ($c->type === 'land_share') $ids = collect($c->variables['distribution'] ?? [])->filter(fn($r) => !empty($r['owner']) && !preg_match('/y[üu]klenici|firma/i', $r['owner']))->pluck('unit_id')->filter()->all();
            foreach (Unit::where('project_id', $c->project_id)->whereIn('id', $ids)->get() as $u) {
                if ($c->status === 'cancelled') {
                    if ($u->status === 'reserved' && str_contains((string) $u->owner_note, (string) $c->contract_no)) $u->update(['status' => 'available', 'owner_name' => null, 'owner_note' => null]);
                    continue;
                }
                if ($c->status === 'draft' || $u->status !== 'available') continue;
                $owner = $c->type === 'land_share' ? (collect($c->variables['distribution'] ?? [])->firstWhere('unit_id', $u->id)['owner'] ?? null) : $c->counterparty;
                $u->update(['status' => $c->type === 'land_share' ? 'not_for_sale' : 'reserved', 'owner_name' => $owner,
                    'owner_note' => ($c->type === 'land_share' ? 'Arsa sahibi payı' : 'Barter') . " — sözleşme {$c->contract_no}"]);
            }
        }
    }

    private function release(int $unitId, Contract $c): void
    {
        $u = Unit::where('project_id', $c->project_id)->find($unitId);
        if (!$u) return;
        $mine = ($c->customer_id && $u->customer_id === $c->customer_id) || str_contains((string) $u->owner_note, (string) $c->contract_no);
        if ($mine) $u->update(['status' => 'available', 'customer_id' => null, 'owner_name' => null, 'owner_phone' => null, 'owner_note' => null]);
    }

    public function updateBody(Contract $c, string $html, ?string $note, int $userId): Contract
    {
        $clean = HtmlSanitizer::clean($html);
        if ($clean === $c->body) return $c;
        if ($c->body) ContractRevision::create(['contract_id' => $c->id, 'body' => $c->body, 'note' => $note ?: 'Elle düzenlemeden önceki metin', 'created_by' => $userId]);
        $c->update(['body' => $clean]);
        return $c;
    }

    public function setStatus(Contract $c, string $status, ?string $signedAt = null): Contract
    {
        $old = $c->status;
        $c->status = $status;
        if ($status === 'active' && !$c->signed_at) $c->signed_at = $signedAt ?: now()->toDateString();
        $c->save();
        $this->syncUnits($c, $c->unit_id, $old, (bool) ($c->variables['mark_unit'] ?? true));
        return $c;
    }
}
