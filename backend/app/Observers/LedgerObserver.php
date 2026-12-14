<?php

namespace App\Observers;

use App\Models\AccountingPayment;
use App\Models\Check;
use App\Models\Invoice;
use App\Services\Accounting\AccountLedger;

/** Fatura, eski tekil ödeme ve çek değiştikçe cari hareket defterini günceller */
class LedgerObserver
{
    public function saved($m): void
    {
        match (true) {
            $m instanceof Invoice           => AccountLedger::syncInvoice($m),
            $m instanceof AccountingPayment => AccountLedger::syncLegacyPayment($m),
            $m instanceof Check             => AccountLedger::syncCheck($m),
            default => null,
        };
    }

    public function deleted($m): void
    {
        match (true) {
            $m instanceof Invoice           => AccountLedger::syncInvoice($m),
            $m instanceof AccountingPayment => AccountLedger::syncLegacyPayment($m, true),
            default => null,
        };
    }

    public function restored($m): void
    {
        if ($m instanceof Invoice) AccountLedger::syncInvoice($m);
    }
}
