<?php

namespace App\Observers;

use App\Models\AccountingPayment;
use App\Models\Check;
use App\Models\ContractInstallment;
use App\Models\ProgressPayment;
use App\Services\Accounting\CashLink;

/**
 * Ödeme / taksit / çek / hakediş kaydedildiğinde kasa-banka hareketini senkronlar, silinirken kaldırır.
 */
class CashLinkObserver
{
    public function saved($model): void
    {
        match (true) {
            $model instanceof AccountingPayment   => CashLink::syncPayment($model),
            $model instanceof ContractInstallment => CashLink::syncInstallment($model),
            $model instanceof Check               => CashLink::syncCheck($model),
            $model instanceof ProgressPayment     => CashLink::syncProgressPayment($model),
            $model instanceof \App\Models\PartnerTransaction => CashLink::syncPartnerTransaction($model),
            default => null,
        };
    }

    public function deleting($model): void
    {
        CashLink::detach($model);
    }
}
