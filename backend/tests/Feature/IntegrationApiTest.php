<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class IntegrationApiTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_admin_issues_key_and_external_system_posts_lead(): void
    {
        $res = $this->postJson('/api/integrations', ['name' => 'n8n'], $this->h())->assertCreated();
        $key = $res->json('api_key');
        $this->assertStringStartsWith('bc_', $key);
        $this->assertArrayNotHasKey('hashed_key', $res->json('data'));

        $payload = ['external_source' => 'meta', 'external_id' => 'l:555', 'full_name' => 'Deniz', 'phone' => '+905301112244', 'priority' => 'high'];

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/integrations/leads', $payload, ['X-Api-Key' => $key])->assertStatus(202);
        $this->postJson('/api/integrations/leads', $payload, ['X-Api-Key' => $key])->assertStatus(202);

        $leads = Lead::withoutGlobalScopes()->get();
        $this->assertCount(1, $leads, 'Aynı lead iki kez gönderilince mükerrer oluşmamalı');
        $this->assertSame($this->project->id, $leads[0]->project_id);
        $this->assertSame('high', $leads[0]->priority);
        $this->assertNotNull(Integration::first()->last_used_at);
    }

    public function test_rejects_missing_invalid_or_revoked_key(): void
    {
        $this->postJson('/api/integrations/leads', ['phone' => '5050000000'])->assertUnauthorized();
        $this->postJson('/api/integrations/leads', ['phone' => '5050000000'], ['X-Api-Key' => 'bc_wrong'])->assertUnauthorized();

        [$integration, $key] = Integration::issue($this->project->id, 'test');
        $integration->update(['is_active' => false]);
        $this->postJson('/api/integrations/leads', ['phone' => '5050000000'], ['X-Api-Key' => $key])->assertUnauthorized();
    }

    public function test_requires_phone_or_email(): void
    {
        [, $key] = Integration::issue($this->project->id, 'test');
        $this->postJson('/api/integrations/leads', ['full_name' => 'X'], ['X-Api-Key' => $key])->assertUnprocessable();
    }

    public function test_non_admin_cannot_manage_keys(): void
    {
        \Laravel\Sanctum\Sanctum::actingAs($this->makeSalesUser());
        $this->postJson('/api/integrations', ['name' => 'x'], $this->h())->assertForbidden();
    }
}
