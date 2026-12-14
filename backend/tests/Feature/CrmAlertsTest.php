<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class CrmAlertsTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        Carbon::setTestNow(Carbon::parse('2026-12-14 11:00', 'Europe/Istanbul'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sla_alert_sent_once_to_managers_and_assignee(): void
    {
        $sales = $this->makeSalesUser();
        $late = $this->makeLead(['submitted_at' => now()->subMinutes(45), 'assigned_to' => $sales->id, 'priority' => 'high']);
        $fresh = $this->makeLead(['submitted_at' => now()->subMinutes(10)]);
        $old = $this->makeLead(['submitted_at' => now()->subDays(5)]);          // 48 saatten eski: geçmiş kayıt
        $called = $this->makeLead(['submitted_at' => now()->subHour(), 'contact_attempts' => 1]);

        $this->artisan('crm:sla-check')->expectsOutputToContain('1 lead')->assertSuccessful();

        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertSame(1, $sales->notifications()->count());
        $n = $this->admin->notifications()->first()->data;
        $this->assertSame('lead.sla', $n['kind']);
        $this->assertSame($late->id, $n['lead_id']);
        $this->assertNotNull($late->fresh()->sla_alerted_at);
        $this->assertNull($fresh->fresh()->sla_alerted_at);
        $this->assertNull($old->fresh()->sla_alerted_at);
        $this->assertNull($called->fresh()->sla_alerted_at);

        // İkinci çalıştırma aynı lead için tekrar uyarmaz
        $this->artisan('crm:sla-check')->expectsOutputToContain('0 lead')->assertSuccessful();
        $this->assertSame(1, $this->admin->notifications()->count());
    }

    public function test_sla_respects_working_hours_and_settings(): void
    {
        $this->makeLead(['submitted_at' => now()->subHour()]);
        Carbon::setTestNow(Carbon::parse('2026-12-14 22:00', 'Europe/Istanbul'));
        $this->artisan('crm:sla-check')->expectsOutputToContain('Mesai dışı')->assertSuccessful();

        Carbon::setTestNow(Carbon::parse('2026-12-14 11:00', 'Europe/Istanbul'));
        Setting::put('crm.sla_enabled', false, $this->project->id);
        $this->artisan('crm:sla-check')->expectsOutputToContain('0 lead')->assertSuccessful();
    }

    public function test_settings_endpoint_and_assignment_rule(): void
    {
        $sales = $this->makeSalesUser();
        $this->getJson('/api/crm/settings', $this->h())->assertOk()
            ->assertJsonPath('data.sla_minutes', 30)->assertJsonPath('data.assignment.strategy', 'auto');

        $this->putJson('/api/crm/settings', [
            'sla_minutes' => 15,
            'assignment' => ['strategy' => 'fixed', 'default_assignee_id' => $sales->id],
        ], $this->h())->assertOk()->assertJsonPath('data.sla_minutes', 15)->assertJsonPath('data.assignment.strategy', 'fixed');

        $this->putJson('/api/crm/settings', ['assignment' => ['strategy' => 'auto']], $this->h())
            ->assertOk()->assertJsonPath('data.assignment.strategy', 'auto');

        \Laravel\Sanctum\Sanctum::actingAs($sales);
        $this->putJson('/api/crm/settings', ['sla_minutes' => 60], $this->h())->assertForbidden();
    }

    public function test_sync_sends_digest_for_unassigned_new_leads_and_keeps_history(): void
    {
        config(['crm.sheet_id' => 'x']);
        Setting::put('crm.sheet_project_id', $this->project->id);
        $csv = file_get_contents(base_path('tests/Fixtures/meta_sheet_sample.csv'));
        \Illuminate\Support\Facades\Http::fake(['docs.google.com/*' => \Illuminate\Support\Facades\Http::response($csv)]);

        $this->artisan('leads:sync-sheet')->assertSuccessful();

        $digest = $this->admin->notifications()->get()->firstWhere('data.kind', 'lead.digest');
        $this->assertNotNull($digest);
        $this->assertStringContainsString('5 yeni lead', $digest->data['title']);
        $this->assertCount(1, Setting::get('crm.sheet_sync_history'));
        $this->getJson('/api/crm/settings', $this->h())->assertJsonCount(1, 'data.sync_history');
    }
}
