<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);                 // sheet, meta_form, api
            $table->string('external_id')->nullable();  // sheet id / form id
            $table->string('name');
            $table->foreignId('default_assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assignment_strategy', 20)->default('none'); // round_robin, fixed, none
            $table->json('assignee_pool')->nullable();  // round_robin için kullanıcı id'leri
            $table->json('field_mapping')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['project_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_sources');
    }
};
