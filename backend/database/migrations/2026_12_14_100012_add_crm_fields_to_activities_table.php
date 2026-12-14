<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->string('outcome', 30)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->unsignedInteger('duration_sec')->nullable();
            $table->string('channel', 20)->nullable(); // phone, whatsapp, sms, email, visit, other
            $table->string('source', 20)->nullable();  // sheet, basak, system, null=kullanıcı
            $table->index(['lead_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropIndex(['lead_id', 'occurred_at']);
            $table->dropColumn(['outcome', 'occurred_at', 'duration_sec', 'channel', 'source']);
        });
    }
};
