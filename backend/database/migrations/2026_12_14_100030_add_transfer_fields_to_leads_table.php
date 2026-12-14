<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('transferred_from_project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->timestamp('transferred_at')->nullable();
            $table->index('transferred_from_project_id');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['transferred_from_project_id']);
            $table->dropConstrainedForeignId('transferred_from_project_id');
            $table->dropColumn('transferred_at');
        });
    }
};
