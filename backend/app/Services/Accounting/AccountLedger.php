<?php

namespace App\Services\Accounting;

use App\Models\AccountingAccount;
use App\Models\AccountingPayment;
use App\Models\AccountMovement;
use App\Models\Check;
use App\Models\Invoice;
use App\Models\VoucherLine;

/**
 * Cari hareket defteri. Kaynak kayıtlar (fatura, eski ödeme, fiş satırı, karşılıksız çek) değiştikçe
 * hareketler upsert edilir; cari bakiyesi hareketlerden yeniden hesaplanır.
 *
 * İşaret kuralı (cari açısından): borç = cari bize borçlandı; alacak = biz borçlandık veya cari ödedi.
 *   satış faturası → borç          alış faturası → alacak
 *   satış iadesi   → alacak        alış iadesi   → borç
 *   tahsilat       → alacak        ödeme         → borç
 */
class AccountLedger
{
    public static function syncInvoice(Invoice $inv): void
    {
        $existing = AccountMovement::where('source_type', 'invoice')->where('source_id', $inv->id)->first();
        $oldAccount = $existing?->accounting_account_id;

        $active = $inv->account_id && $inv->status !== 'cancelled' && !$inv->trashed() && (float) $inv->total != 0.0;
        if (!$active) {
            $existing?->delete();
        } else {
            $amount = $inv->totalTry();
            $isReturn = $inv->kind === 'return';
            // Dikkat: PHP'de '=' operatörü 'xor'dan önce çalışır; parantez zorunlu
            $debitSide = (($inv->type === 'sales') xor $isReturn); // satış veya alış iadesi → borç
            $label = ($inv->type === 'sales' ? 'Satış' : 'Alış') . ($isReturn ? ' iade' : '') . ' faturası';
            self::upsert('invoice', $inv->id, [
                'project_id'            => $inv->project_id,
                'accounting_account_id' => $inv->account_id,
                'date'                  => $inv->date,
                'due_date'              => $inv->due_date,
                'type'                  => $isReturn ? 'invoice_return' : 'invoice',
                'debit'                 => $debitSide ? $amount : 0,
                'credit'                => $debitSide ? 0 : $amount,
                'ref'                   => $inv->invoice_no ?: "Fatura #{$inv->id}",
                'description'           => $label . ($inv->description ? ' — ' . mb_substr($inv->description, 0, 150) : '')
                                           . ($inv->currency && $inv->currency !== 'TRY' ? " ({$inv->total} {$inv->currency} × {$inv->fx_rate})" : ''),
                'tags'                  => $inv->tags,
            ]);
        }

        self::recalc($oldAccount);
        if ($inv->account_id !== $oldAccount) self::recalc($inv->account_id);
    }

    /** Eski (fiş öncesi) tekil fatura ödemeleri */
    public static function syncLegacyPayment(AccountingPayment $p, bool $deleting = false): void
    {
        $inv = $p->invoice;
        $existing = AccountMovement::where('source_type', 'payment')->where('source_id', $p->id)->first();
        if ($deleting || !$inv || !$inv->account_id) {
            $acc = $existing?->accounting_account_id;
            $existing?->delete();
            self::recalc($acc);
            return;
        }
        $sales = $inv->type === 'sales';
        self::upsert('payment', $p->id, [
            'project_id' => $p->project_id, 'accounting_account_id' => $inv->account_id, 'date' => $p->date,
            'type' => 'legacy_payment',
            'debit' => $sales ? 0 : (float) $p->amount, 'credit' => $sales ? (float) $p->amount : 0,
            'ref' => $p->receipt_no ?: $p->reference_no ?: "Ödeme #{$p->id}",
            'description' => ($sales ? 'Tahsilat' : 'Ödeme') . ($inv->invoice_no ? " — fatura {$inv->invoice_no}" : ''),
        ]);
        self::recalc($inv->account_id);
    }

    /** Fiş satırı hareketi. Barter + satış faturası birlikteyse hareketi fatura üretir, satır üretmez. */
    public static function syncVoucherLine(VoucherLine $line): void
    {
        $v = $line->voucher;
        if ($line->method === 'barter' && $line->create_invoice) {
            AccountMovement::where('source_type', 'voucher_line')->where('source_id', $line->id)->delete();
            return;
        }
        $receipt = $v->direction === 'receipt';
        $method = \App\Models\VoucherLine::METHODS[$line->method] ?? $line->method;
        $extra = match ($line->method) {
            'check', 'note' => ' — ' . ($line->check_no ? "no {$line->check_no}, " : '') . 'vade ' . $line->due_date?->format('d.m.Y'),
            'endorse'       => $line->check ? ' — ' . ($line->check->check_no ? "no {$line->check->check_no}, " : '') . 'vade ' . $line->check->due_date?->format('d.m.Y') : '',
            'barter'        => $line->unit ? ' — ' . trim(($line->unit->block?->name ? $line->unit->block->name . ' ' : '') . 'No ' . $line->unit->unit_no) : '',
            default         => $line->financeAccount ? ' — ' . $line->financeAccount->name : '',
        };
        self::upsert('voucher_line', $line->id, [
            'project_id' => $v->project_id, 'accounting_account_id' => $v->accounting_account_id, 'date' => $v->date,
            'type' => $line->method === 'barter' ? 'barter' : ($receipt ? 'receipt' : 'payment'),
            'debit' => $receipt ? 0 : (float) $line->amount, 'credit' => $receipt ? (float) $line->amount : 0,
            'ref' => $v->no,
            'description' => ($receipt ? 'Tahsilat' : 'Ödeme') . ' (' . $method . ')' . $extra . ($line->description ? ' · ' . $line->description : ''),
            'tags' => $v->tags,
        ]);
    }

    /**
     * Fişle alınan/verilen çek karşılıksız çıkar veya iade edilirse borç geri açılır.
     * Ciro edilmiş müşteri çeki karşılıksız çıkarsa: çeki aldığımız cari tekrar borçlanır,
     * ciro ettiğimiz cariye tekrar borçlanırız.
     */
    public static function syncCheck(Check $c): void
    {
        $bounced = in_array($c->status, ['bounced', 'returned'], true);
        $line = $c->voucher_line_id ? VoucherLine::with('voucher')->find($c->voucher_line_id) : null;
        $affected = [];

        // Kaynak fiş satırı (çeki aldığımız / verdiğimiz cari)
        $origin = VoucherLine::with('voucher')->where('check_id', $c->id)->whereIn('method', ['check', 'note'])->first();
        if ($origin) {
            $receipt = $origin->voucher->direction === 'receipt';
            $affected[] = $origin->voucher->accounting_account_id;
            self::toggle('check_bounce', $c->id, $bounced, [
                'project_id' => $c->project_id, 'accounting_account_id' => $origin->voucher->accounting_account_id,
                'date' => now()->toDateString(), 'type' => 'check_bounce',
                'debit' => $receipt ? (float) $c->amount : 0, 'credit' => $receipt ? 0 : (float) $c->amount,
                'ref' => $c->check_no ?: "Çek #{$c->id}",
                'description' => ($c->status === 'bounced' ? 'Karşılıksız ' : 'İade ') . ($c->document_type === 'note' ? 'senet' : 'çek') . ' — borç geri açıldı',
            ]);
        }

        // Ciro edildiği cari
        $endorseLine = VoucherLine::with('voucher')->where('check_id', $c->id)->where('method', 'endorse')->first();
        $endorsedBounced = $bounced && $c->endorsed_to_account_id;
        if ($endorseLine) {
            $affected[] = $endorseLine->voucher->accounting_account_id;
            self::toggle('check_bounce_endorse', $c->id, $endorsedBounced, [
                'project_id' => $c->project_id, 'accounting_account_id' => $endorseLine->voucher->accounting_account_id,
                'date' => now()->toDateString(), 'type' => 'check_bounce',
                'debit' => 0, 'credit' => (float) $c->amount,
                'ref' => $c->check_no ?: "Çek #{$c->id}",
                'description' => 'Ciro edilen çek karşılıksız döndü — ödeme geri alındı',
            ]);
        }
        foreach (array_unique($affected) as $a) self::recalc($a);
    }

    public static function recalc(?int $accountId): void
    {
        if ($accountId) AccountingAccount::find($accountId)?->recalculateBalance();
    }

    private static function upsert(string $type, int $id, array $attrs): void
    {
        $m = AccountMovement::firstOrNew(['source_type' => $type, 'source_id' => $id]);
        $m->fill($attrs + ['created_by' => $m->created_by ?? auth()->id()])->save();
    }

    private static function toggle(string $type, int $id, bool $on, array $attrs): void
    {
        $m = AccountMovement::where('source_type', $type)->where('source_id', $id)->first();
        if ($on && !$m) self::upsert($type, $id, $attrs);
        if (!$on && $m) $m->delete();
    }
}
