<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\Lead;
use App\Services\Crm\Sheet\SheetImporter;
use App\Services\Crm\Sheet\SheetLeadParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class SheetImportTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        $this->csv = file_get_contents(base_path('tests/Fixtures/meta_sheet_sample.csv'));
        config(['crm.sheet_id' => 'test-sheet-id']);
        \Illuminate\Support\Facades\Storage::fake('local');
    }

    /** Aktarımı HTTP ile başlatır ve (test ortamında yanıttan sonra çalışan) işin son durumunu döner */
    private function importViaHttp(array $body): array
    {
        $res = $this->postJson('/api/leads/import-sheet', $body, $this->h())->assertStatus(202);
        return $this->getJson('/api/leads/import-sheet/' . $res->json('job_id'), $this->h())->assertOk()->json('data');
    }

    public function test_parser_finds_header_merges_duplicate_rows_and_collects_notes(): void
    {
        $p = new SheetLeadParser();
        $leads = $p->parse($this->csv);

        $this->assertSame(7, $p->dataRows);
        $this->assertCount(6, $leads);
        $this->assertSame(0, $p->leadIdColumn);

        $mehmet = collect($leads)->firstWhere('id', '900000000000003');
        $this->assertSame(['High Intent'], $mehmet['outcome_texts']);
        $this->assertSame(['cvp yok', 'meşgul'], $mehmet['notes']);
        $this->assertCount(2, $mehmet['row_numbers']);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $r = app(SheetImporter::class)->import($this->csv, $this->project->id, ['dry_run' => true]);
        $this->assertSame(5, $r['leads_created']);
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
        $this->assertSame(0, Customer::withoutGlobalScopes()->count());
    }

    public function test_import_maps_fields_statuses_and_is_idempotent(): void
    {
        $importer = app(SheetImporter::class);
        $r = $importer->import($this->csv, $this->project->id);

        $this->assertSame(5, $r['leads_created']);
        $this->assertSame(1, $r['leads_updated']);      // aynı telefonla tekrar başvuru
        $this->assertSame(1, $r['reapplied']);
        $this->assertSame(0, $r['outcome_unknown_ratio'] > 0.02 ? 1 : 0);

        $ayse = Lead::withoutGlobalScopes()->where('external_id', '900000000000002')->first();
        $this->assertSame('lost', $ayse->status);
        $this->assertSame('Bütçe uygun değil', $ayse->lost_reason);
        $this->assertSame('residence', $ayse->purpose);
        $this->assertSame('price_first', $ayse->contact_preference);
        $this->assertSame('5300000002', $ayse->phone_normalized);
        $this->assertSame('3', $ayse->campaign_id);
        $this->assertSame(3, $ayse->contact_attempts);

        $mehmet = Lead::withoutGlobalScopes()->where('external_id', '900000000000003')->first();
        $this->assertSame('high', $mehmet->priority);
        $this->assertSame('unreachable', $mehmet->status);
        $this->assertSame('busy', $mehmet->last_outcome);
        $this->assertSame('Interest', $mehmet->adset_name, 'Meta yetki hatası metni yerine sonraki satırdaki gerçek ad kullanılmalı');
        $this->assertSame('investment', $mehmet->purpose);
        $this->assertSame('fb', $mehmet->platform);

        $this->assertSame('invalid', Lead::withoutGlobalScopes()->where('external_id', '900000000000004')->value('status'));
        $randevu = Lead::withoutGlobalScopes()->where('external_id', '900000000000005')->first();
        $this->assertSame('appointment', $randevu->status);
        $note = Activity::withoutGlobalScopes()->where('lead_id', $randevu->id)->where('notes', 'like', '%20.10%')->first();
        $this->assertSame('10-20', $note->occurred_at->format('m-d'));

        $new = Lead::withoutGlobalScopes()->where('external_id', '900000000000001')->first();
        $this->assertSame('new', $new->status);
        $this->assertNull($new->email, 'Meta gizli e-postası saklanmamalı');
        $this->assertSame('office_visit', $new->contact_preference);

        // İkinci çalıştırma hiçbir şey eklememeli
        $leadCount = Lead::withoutGlobalScopes()->count();
        $actCount = Activity::withoutGlobalScopes()->count();
        $r2 = $importer->import($this->csv, $this->project->id);
        $this->assertSame(0, $r2['leads_created']);
        $this->assertSame(0, $r2['notes_added']);
        $this->assertSame($leadCount, Lead::withoutGlobalScopes()->count());
        $this->assertSame($actCount, Activity::withoutGlobalScopes()->count());
    }

    public function test_merges_into_existing_core_lead_without_duplicating(): void
    {
        $c = $this->makeCustomer(['phone' => '0530 000 00 02']);
        $lead = $this->makeLead(['customer_id' => $c->id, 'status' => 'proposal', 'external_source' => 'basak']);
        Activity::create(['project_id' => $this->project->id, 'lead_id' => $lead->id, 'type' => 'note', 'subject' => 'Başak',
            'notes' => 'Görüşüldü. Katalog iletildi.', 'is_completed' => true]);

        app(SheetImporter::class)->import($this->csv, $this->project->id);

        $lead->refresh();
        $this->assertSame('proposal', $lead->status, 'CORE durumu geri alınmamalı');
        $this->assertSame('900000000000002', $lead->external_id);
        $notes = $this->notesOf($lead);
        $this->assertContains('bütçe uygun değil', $notes);
        $this->assertNotContains('katalog iletildi', $notes, 'Başak notunda geçen not tekrar eklenmemeli');
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('phone_normalized', '5300000002')->orWhere('customer_id', $c->id)->count());
    }

    public function test_since_filter(): void
    {
        $r = app(SheetImporter::class)->import($this->csv, $this->project->id, ['since' => now()->setDate(2026, 12, 1)]);
        $this->assertSame(1, $r['leads_created']);
        $this->assertSame(5, $r['skipped_by_since']);
    }

    public function test_artisan_command_dry_run(): void
    {
        $this->artisan('leads:import-sheet', [
            'path' => base_path('tests/Fixtures/meta_sheet_sample.csv'), '--project' => $this->project->id, '--dry-run' => true,
        ])->expectsOutputToContain('DENEME ÇALIŞTIRMASI')->assertSuccessful();
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_http_endpoint_dry_run_then_real_and_sheet_download(): void
    {
        $st = $this->importViaHttp(['source' => 'csv', 'csv' => $this->csv, 'dry_run' => true]);
        $this->assertSame('done', $st['status']);
        $this->assertTrue($st['report']['dry_run']);
        $this->assertSame(5, $st['report']['leads_created']);
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());

        $st = $this->importViaHttp(['source' => 'csv', 'csv' => $this->csv, 'dry_run' => false]);
        $this->assertSame(5, $st['report']['leads_created']);
        $this->assertSame(5, Lead::withoutGlobalScopes()->count());
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->files('imports'), 'Yüklenen CSV iş bitince silinmeli');

        \Illuminate\Support\Facades\Http::fake(['docs.google.com/*' => \Illuminate\Support\Facades\Http::response($this->csv)]);
        $st = $this->importViaHttp(['source' => 'sheet', 'dry_run' => true]);
        $this->assertSame(0, $st['report']['leads_created']);
        $this->assertSame(6, $st['report']['leads_unchanged']);
        $this->assertSame(6, $st['processed']);
        \Illuminate\Support\Facades\Http::assertSent(fn($r) => str_contains($r->url(), '/export?format=csv&gid=0'));
    }

    public function test_http_endpoint_reports_private_sheet_and_forbids_sales(): void
    {
        \Illuminate\Support\Facades\Http::fake(['docs.google.com/*' => \Illuminate\Support\Facades\Http::response('<html>login</html>')]);
        $st = $this->importViaHttp(['source' => 'sheet']);
        $this->assertSame('failed', $st['status']);
        $this->assertStringContainsString('HTML', $st['error']);

        \Laravel\Sanctum\Sanctum::actingAs($this->makeSalesUser());
        $this->postJson('/api/leads/import-sheet', ['source' => 'csv', 'csv' => $this->csv], $this->h())->assertForbidden();
    }

    public function test_status_of_other_project_job_is_not_visible(): void
    {
        $res = $this->postJson('/api/leads/import-sheet', ['source' => 'csv', 'csv' => $this->csv, 'dry_run' => true], $this->h())->assertStatus(202);
        $other = \App\Models\Project::create(['name' => 'Başka']);
        $this->getJson('/api/leads/import-sheet/' . $res->json('job_id'), ['X-Project-Id' => (string) $other->id])->assertNotFound();
    }

    public function test_user_with_settings_permission_can_import(): void
    {
        \Spatie\Permission\Models\Permission::findOrCreate('module.settings', 'web');
        $u = $this->makeSalesUser('Ayarcı');
        $u->givePermissionTo('module.settings');
        \Laravel\Sanctum\Sanctum::actingAs($u);
        $this->assertSame('done', $this->importViaHttp(['source' => 'csv', 'csv' => $this->csv, 'dry_run' => true])['status']);
    }

    public function test_pasted_header_remnant_in_first_data_row_is_ignored(): void
    {
        // Canlı Sheet'teki gibi: ilk veri satırının sağına ikinci bir başlık satırı yapıştırılmış
        $lines = explode("\n", $this->csv);
        $lines[0] = rtrim($lines[0], ',') . ',id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name';
        $csv = implode("\n", $lines);

        $r = app(SheetImporter::class)->import($csv, $this->project->id, ['dry_run' => true]);
        $this->assertSame([], $r['warnings']);
        $this->assertSame(5, $r['leads_created']);
        $this->assertGreaterThan(0, $r['notes_added']);
        $this->assertSame(1, $r['status_counts']['lost'] ?? 0);

        app(SheetImporter::class)->import($csv, $this->project->id);
        $first = Lead::withoutGlobalScopes()->where('external_id', '900000000000001')->first();
        $this->assertSame('5300000001', $first->phone_normalized);
        $this->assertSame([], $this->notesOf($first), 'Başlık kalıntıları not olarak eklenmemeli');
    }

    public function test_missing_priority_column_produces_warning(): void
    {
        $csv = str_replace(',Priority,', ',Oncelik,', $this->csv);
        $r = app(SheetImporter::class)->import($csv, $this->project->id, ['dry_run' => true]);
        $this->assertNotEmpty($r['warnings']);
    }

    public function test_replace_deletes_existing_leads_except_ones_with_offers_and_reuses_customers(): void
    {
        $c = $this->makeCustomer(['phone' => '0530 000 00 02']);
        $old = $this->makeLead(['customer_id' => $c->id, 'status' => 'qualified']);
        $other = $this->makeLead(['title' => 'Sheet dışı eski kayıt']);
        $withOffer = $this->makeLead(['title' => 'Teklifli', 'phone' => '5300000005', 'status' => 'proposal']);
        \App\Models\Offer::withoutGlobalScopes()->create([
            'project_id' => $this->project->id, 'lead_id' => $withOffer->id, 'customer_id' => $c->id, 'offer_no' => 'OFR-9', 'status' => 'sent',
        ]);

        $dry = app(SheetImporter::class)->import($this->csv, $this->project->id, ['dry_run' => true, 'replace' => true]);
        $this->assertSame(2, $dry['deleted_leads']);
        $this->assertSame(1, $dry['kept_with_offers']);
        $this->assertSame(3, Lead::withoutGlobalScopes()->count(), 'Deneme çalıştırması hiçbir şey silmemeli');

        app(SheetImporter::class)->import($this->csv, $this->project->id, ['replace' => true]);

        $this->assertNull(Lead::withoutGlobalScopes()->find($old->id));
        $this->assertNull(Lead::withoutGlobalScopes()->find($other->id));
        $kept = Lead::withoutGlobalScopes()->find($withOffer->id);
        $this->assertNotNull($kept);
        $this->assertSame('proposal', $kept->status, 'Teklifli lead korunur, durumu geri alınmaz');
        $this->assertSame('900000000000005', $kept->external_id);

        $ayse = Lead::withoutGlobalScopes()->where('external_id', '900000000000002')->first();
        $this->assertSame($c->id, $ayse->customer_id, 'Mevcut müşteri kartı yeniden kullanılmalı');
        $this->assertSame('lost', $ayse->status);
        // 6 benzersiz başvuru: biri Ayşe'nin tekrar başvurusu (birleşir) → 5 lead
        $this->assertSame(5, Lead::withoutGlobalScopes()->count());
    }

    public function test_replace_via_http_requires_admin_and_confirmation(): void
    {
        $this->postJson('/api/leads/import-sheet', ['source' => 'csv', 'csv' => $this->csv, 'dry_run' => false, 'replace' => true], $this->h())
            ->assertUnprocessable();
        $st = $this->importViaHttp(['source' => 'csv', 'csv' => $this->csv, 'dry_run' => false, 'replace' => true, 'confirm' => 'SİL']);
        $this->assertTrue($st['report']['replace']);

        $pm = $this->makeSalesUser('PM');
        \Spatie\Permission\Models\Role::findOrCreate('Project Manager', 'web');
        $pm->assignRole('Project Manager');
        \Laravel\Sanctum\Sanctum::actingAs($pm);
        $this->postJson('/api/leads/import-sheet', ['source' => 'csv', 'csv' => $this->csv, 'dry_run' => true, 'replace' => true], $this->h())
            ->assertForbidden();
    }

    public function test_leads_before_note_taking_started_are_marked_contacted(): void
    {
        // Not tutmaya 07.07.2026'da başlanmış (fixture'daki ilk notlu başvuru); öncesinde notsuz bir lead ekle
        $csv = $this->csv . "\nl:900000000000007,2026-06-20T10:00:00-05:00,ag:1,Video 1,as:2,Interest,c:3,Lead - 06.07.26,f:4,06.07.26,false,ig,oturum_için,önce_fiyat_ve_ödeme_bilgisi_almak_istiyorum,Eski Dönem,p:+905300000007,,CREATED,,,,,,,,";

        $r = app(SheetImporter::class)->import($csv, $this->project->id);
        $this->assertSame(1, $r['assumed_contacted']);
        $this->assertStringStartsWith('2026-07-07', $r['notes_started_at']);

        $old = Lead::withoutGlobalScopes()->where('external_id', '900000000000007')->first();
        $this->assertSame('contacted', $old->status);
        $this->assertSame(['not-oncesi-donem'], $old->tags);
        $this->assertSame(0, $old->contact_attempts, 'Deneme sayısı uydurulmaz');
        $this->assertTrue(Activity::withoutGlobalScopes()->where('lead_id', $old->id)->where('subject', 'Eski dönem kaydı')->exists());

        // Not tutulmaya başlandıktan sonra gelen notsuz lead Yeni kalır
        $this->assertSame('new', Lead::withoutGlobalScopes()->where('external_id', '900000000000001')->value('status'));

        // Kural kapatılabilir
        $r2 = app(SheetImporter::class)->import($csv, $this->project->id, ['dry_run' => true, 'replace' => true, 'assume_contacted_before_notes' => false]);
        $this->assertSame(0, $r2['assumed_contacted']);
    }

    public function test_meta_test_leads_are_skipped(): void
    {
        $csv = $this->csv . "\nl:900000000000008,2026-12-14T01:25:41-05:00,,,,,,,f:4,06.07.26,true,,<test lead: dummy data>,<test lead: dummy data>,<test lead: dummy data for adı_soyadı>,p:<test lead: dummy data for telefon>,test@meta.com,CREATED,,,,,,,,";
        $r = app(SheetImporter::class)->import($csv, $this->project->id);
        $this->assertSame(1, $r['skipped_test_leads']);
        $this->assertNull(Lead::withoutGlobalScopes()->where('external_id', '900000000000008')->first());
    }

    public function test_manual_rows_without_lead_id_are_imported_and_merged(): void
    {
        $csv = $this->csv
            // Elle eklenmiş, Meta'dan da gelmiş kişi (Ayşe, 0530 000 00 02) — "1" yer tutucular, not var
            . "\n,1,1,1,1,1,1,1,1,1,1,1,oturum_için,önce_fiyat_ve_ödeme_bilgisi_almak_istiyorum,Ayşe Deneme,905300000002,ayse@example.com,,eşiyle konuşacak,,,,,,,"
            // Elle eklenmiş yeni kişi, tarihi yok
            . "\n,1,1,1,1,1,1,1,1,1,1,1,sadece_bilgi_almak_istiyorum,telefon_ile_bilgi_almak_istiyorum.,Yeni Elle,905300000099,yeni@example.com,,,,,,,,,";

        $r = app(SheetImporter::class)->import($csv, $this->project->id);
        $this->assertSame(2, $r['manual_rows']);

        $ayse = Lead::withoutGlobalScopes()->where('external_id', '900000000000002')->first();
        $this->assertContains('eşiyle konuşacak', $this->notesOf($ayse));
        $this->assertFalse(Activity::withoutGlobalScopes()->where('lead_id', $ayse->id)->where('subject', 'Tahmini tarih')->exists());
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('phone_normalized', '5300000002')->count());

        $new = Lead::withoutGlobalScopes()->where('phone_normalized', '5300000099')->first();
        $this->assertNotNull($new);
        $this->assertNull($new->external_id);
        $this->assertNull($new->platform, '"1" yer tutucusu platform olarak kaydedilmemeli');
        $this->assertSame('info', $new->purpose);
        $this->assertSame('new', $new->status);
        // Tarih: Sheet'te kendinden önceki tarihli satırdan (fixture'daki son Meta satırı 11.07.2026)
        $this->assertSame('2026-07-11', $new->submitted_at->format('Y-m-d'));
        $this->assertTrue(Activity::withoutGlobalScopes()->where('lead_id', $new->id)->where('subject', 'Tahmini tarih')->exists());

        // İkinci çalıştırma tekrar oluşturmaz
        $r2 = app(SheetImporter::class)->import($csv, $this->project->id);
        $this->assertSame(0, $r2['leads_created']);
        $this->assertSame(0, $r2['notes_added']);
    }

    public function test_scheduled_sync_imports_new_rows_only_after_ui_import_selects_project(): void
    {
        \Illuminate\Support\Facades\Http::fake(['docs.google.com/*' => \Illuminate\Support\Facades\Http::sequence()
            ->push($this->csv)->push($this->csv)->push($this->csv . "\nl:900000000000010,2026-12-15T10:00:00-05:00,ag:1,Video 1,as:2,Interest,c:3,Lead - 06.07.26,f:4,06.07.26,false,ig,oturum_için,önce_fiyat_ve_ödeme_bilgisi_almak_istiyorum,Yeni Gelen,p:+905300000010,,CREATED,,,,,,,,")]);

        // Hedef proje yokken senkron kapalı
        $this->artisan('leads:sync-sheet')->expectsOutputToContain('kapalı')->assertSuccessful();

        // Arayüzden kayıtlı Sheet ile gerçek aktarım → proje senkron hedefi olur
        $this->assertSame('done', $this->importViaHttp(['source' => 'sheet', 'dry_run' => false])['status']);
        $this->getJson('/api/leads/sheet-sync', $this->h())->assertOk()
            ->assertJsonPath('data.project_id', $this->project->id)->assertJsonPath('data.is_current_project', true);
        $count = Lead::withoutGlobalScopes()->count();

        // İçerik aynı → hiçbir şey yapılmaz (ilk senkron hash'i kaydeder)
        $this->artisan('leads:sync-sheet')->assertSuccessful();
        $this->assertSame($count, Lead::withoutGlobalScopes()->count());

        // Yeni satır geldi → yalnızca o eklenir
        $this->artisan('leads:sync-sheet')->expectsOutputToContain('Yeni lead: 1')->assertSuccessful();
        $this->assertSame($count + 1, Lead::withoutGlobalScopes()->count());
        $this->assertTrue(\App\Models\Setting::get('crm.sheet_last_sync')['ok']);
    }
}
