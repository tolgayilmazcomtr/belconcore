<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sözleşme modülü: şablonlar, sözleşme metni, numara, müşteri bağlantısı ve revizyonlar.
 * Tamamen ekleyicidir; mevcut sözleşmeler korunur ve numara alır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete(); // null = tüm projeler
            $table->string('slug', 80)->nullable()->index();   // sistem şablonlarının sabit anahtarı
            $table->string('type', 30)->default('other');       // customer_sale | land_share | contractor | supplier | other
            $table->string('category', 100)->nullable();        // Kaba inşaat, Barter satış ...
            $table->string('name');
            $table->text('description')->nullable();
            $table->longText('body');
            $table->json('fields')->nullable();                  // şablona özel ek alanlar
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        // Tür alanı enum yerine metin olur ("land_share" eklenir)
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE contracts DROP CONSTRAINT IF EXISTS contracts_type_check');
            DB::statement('ALTER TABLE contracts ALTER COLUMN type TYPE varchar(30)');
        } else {
            Schema::table('contracts', fn(Blueprint $t) => $t->string('type', 30)->default('other')->change());
        }

        Schema::table('contracts', function (Blueprint $table) {
            $table->string('contract_no', 30)->nullable()->after('id');
            $table->foreignId('template_id')->nullable()->constrained('contract_templates')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->date('contract_date')->nullable();
            $table->date('signed_at')->nullable();
            $table->longText('body')->nullable();
            $table->json('variables')->nullable();
            $table->json('parties')->nullable();
            $table->json('tags')->nullable();
            $table->unique(['project_id', 'contract_no']);
            $table->index(['project_id', 'customer_id']);
            $table->index(['project_id', 'accounting_account_id']);
        });

        Schema::create('contract_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained()->cascadeOnDelete();
            $table->longText('body');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Mevcut sözleşmelere proje bazlı numara ver: SZ-YYYY-0001
        $rows = DB::table('contracts')->orderBy('project_id')->orderBy('id')->get(['id', 'project_id', 'created_at']);
        $seq = [];
        foreach ($rows as $r) {
            $year = $r->created_at ? substr((string) $r->created_at, 0, 4) : date('Y');
            $k = $r->project_id . '-' . $year;
            $seq[$k] = ($seq[$k] ?? 0) + 1;
            DB::table('contracts')->where('id', $r->id)->update(['contract_no' => sprintf('SZ-%s-%04d', $year, $seq[$k])]);
        }

        \Illuminate\Support\Facades\Artisan::call('contracts:sync-templates');
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_revisions');
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropUnique(['project_id', 'contract_no']);
            $table->dropIndex(['project_id', 'customer_id']);
            $table->dropIndex(['project_id', 'accounting_account_id']);
            $table->dropConstrainedForeignId('template_id');
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn(['contract_no', 'contract_date', 'signed_at', 'body', 'variables', 'parties', 'tags']);
        });
        Schema::dropIfExists('contract_templates');
    }
};
