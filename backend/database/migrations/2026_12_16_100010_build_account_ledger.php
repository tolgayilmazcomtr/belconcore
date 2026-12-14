<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/** Mevcut faturalar ve ödemelerden cari hareket defterini kurar; cari bakiyelerini defterden hesaplar. */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('accounting:rebuild-ledger');
    }

    public function down(): void
    {
        // Defter kayıtları ilk migration'ın down() adımında tabloyla birlikte silinir.
    }
};
