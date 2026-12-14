<?php

namespace Tests\Feature;

use App\Models\Activity;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class CrmDashboardTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00', 'Europe/Istanbul'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_kpis_series_and_previous_period(): void
    {
        $tz = 'Europe/Istanbul';
        // Bu dönem (13–14 Aralık): 3 lead
        $a = $this->makeLead(['submitted_at' => Carbon::parse('2026-12-13 10:00', $tz), 'platform' => 'ig', 'priority' => 'high']);
        $b = $this->makeLead(['submitted_at' => Carbon::parse('2026-12-14 09:00', $tz), 'platform' => 'fb']);
        $c = $this->makeLead(['submitted_at' => Carbon::parse('2026-12-14 23:30', $tz), 'platform' => 'ig']); // TR saatiyle 14'ü
        // Önceki dönem (11–12 Aralık): 1 lead
        $this->makeLead(['submitted_at' => Carbon::parse('2026-12-11 10:00', $tz)]);

        // Görüşmeler: a ile 2 kez (cevap yok, sonra görüşüldü), b ile 1 kez
        $this->postJson("/api/leads/{$a->id}/log-call", ['outcome' => 'no_answer'], $this->h())->assertOk();
        $this->postJson("/api/leads/{$a->id}/log-call", ['outcome' => 'appointment_set'], $this->h())->assertOk();
        $this->postJson("/api/leads/{$b->id}/log-call", ['outcome' => 'answered'], $this->h())->assertOk();
        // Sistem notu görüşme sayılmaz
        Activity::create(['project_id' => $this->project->id, 'lead_id' => $c->id, 'type' => 'system', 'subject' => 'x', 'is_completed' => true, 'source' => 'system']);

        $d = $this->getJson('/api/crm/dashboard?from=2026-12-13&to=2026-12-14', $this->h())->assertOk()->json('data');

        $this->assertSame(2, $d['range']['days']);
        $this->assertSame('2026-12-11', $d['range']['prev_from']);
        $this->assertSame(3, $d['kpis']['leads_in']);
        $this->assertSame(1, $d['kpis']['high_intent_in']);
        $this->assertSame(2, $d['kpis']['contacted_leads']);
        $this->assertSame(2, $d['kpis']['reached_leads']);
        $this->assertSame(3, $d['kpis']['contact_actions']);
        $this->assertSame(1, $d['kpis']['appointments']);
        $this->assertSame(1, $d['previous']['leads_in']);
        $this->assertSame(0, $d['previous']['contact_actions']);

        $points = collect($d['series']['points'])->keyBy('date');
        $this->assertSame(1, $points['2026-12-13']['leads']);
        $this->assertSame(2, $points['2026-12-14']['leads']);
        $this->assertSame(2, $points['2026-12-14']['contacted']);

        $platforms = collect($d['breakdowns']['platform'])->keyBy('key');
        $this->assertSame(2, $platforms['Instagram']['leads']);
        $this->assertSame(1, $platforms['Instagram']['appointment_plus']);

        $this->assertSame(2, $d['snapshot']['uncontacted']); // c ve önceki dönemdeki lead
        $this->assertSame('appointment_set', collect($d['outcomes'])->firstWhere('outcome', 'appointment_set')['outcome']);
        $this->assertSame(1, $d['heatmap'][0][23], 'Pazartesi 23:30 (TR) hücresi');
        $this->assertNotEmpty($d['recent']);
        $this->assertSame('Yönetici', $d['team'][0]['name']);
        $this->assertSame(3, $d['team'][0]['actions']);
    }

    public function test_default_range_is_last_30_days_and_all_range(): void
    {
        $this->makeLead(['submitted_at' => Carbon::parse('2026-07-01 10:00', 'Europe/Istanbul')]);
        $d = $this->getJson('/api/crm/dashboard', $this->h())->assertOk()->json('data');
        $this->assertSame(30, $d['range']['days']);
        $this->assertSame(0, $d['kpis']['leads_in']);

        $all = $this->getJson('/api/crm/dashboard?range=all', $this->h())->assertOk()->json('data');
        $this->assertSame('2026-07-01', $all['range']['from']);
        $this->assertSame(1, $all['kpis']['leads_in']);
        $this->assertSame('week', $all['series']['granularity']);
    }
}
