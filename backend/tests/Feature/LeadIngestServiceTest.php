<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\Crm\CustomerMatcher;
use App\Services\Crm\LeadData;
use App\Services\Crm\LeadIngestService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class LeadIngestServiceTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    private function service(): LeadIngestService
    {
        return app(LeadIngestService::class);
    }

    private function data(array $o = []): LeadData
    {
        return new LeadData(...array_merge([
            'projectId'      => $this->project->id,
            'externalSource' => 'sheet',
            'externalId'     => 'l:111',
            'fullName'       => 'Ayşe Örnek',
            'phone'          => 'p:+905301112233',
            'email'          => 'ayse@example.com',
            'platform'       => 'ig',
            'submittedAt'    => Carbon::parse('2026-07-07 13:37:33', 'UTC'),
        ], $o));
    }

    public function test_creates_new_lead_and_customer(): void
    {
        $r = $this->service()->ingest($this->data(['notes' => [['text' => 'katalog iletildi']]]));

        $this->assertSame('created', $r->action);
        $this->assertTrue($r->customerCreated);
        $lead = $r->lead->fresh();
        $this->assertSame('5301112233', $lead->phone_normalized);
        $this->assertSame('Ayşe Örnek', $lead->title);
        $this->assertSame('Meta Reklam (Instagram)', $lead->source);
        $this->assertSame('2026-07-07 13:37:33', $lead->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, Customer::withoutGlobalScopes()->count());
        $this->assertSame(['katalog iletildi'], $this->notesOf($lead));
    }

    public function test_same_external_id_twice_creates_nothing_new(): void
    {
        $this->service()->ingest($this->data(['notes' => [['text' => 'cvp yok']]]));
        $r = $this->service()->ingest($this->data(['notes' => [['text' => 'cvp yok'], ['text' => 'hatırlatma yapıldı']]]));

        $this->assertSame('updated', $r->action);
        $this->assertSame(1, $r->notesAdded);
        $this->assertSame(1, $r->notesSkipped);
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
        $this->assertSame(1, Customer::withoutGlobalScopes()->count());

        $again = $this->service()->ingest($this->data(['notes' => [['text' => 'cvp yok'], ['text' => 'hatırlatma yapıldı']]]));
        $this->assertSame('unchanged', $again->action);
    }

    public function test_matches_existing_core_lead_by_customer_phone_and_only_adds_missing_notes(): void
    {
        // CORE'da Başak CRM'den gelmiş, telefonu yalnızca müşteride olan bir kayıt
        $customer = $this->makeCustomer(['phone' => '0530 111 22 33']);
        $lead = $this->makeLead([
            'customer_id' => $customer->id, 'status' => 'follow_up', 'source' => 'Başak CRM', 'external_source' => 'basak',
        ]);
        Activity::create([
            'project_id' => $this->project->id, 'lead_id' => $lead->id, 'type' => 'note',
            'subject' => 'Başak CRM Notu', 'notes' => "Görüşüldü. Katalog iletildi.\nBütçe uygun değil, eşiyle konuşacak",
            'is_completed' => true,
        ]);

        $r = $this->service()->ingest($this->data(['status' => 'contacted', 'notes' => [
            ['text' => 'görüşüldü - katalog iletildi'],          // Başak notunda var → atlanır
            ['text' => 'bütçe uygun değil eşiyle konuşacak'],    // Başak notunda var → atlanır
            ['text' => '20sinde gelecekler 20.10'],              // yeni → eklenir
        ]]));

        $this->assertSame('phone', $r->matchedBy);
        $this->assertSame($lead->id, $r->lead->id);
        $this->assertSame(1, $r->notesAdded);
        $this->assertSame(2, $r->notesSkipped);
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
        $this->assertSame(1, Customer::withoutGlobalScopes()->count());

        $lead->refresh();
        $this->assertSame('follow_up', $lead->status, 'CORE durumu geri alınmamalı');
        $this->assertSame('l:111', $lead->external_id);
        $this->assertSame('sheet', $lead->external_source);
        $this->assertSame('ig', $lead->platform);
        $this->assertSame('ayse@example.com', $customer->fresh()->email, 'Müşterinin boş e-postası doldurulmalı');
    }

    public function test_short_identical_notes_are_not_matched_by_substring(): void
    {
        $lead = $this->makeLead(['phone' => '5301112233']);
        Activity::create(['project_id' => $this->project->id, 'lead_id' => $lead->id, 'type' => 'note',
            'subject' => 'Not', 'notes' => 'cvp yok sonra tekrar aranacak', 'is_completed' => true]);

        $r = $this->service()->ingest($this->data(['notes' => [['text' => 'cvp yok']]]));
        $this->assertSame(1, $r->notesAdded);
    }

    public function test_matches_by_email_when_no_phone_match(): void
    {
        $lead = $this->makeLead(['email' => 'ayse@example.com']);
        $r = $this->service()->ingest($this->data(['phone' => null]));
        $this->assertSame('email', $r->matchedBy);
        $this->assertSame($lead->id, $r->lead->id);
    }

    public function test_new_status_is_applied_only_when_core_lead_is_new(): void
    {
        $lead = $this->makeLead(['phone' => '5301112233', 'status' => 'new']);
        $this->service()->ingest($this->data(['status' => 'unreachable', 'priority' => 'high', 'contactAttempts' => 2]));

        $lead->refresh();
        $this->assertSame('unreachable', $lead->status);
        $this->assertSame('high', $lead->priority);
        $this->assertSame(2, $lead->contact_attempts);
        $this->assertNotNull($lead->first_contact_at);
        $this->assertSame(2, $lead->statusHistories()->count());
    }

    public function test_prefers_newest_open_lead_when_phone_has_many(): void
    {
        $old = $this->makeLead(['phone' => '5301112233', 'status' => 'lost', 'created_at' => now()->subDays(5)]);
        $open = $this->makeLead(['phone' => '5301112233', 'status' => 'follow_up', 'created_at' => now()->subDays(10)]);
        $r = $this->service()->ingest($this->data());
        $this->assertSame($open->id, $r->lead->id);
    }

    public function test_reapply_with_new_external_id_adds_timeline_note_not_a_new_lead(): void
    {
        $this->service()->ingest($this->data());
        $r = $this->service()->ingest($this->data(['externalId' => 'l:222', 'submittedAt' => Carbon::parse('2026-09-01 10:00', 'UTC')]));

        $this->assertTrue($r->reapplied);
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
        $this->assertSame('l:111', $r->lead->fresh()->external_id);
        $this->assertTrue(Activity::withoutGlobalScopes()->where('subject', 'Tekrar başvuru')->exists());

        // Aynı tekrar başvuru ikinci kez işlenirse not çoğalmaz
        $this->service()->ingest($this->data(['externalId' => 'l:222', 'submittedAt' => Carbon::parse('2026-09-01 10:00', 'UTC')]));
        $this->assertSame(1, Activity::withoutGlobalScopes()->where('subject', 'Tekrar başvuru')->count());
    }

    public function test_round_robin_assignment_and_notification(): void
    {
        $a = $this->makeSalesUser('Ali');
        $b = $this->makeSalesUser('Banu');
        LeadSource::withoutGlobalScopes()->create([
            'project_id' => $this->project->id, 'type' => 'sheet', 'name' => 'Zenith Sheet',
            'assignment_strategy' => 'round_robin', 'assignee_pool' => [$a->id, $b->id],
        ]);

        $r1 = $this->service()->ingest($this->data(['externalId' => 'l:1', 'phone' => '5300000001', 'email' => null]));
        $r2 = $this->service()->ingest($this->data(['externalId' => 'l:2', 'phone' => '5300000002', 'email' => null]));
        $r3 = $this->service()->ingest($this->data(['externalId' => 'l:3', 'phone' => '5300000003', 'email' => null]), null, false);

        $this->assertSame($a->id, $r1->lead->assigned_to);
        $this->assertSame($b->id, $r2->lead->assigned_to);
        $this->assertSame($a->id, $r3->lead->assigned_to);
        $this->assertSame(1, $a->notifications()->count(), 'notify=false iken bildirim gitmemeli');
        $this->assertSame(1, $b->notifications()->count());
    }

    public function test_customer_matcher_ignores_meta_hidden_emails(): void
    {
        $m = app(CustomerMatcher::class);
        $this->assertNull($m->cleanEmail('blackhole-1@devnull.facebook.com'));
        $this->assertSame(['Ayşe Nur', 'Örnek'], CustomerMatcher::splitName('Ayşe Nur Örnek'));
        $this->assertSame(['Seda', null], CustomerMatcher::splitName('Seda'));
    }

    public function test_single_sales_user_gets_new_leads_when_no_rule(): void
    {
        $sales = $this->makeSalesUser('Tek Satışçı');
        $r = $this->service()->ingest($this->data(['externalId' => 'l:77', 'phone' => '5300000077', 'email' => null]));
        $this->assertSame($sales->id, $r->lead->assigned_to);
        $this->assertSame(1, $sales->notifications()->count());

        // Geçmiş aktarımda (assign=false) atama yapılmaz
        $r2 = $this->service()->ingest($this->data(['externalId' => 'l:78', 'phone' => '5300000078', 'email' => null]), null, false, false);
        $this->assertNull($r2->lead->assigned_to);

        // İkinci satışçı eklenince varsayılan atama durur
        $this->makeSalesUser('İkinci');
        $r3 = $this->service()->ingest($this->data(['externalId' => 'l:79', 'phone' => '5300000079', 'email' => null]));
        $this->assertNull($r3->lead->assigned_to);
    }
}
