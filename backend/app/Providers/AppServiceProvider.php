<?php

namespace App\Providers;

use App\Models\Lead;
use App\Observers\LeadObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Lead::observe(LeadObserver::class);

        // Faz 5: ödeme / taksit / çek / hakediş → kasa-banka hareketi
        foreach ([\App\Models\AccountingPayment::class, \App\Models\ContractInstallment::class,
                  \App\Models\Check::class, \App\Models\ProgressPayment::class, \App\Models\PartnerTransaction::class] as $m) {
            $m::observe(\App\Observers\CashLinkObserver::class);
        }

        // Faz 7: cari hareket defteri
        foreach ([\App\Models\Invoice::class, \App\Models\AccountingPayment::class, \App\Models\Check::class] as $m) {
            $m::observe(\App\Observers\LedgerObserver::class);
        }
    }
}
