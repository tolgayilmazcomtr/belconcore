<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class LeadSourceApiTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_crud(): void
    {
        $u = $this->makeSalesUser();
        $id = $this->postJson('/api/lead-sources', [
            'type' => 'sheet', 'name' => 'Zenith Sheet', 'assignment_strategy' => 'round_robin', 'assignee_pool' => [$u->id],
        ], $this->h())->assertCreated()->json('data.id');

        $this->getJson('/api/lead-sources', $this->h())->assertOk()->assertJsonCount(1, 'data');
        $this->putJson("/api/lead-sources/{$id}", ['assignment_strategy' => 'fixed', 'default_assignee_id' => $u->id], $this->h())
            ->assertOk()->assertJsonPath('data.assignment_strategy', 'fixed');
        $this->deleteJson("/api/lead-sources/{$id}", [], $this->h())->assertNoContent();
    }

    public function test_sales_cannot_create(): void
    {
        \Laravel\Sanctum\Sanctum::actingAs($this->makeSalesUser());
        $this->postJson('/api/lead-sources', ['type' => 'sheet', 'name' => 'x'], $this->h())->assertForbidden();
    }
}
