<?php

namespace App\Console\Commands;

use App\Models\AccountingAccount;
use App\Models\AccountingPayment;
use App\Models\AccountMovement;
use App\Models\Check;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\VoucherLine;
use App\Services\Accounting\AccountLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cari hareket defterini kaynak kayıtlardan yeniden kurar (fatura, eski ödeme, fiş satırı, karşılıksız çek).
 * Elle girilen hareketler (açılış bakiyesi, virman, düzeltme) korunur. Tekrar çalıştırmak güvenlidir.
 */
class RebuildLedger extends Command
{
    protected $signature = 'accounting:rebuild-ledger {--project= : Yalnızca bu proje}';

    protected $description = 'Cari hareket defterini faturalar, ödemeler ve fişlerden yeniden kurar ve bakiyeleri hesaplar';

    public function handle(): int
    {
        $pid = $this->option('project') ? (int) $this->option('project') : null;
        $scope = fn($q) => $pid ? $q->where('project_id', $pid) : $q;

        DB::transaction(function () use ($scope, $pid) {
            // Eski fatura satırlarında matrah alanı boşsa doldur
            InvoiceItem::query()->where('net_amount', 0)->where('quantity', '>', 0)
                ->when($pid, fn($q) => $q->whereIn('invoice_id', Invoice::withTrashed()->where('project_id', $pid)->pluck('id')))
                ->get()->each(fn($i) => $i->forceFill(['net_amount' => round($i->quantity * $i->unit_price - $i->discount_amount, 2)])->saveQuietly());

            $scope(AccountMovement::query())->whereIn('source_type', ['invoice', 'payment', 'voucher_line', 'check_bounce', 'check_bounce_endorse'])->delete();

            $scope(Invoice::query())->orderBy('id')->each(function (Invoice $i) {
                AccountLedger::syncInvoice($i);
                $i->recalcPaid();
            });
            $scope(AccountingPayment::query())->with('invoice')->orderBy('id')->each(fn($p) => AccountLedger::syncLegacyPayment($p));
            VoucherLine::with(['voucher', 'check', 'unit.block', 'financeAccount'])
                ->whereHas('voucher', fn($q) => $scope($q))->orderBy('id')->each(fn($l) => AccountLedger::syncVoucherLine($l));
            $scope(Check::query())->whereIn('status', ['bounced', 'returned'])->each(fn($c) => AccountLedger::syncCheck($c));
            $scope(AccountingAccount::query())->each(fn($a) => $a->recalculateBalance());
        });

        $this->info('Cari hareket defteri yeniden kuruldu.');
        return self::SUCCESS;
    }
}
