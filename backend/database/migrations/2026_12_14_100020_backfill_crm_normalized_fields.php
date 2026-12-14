<?php

use App\Services\Crm\PhoneNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mevcut kayıtlar için türetilmiş alanları doldurur (yalnızca boş alanlar).
 * - customers.phone_normalized
 * - leads.full_name / phone / phone_normalized / email (bağlı müşteriden)
 * - leads.external_source = 'basak' (Başak CRM aktarımından gelenler)
 * - leads.submitted_at = created_at
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')->whereNull('phone_normalized')->whereNotNull('phone')
            ->orderBy('id')->chunkById(500, function ($rows) {
                foreach ($rows as $c) {
                    $n = PhoneNormalizer::normalize($c->phone);
                    if ($n) DB::table('customers')->where('id', $c->id)->update(['phone_normalized' => $n]);
                }
            });

        DB::table('leads')->orderBy('id')->chunkById(500, function ($leads) {
            $customerIds = $leads->pluck('customer_id')->filter()->unique();
            $customers = DB::table('customers')->whereIn('id', $customerIds)->get()->keyBy('id');
            foreach ($leads as $l) {
                $c = $l->customer_id ? ($customers[$l->customer_id] ?? null) : null;
                $upd = [];
                if ($c) {
                    $name = $c->company_name ?: trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? ''));
                    if (!$l->full_name && $name) $upd['full_name'] = $name;
                    if (!$l->phone && $c->phone) $upd['phone'] = $c->phone;
                    if (!$l->email && $c->email) $upd['email'] = $c->email;
                }
                $phone = $upd['phone'] ?? $l->phone;
                if (!$l->phone_normalized && $phone) {
                    $n = PhoneNormalizer::normalize($phone);
                    if ($n) $upd['phone_normalized'] = $n;
                }
                if ($l->external_source === 'manual' && $l->source === 'Başak CRM') $upd['external_source'] = 'basak';
                if (!$l->submitted_at) $upd['submitted_at'] = $l->created_at;
                if ($upd) DB::table('leads')->where('id', $l->id)->update($upd);
            }
        });
    }

    public function down(): void
    {
        // Türetilmiş veriler; kolonlar önceki migration'ların down()'unda kaldırılır.
    }
};
