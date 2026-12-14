<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\Project;
use App\Services\Crm\LeadData;
use App\Services\Crm\LeadIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class LeadTransferTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    private Project $nest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        $this->nest = Project::create(['name' => 'Nest']);
    }

    private function zenithLead(): Lead
    {
        $c = $this->makeCustomer(['phone' => '0530 000 00 02', 'email' => 'ayse@example.com']);
        $lead = $this->makeLead([
            'customer_id' => $c->id, 'title' => 'Ayşe Deneme', 'full_name' => 'Ayşe Deneme', 'phone' => '+905300000002',
            'status' => 'contacted', 'external_source' => 'sheet', 'external_id' => '900000000000002',
            'campaign_name' => 'Lead - 06.07.26', 'priority' => 'high',
        ]);
        Activity::create(['project_id' => $this->project->id, 'lead_id' => $lead->id, 'type' => 'note',
            'subject' => 'Not', 'notes' => 'Nest projesiyle ilgileniyor', 'is_completed' => true]);
        return $lead;
    }

    public function test_moves_lead_with_notes_and_keeps_campaign(): void
    {
        $lead = $this->zenithLead();

        $res = $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->nest->id, 'note' => '2+1 istiyor'], $this->h())
            ->assertOk()->assertJsonPath('merged', false)->assertJsonPath('project.name', 'Nest');

        $lead->refresh();
        $this->assertSame($this->nest->id, $lead->project_id);
        $this->assertSame($this->project->id, $lead->transferred_from_project_id);
        $this->assertSame('Lead - 06.07.26', $lead->campaign_name);
        $this->assertSame('contacted', $lead->status);

        $customer = Customer::withoutGlobalScopes()->find($lead->customer_id);
        $this->assertSame($this->nest->id, $customer->project_id, 'Müşteri hedef projede eşlenmeli/oluşturulmalı');

        $acts = Activity::withoutGlobalScopes()->where('lead_id', $lead->id)->get();
        $this->assertTrue($acts->every(fn($a) => $a->project_id === $this->nest->id));
        $this->assertTrue($acts->contains(fn($a) => $a->subject === 'Proje aktarımı' && str_contains($a->notes, 'Zenith Edremit projesinden Nest')));
        $this->assertSame('Zenith Edremit', $res->json('data.transferred_from.name'));

        // Kaynak projenin listesinde görünmez, hedef projede görünür
        $this->getJson('/api/leads', $this->h())->assertJsonPath('meta.total', 0);
        $this->getJson('/api/leads', ['X-Project-Id' => (string) $this->nest->id])->assertJsonPath('meta.total', 1);
    }

    public function test_merges_into_existing_lead_in_target_project(): void
    {
        $lead = $this->zenithLead();
        $existing = Lead::withoutGlobalScopes()->create([
            'project_id' => $this->nest->id, 'title' => 'Ayşe (Nest)', 'phone' => '5300000002', 'status' => 'appointment',
        ]);

        $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->nest->id], $this->h())
            ->assertOk()->assertJsonPath('merged', true)->assertJsonPath('data.id', $existing->id);

        $this->assertNull(Lead::withoutGlobalScopes()->find($lead->id));
        $existing->refresh();
        $this->assertSame('appointment', $existing->status);
        $this->assertSame('high', $existing->priority);
        $this->assertContains('Nest projesiyle ilgileniyor', $this->notesOf($existing));
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
    }

    public function test_sheet_sync_after_transfer_does_not_recreate_lead_in_source_project(): void
    {
        $lead = $this->zenithLead();
        $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->nest->id], $this->h())->assertOk();

        $r = app(LeadIngestService::class)->ingest(new LeadData(
            projectId: $this->project->id, externalSource: 'sheet', externalId: '900000000000002',
            fullName: 'Ayşe Deneme', phone: 'p:+905300000002',
            notes: [['text' => 'hafta sonu nest için gelecek']],
        ));

        $this->assertSame($lead->id, $r->lead->id);
        $this->assertSame(1, Lead::withoutGlobalScopes()->count());
        $this->assertSame($this->nest->id, $lead->fresh()->project_id);
        $this->assertContains('hafta sonu nest için gelecek', $this->notesOf($lead));
    }

    public function test_rejects_lead_with_offer_same_project_and_no_access(): void
    {
        $lead = $this->zenithLead();

        $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->project->id], $this->h())->assertUnprocessable();

        $sales = $this->makeSalesUser();
        Sanctum::actingAs($sales);
        $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->nest->id], $this->h())->assertForbidden();

        Sanctum::actingAs($this->admin);
        Offer::withoutGlobalScopes()->create([
            'project_id' => $this->project->id, 'lead_id' => $lead->id, 'customer_id' => $lead->customer_id,
            'offer_no' => 'OFR-1', 'status' => 'draft',
        ]);
        $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->nest->id], $this->h())
            ->assertUnprocessable()->assertJsonValidationErrors('project_id');
    }

    public function test_keeps_assignee_only_if_they_have_access_to_target(): void
    {
        $lead = $this->zenithLead();
        $sales = $this->makeSalesUser(); // yalnızca Zenith'e erişimi var
        $lead->update(['assigned_to' => $sales->id]);

        $this->postJson("/api/leads/{$lead->id}/transfer", ['project_id' => $this->nest->id], $this->h())->assertOk();
        $this->assertNull($lead->fresh()->assigned_to);
    }
}
