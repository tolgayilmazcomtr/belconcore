<?php

namespace App\Services\Accounting;

use App\Models\AccountingAccount;
use App\Models\AccountMovement;
use App\Models\Check;
use App\Models\Contract;
use App\Models\ContractInstallment;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Unit;
use App\Models\Voucher;
use App\Models\VoucherAllocation;
use App\Models\VoucherLine;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Karma tahsilat / ödeme fişi.
 *
 * Tek fişte birden çok ödeme şekli: nakit, banka, kredi kartı, çek, senet, müşteri çeki cirosu, daire (barter).
 *  - nakit / banka / kart → seçilen kasaya/bankaya hareket
 *  - çek / senet          → tahsilatta portföye alınan, ödemede verilen çek kaydı (kasa vadede, tahsil/ödeme işaretlenince)
 *  - ciro                 → portföydeki müşteri çeki cariye ciro edilir
 *  - daire (barter)       → daire 'satıldı', cari adına tamamen ödenmiş satış sözleşmesi, isteğe bağlı KDV'li satış faturası
 * Fiş tutarı açık faturalara / taksitlere dağıtılır (otomatik: en eski vadeden). Dağıtılmayan kısım cariye avans olarak kalır.
 */
class VoucherService
{
    public function create(int $projectId, array $data, ?int $userId, ?string $no = null): Voucher
    {
        return DB::transaction(function () use ($projectId, $data, $userId, $no) {
            $account = AccountingAccount::where('project_id', $projectId)->find($data['accounting_account_id'])
                ?? throw ValidationException::withMessages(['accounting_account_id' => 'Cari bu projeye ait değil.']);
            $direction = $data['direction'];
            PeriodLock::assertOpen($projectId, [$data['date']]);

            $voucher = Voucher::create([
                'project_id' => $projectId, 'accounting_account_id' => $account->id, 'direction' => $direction,
                'no' => $no ?? $this->nextNo($projectId, $direction, $data['date']),
                'date' => $data['date'], 'description' => $data['description'] ?? null, 'tags' => $data['tags'] ?? null,
                'total' => 0, 'created_by' => $userId,
            ]);

            $total = 0.0;
            foreach (array_values($data['lines']) as $i => $l) {
                $line = $this->createLine($voucher, $account, $l, $i);
                AccountLedger::syncVoucherLine($line->fresh(['voucher', 'check', 'unit.block', 'financeAccount']));
                $total += (float) $line->amount;
            }
            $voucher->update(['total' => round($total, 2)]);

            $this->allocate($voucher, $account, $data['allocations'] ?? null, (bool) ($data['auto_allocate'] ?? false));
            AccountLedger::recalc($account->id);

            return $voucher->fresh(['lines.check', 'lines.unit', 'lines.financeAccount', 'allocations.invoice', 'allocations.installment', 'account']);
        });
    }

    /** Fişi düzenleme: tüm etkileri geri alıp aynı numarayla yeniden oluşturur */
    public function update(Voucher $voucher, array $data, ?int $userId): Voucher
    {
        return DB::transaction(function () use ($voucher, $data, $userId) {
            $no = $voucher->no;
            $pid = $voucher->project_id;
            $this->delete($voucher);
            return $this->create($pid, $data, $userId, $no);
        });
    }

    public function delete(Voucher $voucher): void
    {
        DB::transaction(function () use ($voucher) {
            PeriodLock::assertOpen($voucher->project_id, [$voucher->date]);
            $voucher->load(['lines', 'allocations']);

            // Dağıtımları geri al
            foreach ($voucher->allocations as $a) {
                $a->delete();
                if ($a->invoice_id) Invoice::find($a->invoice_id)?->recalcPaid();
                if ($a->installment_id && ($ins = ContractInstallment::find($a->installment_id))) {
                    $paid = max(0, round((float) $ins->paid_amount - (float) $a->amount, 2));
                    $ins->forceFill(['paid_amount' => $paid, 'status' => $paid >= (float) $ins->amount - 0.009 ? 'paid' : 'pending'])->saveQuietly();
                }
            }

            foreach ($voucher->lines as $line) {
                switch ($line->method) {
                    case 'cash': case 'bank': case 'credit_card':
                        $this->removeTx($line->finance_transaction_id);
                        break;
                    case 'check': case 'note':
                        if ($c = Check::find($line->check_id)) {
                            if ($c->status !== 'pending') {
                                throw ValidationException::withMessages(['lines' => "{$c->check_no} numaralı çek/senet işlem görmüş ({$c->status}); fiş silinemez. Önce çekin durumunu geri alın."]);
                            }
                            $c->delete();
                        }
                        break;
                    case 'endorse':
                        if (($c = Check::find($line->check_id)) && $c->status === 'endorsed') {
                            $c->update(['status' => 'pending', 'endorsed_to_account_id' => null, 'endorsed_at' => null]);
                        }
                        break;
                    case 'barter':
                        if ($line->barter_invoice_id && ($inv = Invoice::find($line->barter_invoice_id))) {
                            $inv->allocations()->delete();
                            $inv->delete();
                        }
                        if ($line->barter_contract_id && ($ct = Contract::find($line->barter_contract_id))) {
                            $ct->installments()->each(fn($i) => $i->delete());
                            $ct->delete();
                        }
                        if ($line->unit_id && ($u = Unit::find($line->unit_id))) {
                            $u->update(['status' => $line->unit_prev_status ?: 'available', 'owner_name' => null]);
                        }
                        break;
                }
                AccountMovement::where('source_type', 'voucher_line')->where('source_id', $line->id)->delete();
            }

            $accountId = $voucher->accounting_account_id;
            $voucher->delete();
            AccountLedger::recalc($accountId);
        });
    }

    // ── Satırlar ─────────────────────────────────────────────────────────────

    private function createLine(Voucher $v, AccountingAccount $acc, array $l, int $i): VoucherLine
    {
        $method = $l['method'];
        $receipt = $v->direction === 'receipt';
        $amount = round((float) ($l['amount'] ?? 0), 2);

        if (in_array($method, ['endorse', 'barter'], true) && $receipt) {
            throw ValidationException::withMessages(["lines.{$i}.method" => 'Ciro ve daire ile ödeme yalnızca ödeme fişinde kullanılabilir.']);
        }

        $line = new VoucherLine([
            'voucher_id' => $v->id, 'method' => $method, 'amount' => $amount, 'description' => $l['description'] ?? null, 'sort_order' => $i,
        ]);

        switch ($method) {
            case 'cash': case 'bank': case 'credit_card':
                $fa = FinanceAccount::where('project_id', $v->project_id)->find($l['finance_account_id'] ?? 0)
                    ?? throw ValidationException::withMessages(["lines.{$i}.finance_account_id" => 'Kasa / banka seçin.']);
                $this->requirePositive($amount, $i);
                $line->finance_account_id = $fa->id;
                $line->save();
                $tx = FinanceTransaction::create([
                    'project_id' => $v->project_id, 'account_id' => $fa->id, 'type' => $receipt ? 'income' : 'expense',
                    'amount' => $amount, 'date' => $v->date,
                    'description' => ($receipt ? 'Tahsilat ' : 'Ödeme ') . $v->no . ' — ' . $acc->name . ($line->description ? ' · ' . $line->description : ''),
                    'category' => $receipt ? 'Cari tahsilat' : 'Cari ödeme', 'reference' => $v->no,
                    'accounting_account_id' => $acc->id, 'source_type' => 'voucher_line', 'source_id' => $line->id,
                    'created_by' => $v->created_by,
                ]);
                $line->update(['finance_transaction_id' => $tx->id]);
                $fa->recalculate();
                break;

            case 'check': case 'note':
                $this->requirePositive($amount, $i);
                if (empty($l['due_date'])) throw ValidationException::withMessages(["lines.{$i}.due_date" => 'Çek/senet vadesi gerekli.']);
                $line->fill(['check_no' => $l['check_no'] ?? null, 'bank_name' => $l['bank_name'] ?? null, 'due_date' => $l['due_date']]);
                if (!$receipt && !empty($l['finance_account_id'])) $line->finance_account_id = (int) $l['finance_account_id'];
                $line->save();
                $check = Check::create([
                    'project_id' => $v->project_id, 'type' => $receipt ? 'received' : 'given',
                    'document_type' => $method === 'note' ? 'note' : 'check',
                    'check_no' => $line->check_no, 'amount' => $amount, 'issue_date' => $v->date, 'due_date' => $line->due_date,
                    'bank_name' => $line->bank_name, 'counterparty' => $acc->name, 'description' => ($receipt ? 'Tahsilat ' : 'Ödeme ') . $v->no,
                    'status' => 'pending', 'accounting_account_id' => $acc->id, 'voucher_line_id' => $line->id,
                    'finance_account_id' => $receipt ? null : $line->finance_account_id, 'created_by' => $v->created_by,
                ]);
                $line->update(['check_id' => $check->id]);
                break;

            case 'endorse':
                $check = Check::where('project_id', $v->project_id)->where('type', 'received')->where('status', 'pending')->find($l['check_id'] ?? 0)
                    ?? throw ValidationException::withMessages(["lines.{$i}.check_id" => 'Portföyde (bekleyen) bir müşteri çeki seçin.']);
                $line->fill(['check_id' => $check->id, 'amount' => (float) $check->amount, 'check_no' => $check->check_no, 'due_date' => $check->due_date]);
                $line->save();
                $check->update(['status' => 'endorsed', 'endorsed_to_account_id' => $acc->id, 'endorsed_at' => $v->date]);
                break;

            case 'barter':
                $this->requirePositive($amount, $i);
                $unit = Unit::where('project_id', $v->project_id)->with('block')->find($l['unit_id'] ?? 0)
                    ?? throw ValidationException::withMessages(["lines.{$i}.unit_id" => 'Daire seçin.']);
                if ($unit->status === 'sold') throw ValidationException::withMessages(["lines.{$i}.unit_id" => "Daire {$unit->unit_no} zaten satılmış."]);
                $kdv = (float) ($l['kdv_rate'] ?? 0);
                $label = trim(($unit->block?->name ? $unit->block->name . ' / ' : '') . 'No ' . $unit->unit_no . ($unit->unit_type ? " ({$unit->unit_type})" : ''));
                $line->fill(['unit_id' => $unit->id, 'unit_prev_status' => $unit->status, 'create_invoice' => (bool) ($l['create_invoice'] ?? false), 'kdv_rate' => $kdv]);
                $line->save();

                $contract = Contract::create([
                    'project_id' => $v->project_id, 'type' => 'customer_sale', 'title' => "Barter: {$label} — {$acc->name}",
                    'counterparty' => $acc->name, 'accounting_account_id' => $acc->id, 'unit_id' => $unit->id,
                    'total_value' => $amount, 'start_date' => $v->date, 'status' => 'completed',
                    'description' => "Ödeme fişi {$v->no} ile cariye olan borç karşılığı devredilen daire (barter).", 'created_by' => $v->created_by,
                ]);
                ContractInstallment::create([
                    'contract_id' => $contract->id, 'project_id' => $v->project_id, 'installment_no' => 1,
                    'description' => 'Daire ile ödeme (barter)', 'amount' => $amount, 'due_date' => $v->date,
                    'payment_type' => 'apartment', 'status' => 'paid', 'paid_amount' => $amount, 'paid_date' => $v->date,
                    'notes' => "Fiş {$v->no}", 'created_by' => $v->created_by,
                ]);
                $unit->update(['status' => 'sold', 'owner_name' => $acc->name]);
                $line->update(['barter_contract_id' => $contract->id]);

                if ($line->create_invoice) {
                    $calc = InvoiceCalculator::compute([['quantity' => 1, 'unit_price' => round($amount / (1 + $kdv / 100), 2), 'tax_rate' => $kdv]]);
                    $inv = Invoice::create([
                        'project_id' => $v->project_id, 'account_id' => $acc->id, 'type' => 'sales', 'kind' => 'normal',
                        'date' => $v->date, 'due_date' => $v->date, 'description' => "Daire satışı (barter): {$label}", 'category' => 'Daire satışı',
                        'currency' => 'TRY', 'fx_rate' => 1, 'document_type' => 'paper',
                        'subtotal' => $calc['subtotal'], 'tax_total' => $calc['tax_total'], 'total' => $calc['total'],
                        'discount_total' => 0, 'tevkifat_total' => 0, 'stopaj_amount' => 0,
                        'paid_amount' => 0, 'remaining' => $calc['total'], 'status' => 'sent', 'tags' => $v->tags,
                    ]);
                    InvoiceItem::create(['invoice_id' => $inv->id, 'description' => "Daire satışı — {$label}", 'quantity' => 1, 'unit' => 'Adet',
                        'unit_price' => round($amount / (1 + $kdv / 100), 2), 'tax_rate' => $kdv] + $calc['lines'][0] + ['sort_order' => 0]);
                    // Barter faturası ödeme fişiyle mahsup edilerek kapanır
                    VoucherAllocation::create(['voucher_id' => $v->id, 'invoice_id' => $inv->id, 'amount' => $calc['total'], 'role' => 'offset']);
                    $inv->recalcPaid();
                    $line->update(['barter_invoice_id' => $inv->id, 'amount' => $calc['total']]);
                }
                break;

            default:
                throw ValidationException::withMessages(["lines.{$i}.method" => 'Geçersiz ödeme şekli.']);
        }

        return $line->fresh();
    }

    // ── Dağıtım ──────────────────────────────────────────────────────────────

    /**
     * Fişi açık faturalara / taksitlere dağıtır. allocations verilirse elle; auto=true ise en eski vadeden otomatik.
     * Dağıtılan toplam fiş tutarını aşamaz; kalan kısım cariye avans olarak kalır.
     */
    private function allocate(Voucher $v, AccountingAccount $acc, ?array $manual, bool $auto): void
    {
        $budget = (float) $v->total;
        $invoiceType = $v->direction === 'receipt' ? 'sales' : 'purchase';

        if ($manual) {
            foreach ($manual as $k => $a) {
                $amt = round((float) ($a['amount'] ?? 0), 2);
                if ($amt <= 0) continue;
                if ($amt > $budget + 0.009) throw ValidationException::withMessages(["allocations.{$k}.amount" => 'Dağıtılan toplam fiş tutarını aşıyor.']);
                if (!empty($a['invoice_id'])) {
                    $inv = Invoice::where('project_id', $v->project_id)->where('account_id', $acc->id)->where('type', $invoiceType)
                        ->where('kind', 'normal')->where('status', '!=', 'cancelled')->find($a['invoice_id'])
                        ?? throw ValidationException::withMessages(["allocations.{$k}.invoice_id" => 'Fatura bu cariye ait değil veya fiş yönüyle uyumsuz.']);
                    if ($amt > (float) $inv->remaining + 0.009) throw ValidationException::withMessages(["allocations.{$k}.amount" => "Fatura {$inv->invoice_no} kalanından fazla."]);
                    VoucherAllocation::create(['voucher_id' => $v->id, 'invoice_id' => $inv->id, 'amount' => $amt]);
                    $inv->recalcPaid();
                } elseif (!empty($a['installment_id'])) {
                    $ins = ContractInstallment::where('project_id', $v->project_id)->whereIn('status', ['pending', 'overdue'])->find($a['installment_id'])
                        ?? throw ValidationException::withMessages(["allocations.{$k}.installment_id" => 'Açık taksit bulunamadı.']);
                    if ($ins->finance_account_id) {
                        throw ValidationException::withMessages(["allocations.{$k}.installment_id" => 'Bu taksite kasa bağlantılı ödeme girilmiş; fişle kapatılamaz.']);
                    }
                    $open = (float) $ins->amount - (float) $ins->paid_amount;
                    if ($amt > $open + 0.009) throw ValidationException::withMessages(["allocations.{$k}.amount" => 'Taksit kalanından fazla.']);
                    VoucherAllocation::create(['voucher_id' => $v->id, 'installment_id' => $ins->id, 'amount' => $amt]);
                    $paid = round((float) $ins->paid_amount + $amt, 2);
                    $ins->forceFill(['paid_amount' => $paid, 'paid_date' => $v->date, 'status' => $paid >= (float) $ins->amount - 0.009 ? 'paid' : $ins->status])->saveQuietly();
                }
                $budget -= $amt;
            }
            return;
        }

        if (!$auto) return;
        $open = Invoice::where('project_id', $v->project_id)->where('account_id', $acc->id)->where('type', $invoiceType)
            ->where('kind', 'normal')->whereNotIn('status', ['cancelled', 'paid'])->where('remaining', '>', 0)
            ->orderByRaw('COALESCE(due_date, date)')->orderBy('id')->get();
        foreach ($open as $inv) {
            if ($budget <= 0.009) break;
            $amt = round(min($budget, (float) $inv->remaining), 2);
            VoucherAllocation::create(['voucher_id' => $v->id, 'invoice_id' => $inv->id, 'amount' => $amt]);
            $inv->recalcPaid();
            $budget -= $amt;
        }
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────

    private function nextNo(int $projectId, string $direction, $date): string
    {
        $prefix = ($direction === 'receipt' ? 'TF' : 'ÖF') . '-' . Carbon::parse($date)->format('Y') . '-';
        $last = Voucher::where('project_id', $projectId)->where('no', 'like', $prefix . '%')->lockForUpdate()->pluck('no')
            ->map(fn($n) => (int) substr($n, strlen($prefix)))->max() ?? 0;
        return $prefix . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    private function removeTx(?int $txId): void
    {
        if (!$txId || !($tx = FinanceTransaction::find($txId))) return;
        $acc = $tx->account_id;
        $tx->delete();
        FinanceAccount::find($acc)?->recalculate();
    }

    private function requirePositive(float $amount, int $i): void
    {
        if ($amount <= 0) throw ValidationException::withMessages(["lines.{$i}.amount" => 'Tutar sıfırdan büyük olmalı.']);
    }
}
