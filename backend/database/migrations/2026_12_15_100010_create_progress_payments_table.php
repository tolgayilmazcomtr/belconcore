<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Taşeron hakedişleri (yol haritası 7.3) */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('progress_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('no');
            $table->date('date');
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();

            $table->decimal('gross_amount', 15, 2)->default(0);      // bu dönemin iş tutarı (KDV hariç)
            $table->decimal('kdv_rate', 5, 4)->default(0.20);
            $table->decimal('tevkifat_rate', 5, 4)->default(0);      // KDV'nin tevkif edilen oranı (ör. 0.4 = 4/10)
            $table->decimal('stopaj_rate', 5, 4)->default(0);
            $table->decimal('teminat_rate', 5, 4)->default(0);
            $table->decimal('advance_deduction', 15, 2)->default(0); // avans mahsubu
            $table->decimal('other_deduction', 15, 2)->default(0);   // ceza, malzeme vb.
            $table->string('other_deduction_note')->nullable();

            $table->decimal('kdv_amount', 15, 2)->default(0);
            $table->decimal('tevkifat_amount', 15, 2)->default(0);
            $table->decimal('stopaj_amount', 15, 2)->default(0);
            $table->decimal('teminat_amount', 15, 2)->default(0);
            $table->decimal('net_payable', 15, 2)->default(0);

            $table->string('status', 20)->default('draft');          // draft, approved, paid
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('paid_date')->nullable();
            $table->foreignId('finance_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['contract_id', 'no']);
        });

        Schema::create('progress_payment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('progress_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
            $table->string('description');
            $table->string('unit', 20)->nullable();
            $table->decimal('quantity', 15, 3)->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('progress_payment_items');
        Schema::dropIfExists('progress_payments');
    }
};
