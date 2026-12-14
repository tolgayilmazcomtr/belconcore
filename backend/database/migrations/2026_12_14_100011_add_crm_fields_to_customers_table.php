<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone_normalized', 15)->nullable();
            $table->string('source')->nullable();
            $table->timestamp('kvkk_consent_at')->nullable();
            $table->text('notes')->nullable();
            $table->index(['project_id', 'phone_normalized']);
            $table->index(['project_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'phone_normalized']);
            $table->dropIndex(['project_id', 'email']);
            $table->dropColumn(['phone_normalized', 'source', 'kvkk_consent_at', 'notes']);
        });
    }
};
