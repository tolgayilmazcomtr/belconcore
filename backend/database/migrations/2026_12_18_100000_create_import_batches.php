<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dış kaynaktan (Sheet/Excel) yapılan muhasebe aktarımları: hangi kayıtların oluştuğu tutulur, aktarım geri alınabilir */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);                 // accounting_sheet
            $table->string('source_name')->nullable();  // dosya / sheet başlığı
            $table->string('signature', 64)->nullable(); // aynı verinin iki kez aktarılmasını önler
            $table->json('summary')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'kind']);
        });
        Schema::create('import_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->string('model_type', 60);
            $table->unsignedBigInteger('model_id');
            $table->string('row_key', 60)->nullable();
            $table->timestamps();
            $table->index(['model_type', 'model_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_records');
        Schema::dropIfExists('import_batches');
    }
};
