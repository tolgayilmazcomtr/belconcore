<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class MessageTemplateTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_defaults_seeded_once_and_crud(): void
    {
        $list = $this->getJson('/api/message-templates', $this->h())->assertOk()->json('data');
        $this->assertCount(count(MessageTemplate::DEFAULTS), $list);
        $this->assertStringContainsString('{ad}', $list[0]['body']);

        $id = $this->postJson('/api/message-templates', ['title' => 'Bayram', 'body' => 'İyi bayramlar {ad}'], $this->h())
            ->assertCreated()->json('data.id');
        $this->putJson("/api/message-templates/{$id}", ['body' => 'Bayramınız kutlu olsun {ad}'], $this->h())
            ->assertOk()->assertJsonPath('data.body', 'Bayramınız kutlu olsun {ad}');

        // Kullanıcı hepsini silerse örnekler geri gelmez
        foreach ($this->getJson('/api/message-templates', $this->h())->json('data') as $t) {
            $this->deleteJson("/api/message-templates/{$t['id']}", [], $this->h())->assertNoContent();
        }
        $this->getJson('/api/message-templates', $this->h())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_templates_are_project_scoped(): void
    {
        $this->getJson('/api/message-templates', $this->h())->assertOk();
        $other = \App\Models\Project::create(['name' => 'Nest']);
        $ids = collect($this->getJson('/api/message-templates', ['X-Project-Id' => (string) $other->id])->json('data'))->pluck('project_id')->unique()->all();
        $this->assertSame([$other->id], $ids);
    }

    public function test_whatsapp_log_creates_contact_activity_without_status_change(): void
    {
        $lead = $this->makeLead(['status' => 'new']);
        $this->postJson("/api/leads/{$lead->id}/whatsapp", ['message' => 'Merhaba Ayşe', 'title' => 'İlk temas'], $this->h())->assertCreated();

        $a = Activity::withoutGlobalScopes()->where('lead_id', $lead->id)->first();
        $this->assertSame('whatsapp', $a->type);
        $this->assertSame('WhatsApp mesajı: İlk temas', $a->subject);
        $lead->refresh();
        $this->assertSame('new', $lead->status);
        $this->assertNotNull($lead->last_contact_at);

        $this->getJson('/api/crm/dashboard', $this->h())->assertJsonPath('data.kpis.contact_actions', 1);
    }

    public function test_run_sync_requires_configuration(): void
    {
        config(['crm.sheet_id' => null]);
        $this->postJson('/api/leads/sheet-sync/run', [], $this->h())->assertUnprocessable();
    }
}
