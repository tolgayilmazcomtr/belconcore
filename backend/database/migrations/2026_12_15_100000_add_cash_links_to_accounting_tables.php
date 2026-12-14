<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Faz 5: para hareketlerini kasa/bankaya ve iş kalemlerine bağlayan alanlar.
 * Tüm alanlar boş bırakılabilir; mevcut kayıtlar etkilenmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_transactions', function (Blueprint $table) {
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
            $table->foreignId('accounting_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
            $table->string('source_type', 30)->nullable(); // payment, installment, check, progress_payment
            $table->unsignedBigInteger('source_id')->nullable();
            $table->index(['source_type', 'source_id']);
        });

        Schema::table('accounting_payments', function (Blueprint $table) {
            $table->foreignId('finance_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
        });

        Schema::table('contract_installments', function (Blueprint $table) {
            $table->foreignId('finance_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
        });

        Schema::table('checks', function (Blueprint $table) {
            $table->foreignId('finance_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
            $table->foreignId('installment_id')->nullable()->constrained('contract_installments')->nullOnDelete();
        });

        Schema::table('cost_settings', function (Blueprint $table) {
            $table->decimal('gross_area_m2', 12, 2)->nullable();
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', fn(Blueprint $t) => $t->dropConstrainedForeignId('cost_item_id'));
        Schema::table('cost_settings', fn(Blueprint $t) => $t->dropColumn('gross_area_m2'));
        Schema::table('invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('installment_id');
            $t->dropConstrainedForeignId('cost_item_id');
        });
        foreach (['checks', 'contract_installments', 'accounting_payments'] as $tbl) {
            Schema::table($tbl, function (Blueprint $t) {
                $t->dropConstrainedForeignId('finance_transaction_id');
                $t->dropConstrainedForeignId('finance_account_id');
            });
        }
        Schema::table('finance_transactions', function (Blueprint $t) {
            $t->dropIndex(['source_type', 'source_id']);
            $t->dropConstrainedForeignId('accounting_account_id');
            $t->dropConstrainedForeignId('cost_item_id');
            $t->dropColumn(['source_type', 'source_id']);
        });
    }
};
