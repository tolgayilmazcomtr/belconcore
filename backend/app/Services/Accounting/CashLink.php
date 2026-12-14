<?php

namespace App\Services\Accounting;

use App\Models\AccountingPayment;
use App\Models\Check;
use App\Models\ContractInstallment;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\ProgressPayment;

/**
 * Ödeme / taksit / çek / hakediş kayıtlarını kasa-banka hareketine bağlar.
 *
 * Kayıtta finance_account_id seçiliyse ve ödeme gerçekleşmişse otomatik bir FinanceTransaction
 * oluşturulur (veya güncellenir); koşul ortadan kalkarsa hareket silinir. Kasa/banka bakiyeleri
 * her değişiklikte yeniden hesaplanır. Böylece faturaya ödeme girmek kasayı da günceller.
 */
class CashLink
{
    public static function syncPayment(AccountingPayment $p): void
    {
        $invoice = $p->invoice;
        $want = $p->finance_account_id && $invoice && in_array($p->method, ['cash', 'bank', 'credit_card', 'other'], true);
        self::sync($p, $want ? [
            'account_id'            => $p->finance_account_id,
            'type'                  => $invoice->type === 'sales' ? 'income' : 'expense',
            'amount'                => $p->amount,
            'date'                  => $p->date,
            'description'           => ($invoice->type === 'sales' ? 'Fatura tahsilatı' : 'Fatura ödemesi')
                                      . ($invoice->invoice_no ? " #{$invoice->invoice_no}" : '') . ($invoice->account ? ' — ' . $invoice->account->name : ''),
            'category'              => $invoice->type === 'sales' ? 'Satış tahsilatı' : ($invoice->category ?: 'Alış ödemesi'),
            'invoice_id'            => $invoice->id,
            'accounting_account_id' => $invoice->account_id,
            'cost_item_id'          => $invoice->cost_item_id,
            'reference'             => $p->reference_no ?: $p->receipt_no,
        ] : null, 'payment');
    }

    public static function syncInstallment(ContractInstallment $i): void
    {
        $contract = $i->contract;
        $paid = (float) $i->paid_amount;
        $want = $i->finance_account_id && $contract && $paid > 0 && $i->payment_type !== 'apartment' && $i->status !== 'cancelled';
        $label = $i->description ?: ($i->installment_no . '. taksit');
        self::sync($i, $want ? [
            'account_id'            => $i->finance_account_id,
            'type'                  => $contract->type === 'customer_sale' ? 'income' : 'expense',
            'amount'                => $paid,
            'date'                  => $i->paid_date ?? now()->toDateString(),
            'description'           => ($contract->type === 'customer_sale' ? 'Taksit tahsilatı: ' : 'Sözleşme ödemesi: ') . $contract->title . ' — ' . $label,
            'category'              => $contract->type === 'customer_sale' ? 'Daire satış tahsilatı' : 'Taşeron / tedarikçi ödemesi',
            'accounting_account_id' => $contract->accounting_account_id,
            'cost_item_id'          => $contract->cost_item_id,
        ] : null, 'installment');
    }

    public static function syncCheck(Check $c): void
    {
        $want = $c->finance_account_id && $c->status === 'cleared';
        self::sync($c, $want ? [
            'account_id'            => $c->finance_account_id,
            'type'                  => $c->type === 'received' ? 'income' : 'expense',
            'amount'                => $c->amount,
            'date'                  => $c->due_date,
            'description'           => ($c->type === 'received' ? 'Çek/senet tahsili' : 'Çek/senet ödemesi') . ($c->check_no ? " #{$c->check_no}" : '') . ($c->counterparty ? ' — ' . $c->counterparty : ''),
            'category'              => $c->type === 'received' ? 'Çek tahsilatı' : 'Çek ödemesi',
            'invoice_id'            => $c->invoice_id,
            'accounting_account_id' => $c->accounting_account_id,
        ] : null, 'check');
    }

    public static function syncProgressPayment(ProgressPayment $pp): void
    {
        $want = $pp->status === 'paid' && $pp->finance_account_id && (float) $pp->net_payable > 0;
        $contract = $pp->contract;
        self::sync($pp, $want ? [
            'account_id'            => $pp->finance_account_id,
            'type'                  => 'expense',
            'amount'                => $pp->net_payable,
            'date'                  => $pp->paid_date ?? now()->toDateString(),
            'description'           => "Hakediş #{$pp->no} ödemesi — " . ($contract?->counterparty ?: $contract?->title),
            'category'              => 'Taşeron hakedişi',
            'accounting_account_id' => $contract?->accounting_account_id,
            'cost_item_id'          => $pp->cost_item_id ?? $contract?->cost_item_id,
        ] : null, 'progress_payment');
    }

    /** Ortak sermayesi kasaya girer; para çekme ve kâr payı kasadan çıkar */
    public static function syncPartnerTransaction(\App\Models\PartnerTransaction $t): void
    {
        $cash = \App\Models\PartnerTransaction::TYPES[$t->type]['cash'] ?? null;
        $want = $cash && $t->finance_account_id && (float) $t->amount > 0;
        $label = \App\Models\PartnerTransaction::TYPES[$t->type]['label'] ?? $t->type;
        self::sync($t, $want ? [
            'account_id'  => $t->finance_account_id,
            'type'        => $cash,
            'amount'      => $t->amount,
            'date'        => $t->date,
            'description' => 'Ortak: ' . ($t->partner?->name ?? '') . ' — ' . $label . ($t->description ? ' (' . $t->description . ')' : ''),
            'category'    => $t->type === 'capital_in' ? 'Ortak sermayesi' : ($t->type === 'profit_distribution' ? 'Kâr dağıtımı' : 'Ortak çekişi'),
        ] : null, 'partner');
    }

    /** Kaynak kaydı silinirken bağlı hareketi de sil */
    public static function detach($source): void
    {
        if (!$source->finance_transaction_id) return;
        $tx = FinanceTransaction::find($source->finance_transaction_id);
        if ($tx) {
            $acc = $tx->account_id;
            $tx->delete();
            FinanceAccount::find($acc)?->recalculate();
        }
    }

    private static function sync($source, ?array $attrs, string $type): void
    {
        $tx = $source->finance_transaction_id ? FinanceTransaction::find($source->finance_transaction_id) : null;
        $affected = [];

        if ($attrs === null) {
            if ($tx) {
                $affected[] = $tx->account_id;
                $tx->delete();
                $source->forceFill(['finance_transaction_id' => null])->saveQuietly();
            }
        } else {
            $attrs['project_id'] = $source->project_id;
            $attrs['source_type'] = $type;
            $attrs['source_id'] = $source->id;
            if ($tx) {
                $affected[] = $tx->account_id;
                $tx->fill($attrs)->save();
            } else {
                $tx = FinanceTransaction::create($attrs + ['created_by' => auth()->id()]);
                $source->forceFill(['finance_transaction_id' => $tx->id])->saveQuietly();
            }
            $affected[] = $tx->account_id;
        }

        foreach (array_unique(array_filter($affected)) as $id) FinanceAccount::find($id)?->recalculate();
    }
}
