<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Faz 6: proje ortakları, pay oranları (tarihli) ve ortak hareketleri */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 10)->default('person'); // person, company
            $table->string('tax_number', 50)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->string('iban', 34)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('partner_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('partner_id')->constrained()->cascadeOnDelete();
            $table->decimal('share_pct', 7, 4);    // 0–100
            $table->date('effective_from');
            $table->timestamps();
            $table->unique(['partner_id', 'effective_from']);
        });

        Schema::create('partner_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('partner_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // capital_in, expense_on_behalf, in_kind, withdrawal, income_kept, profit_distribution, partner_to_partner, adjustment
            $table->string('type', 30);
            $table->decimal('amount', 15, 2);      // adjustment için işaretli olabilir
            $table->foreignId('counter_partner_id')->nullable()->constrained('partners')->nullOnDelete();
            $table->foreignId('finance_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->nullOnDelete();
            $table->string('description')->nullable();
            $table->string('document_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['project_id', 'partner_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_transactions');
        Schema::dropIfExists('partner_shares');
        Schema::dropIfExists('partners');
    }
};
