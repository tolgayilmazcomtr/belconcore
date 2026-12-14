<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('full_name')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('phone_normalized', 15)->nullable();
            $table->string('email')->nullable();

            $table->string('external_source', 20)->default('manual'); // meta, sheet, basak, manual, api
            $table->string('external_id')->nullable();
            $table->string('platform', 10)->nullable();
            $table->string('campaign_id')->nullable();
            $table->string('campaign_name')->nullable();
            $table->string('adset_id')->nullable();
            $table->string('adset_name')->nullable();
            $table->string('ad_id')->nullable();
            $table->string('ad_name')->nullable();
            $table->string('form_id')->nullable();
            $table->string('form_name')->nullable();

            $table->string('purpose', 20)->nullable();            // residence, investment, info
            $table->string('contact_preference', 20)->nullable(); // price_first, phone, office_visit
            $table->json('form_answers')->nullable();

            $table->string('priority', 10)->default('normal');    // low, normal, high
            $table->string('last_outcome', 30)->nullable();
            $table->unsignedSmallInteger('contact_attempts')->default(0);
            $table->timestamp('first_contact_at')->nullable();
            $table->timestamp('last_contact_at')->nullable();
            $table->timestamp('next_follow_up_at')->nullable();
            $table->string('lost_reason')->nullable();
            $table->json('tags')->nullable();
            $table->smallInteger('score')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('is_duplicate_of')->nullable()->constrained('leads')->nullOnDelete();

            $table->index(['project_id', 'status']);
            $table->index(['project_id', 'assigned_to', 'next_follow_up_at']);
            $table->index(['project_id', 'phone_normalized']);
            $table->index(['project_id', 'submitted_at']);
            $table->unique(['project_id', 'external_source', 'external_id'], 'leads_external_unique');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique('leads_external_unique');
            $table->dropIndex(['project_id', 'status']);
            $table->dropIndex(['project_id', 'assigned_to', 'next_follow_up_at']);
            $table->dropIndex(['project_id', 'phone_normalized']);
            $table->dropIndex(['project_id', 'submitted_at']);
            $table->dropConstrainedForeignId('is_duplicate_of');
            $table->dropColumn([
                'full_name', 'phone', 'phone_normalized', 'email',
                'external_source', 'external_id', 'platform',
                'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'form_id', 'form_name',
                'purpose', 'contact_preference', 'form_answers',
                'priority', 'last_outcome', 'contact_attempts', 'first_contact_at', 'last_contact_at',
                'next_follow_up_at', 'lost_reason', 'tags', 'score', 'submitted_at',
            ]);
        });
    }
};
