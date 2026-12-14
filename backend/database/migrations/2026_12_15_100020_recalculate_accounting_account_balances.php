<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cari bakiyeleri düzeltilmiş formülle yeniden hesaplar (türetilmiş değer; veri kaybı yok).
 * Eski formül alış faturalarına yapılan ödemeleri ters yönde düşüyordu.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('accounting_accounts')->orderBy('id')->chunkById(200, function ($accounts) {
            foreach ($accounts as $a) {
                $open = fn(string $type) => (float) DB::table('invoices')->where('account_id', $a->id)->where('type', $type)
                    ->where('status', '!=', 'cancelled')->whereNull('deleted_at')
                    ->get(['total', 'paid_amount'])->sum(fn($i) => max(0, (float) $i->total - (float) $i->paid_amount));
                DB::table('accounting_accounts')->where('id', $a->id)->update(['balance' => round($open('sales') - $open('purchase'), 2)]);
            }
        });
    }

    public function down(): void
    {
        // Türetilmiş değer; geri alınmaz.
    }
};
