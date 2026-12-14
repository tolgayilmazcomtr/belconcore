<?php

namespace Tests\Feature;

use App\Notifications\NewLeadAssigned;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_list_and_mark_read(): void
    {
        $lead = $this->makeLead(['title' => 'Deniz', 'priority' => 'high']);
        $this->admin->notify(new NewLeadAssigned($lead));
        $this->admin->notify(new NewLeadAssigned($lead));

        $res = $this->getJson('/api/notifications')->assertOk();
        $this->assertSame(2, $res->json('meta.unread_count'));
        $this->assertSame('lead.assigned', $res->json('data.0.type'));
        $this->assertStringContainsString('Deniz', $res->json('data.0.data.title'));

        $id = $res->json('data.0.id');
        $this->postJson("/api/notifications/{$id}/read")->assertOk();
        $this->assertSame(1, $this->getJson('/api/notifications')->json('meta.unread_count'));

        $this->postJson('/api/notifications/read-all')->assertOk();
        $this->assertSame(0, $this->getJson('/api/notifications')->json('meta.unread_count'));
    }
}
