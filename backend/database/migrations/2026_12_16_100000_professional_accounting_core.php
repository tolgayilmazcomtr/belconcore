<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Faz 7 — Profesyonel muhasebe çekirdeği:
 *  - account_movements: cari hareket defteri (tek doğruluk kaynağı: bakiye, ekstre, mutabakat)
 *  - vouchers / voucher_lines / voucher_allocations: karma tahsilat-ödeme fişi (nakit+banka+çek+ciro+daire)
 *  - fatura: iskonto, tevkifat, stopaj, iade, döviz kuru, etiket, belge eki
 *  - cari: etiket, vade günü, kredi limiti, IBAN, yetkili, açılış bakiyesi
 *  - çek: 'endorsed' (ciro edildi) durumu, fiş bağlantısı
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_accounts', function (Blueprint $table) {
            $table->json('tags')->nullable();
            $table->string('contact_person')->nullable();
            $table->string('iban', 34)->nullable();
            $table->unsignedSmallInteger('payment_term_days')->nullable();
            $table->decimal('credit_limit', 15, 2)->nullable();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('kind', 10)->default('normal');           // normal, return (iade)
            $table->decimal('fx_rate', 14, 6)->default(1);            // döviz → TL kuru
            $table->decimal('discount_total', 15, 2)->default(0);
            $table->decimal('tevkifat_total', 15, 2)->default(0);
            $table->decimal('stopaj_rate', 6, 4)->default(0);
            $table->decimal('stopaj_amount', 15, 2)->default(0);
            $table->json('tags')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->decimal('discount_rate', 6, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);         // iskonto sonrası matrah
            $table->decimal('tevkifat_rate', 6, 4)->default(0);
            $table->decimal('tevkifat_amount', 15, 2)->default(0);
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
        });

        Schema::create('account_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('accounting_account_id')->constrained('accounting_accounts')->cascadeOnDelete();
            $table->date('date');
            $table->date('due_date')->nullable();
            // invoice, invoice_return, receipt, payment, check_bounce, barter, opening, transfer, adjustment, legacy_payment
            $table->string('type', 30);
            $table->decimal('debit', 15, 2)->default(0);   // cari bize borçlandı
            $table->decimal('credit', 15, 2)->default(0);  // biz cariye borçlandık / cari ödedi
            $table->string('ref')->nullable();
            $table->string('description')->nullable();
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->json('tags')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['accounting_account_id', 'date']);
            $table->index(['project_id', 'date']);
            $table->unique(['source_type', 'source_id']);
        });

        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('accounting_account_id')->constrained('accounting_accounts')->cascadeOnDelete();
            $table->string('direction', 10);               // receipt (tahsilat), payment (ödeme)
            $table->string('no', 30);
            $table->date('date');
            $table->string('description')->nullable();
            $table->json('tags')->nullable();
            $table->decimal('total', 15, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'no']);
            $table->index(['accounting_account_id', 'date']);
        });

        Schema::create('voucher_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            // cash, bank, credit_card, check (kendi/yeni çek), note (senet), endorse (müşteri çeki ciro), barter (daire)
            $table->string('method', 20);
            $table->decimal('amount', 15, 2);
            $table->foreignId('finance_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->foreignId('check_id')->nullable()->constrained('checks')->nullOnDelete();
            $table->string('check_no', 100)->nullable();
            $table->string('bank_name')->nullable();
            $table->date('due_date')->nullable();
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->string('unit_prev_status', 20)->nullable();
            $table->foreignId('barter_contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            $table->foreignId('barter_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->boolean('create_invoice')->default(false);
            $table->decimal('kdv_rate', 5, 2)->default(0);
            $table->string('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('voucher_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('installment_id')->nullable()->constrained('contract_installments')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('role', 10)->default('settle'); // settle (fişle kapatma), offset (barter faturası mahsup)
            $table->timestamps();
        });

        // Çek durumu: 'endorsed' (ciro) eklenir — enum yerine metin alan
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE checks DROP CONSTRAINT IF EXISTS checks_status_check');
            DB::statement("ALTER TABLE checks ALTER COLUMN status TYPE varchar(20)");
        } else {
            Schema::table('checks', fn(Blueprint $t) => $t->string('status', 20)->default('pending')->change());
        }
        Schema::table('checks', function (Blueprint $table) {
            $table->foreignId('endorsed_to_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
            $table->date('endorsed_at')->nullable();
            $table->foreignId('voucher_line_id')->nullable()->constrained('voucher_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('checks', function (Blueprint $t) {
            $t->dropConstrainedForeignId('voucher_line_id');
            $t->dropConstrainedForeignId('endorsed_to_account_id');
            $t->dropColumn('endorsed_at');
        });
        Schema::dropIfExists('voucher_allocations');
        Schema::dropIfExists('voucher_lines');
        Schema::dropIfExists('vouchers');
        Schema::dropIfExists('account_movements');
        Schema::table('invoice_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('cost_item_id');
            $t->dropColumn(['discount_rate', 'discount_amount', 'net_amount', 'tevkifat_rate', 'tevkifat_amount']);
        });
        Schema::table('invoices', fn(Blueprint $t) => $t->dropColumn(['kind', 'fx_rate', 'discount_total', 'tevkifat_total', 'stopaj_rate', 'stopaj_amount', 'tags', 'attachment_path', 'attachment_name']));
        Schema::table('accounting_accounts', fn(Blueprint $t) => $t->dropColumn(['tags', 'contact_person', 'iban', 'payment_term_days', 'credit_limit']));
    }
};
