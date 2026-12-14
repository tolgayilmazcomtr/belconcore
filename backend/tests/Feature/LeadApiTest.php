<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class LeadApiTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_index_is_paginated(): void
    {
        for ($i = 0; $i < 60; $i++) $this->makeLead(['title' => "L{$i}"]);

        $res = $this->getJson('/api/leads', $this->h())->assertOk();
        $this->assertCount(50, $res->json('data'));
        $this->assertSame(60, $res->json('meta.total'));

        $this->getJson('/api/leads?per_page=10&page=6', $this->h())->assertOk()->assertJsonCount(10, 'data');
    }

    public function test_index_filters_and_search(): void
    {
        $a = $this->makeLead(['title' => 'Mahmut Yalınkaya', 'phone' => '+905301112277', 'status' => 'new', 'priority' => 'high']);
        $b = $this->makeLead(['title' => 'Hakan', 'phone' => '5301112266', 'status' => 'contacted', 'next_follow_up_at' => now()->subHour()]);
        $c = $this->makeLead(['title' => 'Seda', 'status' => 'lost']);
        Activity::create(['project_id' => $this->project->id, 'lead_id' => $c->id, 'type' => 'note', 'subject' => 'Not',
            'notes' => 'Bütçe uygun değil', 'is_completed' => true]);

        $ids = fn($url) => collect($this->getJson($url, $this->h())->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$a->id], $ids('/api/leads?search=0530 111 22 77'));
        $this->assertSame([$a->id], $ids('/api/leads?search=yalınkaya'));
        $this->assertSame([$c->id], $ids('/api/leads?search=bütçe'));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $ids('/api/leads?status=new,contacted'));
        $this->assertSame([$a->id], $ids('/api/leads?priority=high'));
        $this->assertSame([$b->id], $ids('/api/leads?follow_up=overdue'));
        $this->assertSame([$a->id], $ids('/api/leads?uncontacted=1'));
        $this->assertSame([$c->id], $ids('/api/leads?has_notes=1'));
    }

    public function test_index_is_scoped_to_project(): void
    {
        $other = \App\Models\Project::create(['name' => 'Başka Proje']);
        $this->makeLead(['project_id' => $other->id]);
        $this->makeLead();
        $this->getJson('/api/leads', $this->h())->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_board_returns_all_statuses_with_counts(): void
    {
        for ($i = 0; $i < 5; $i++) $this->makeLead(['status' => 'new']);
        $this->makeLead(['status' => 'won', 'expected_value' => 1000000]);

        $res = $this->getJson('/api/leads/board?per_page=3', $this->h())->assertOk();
        $cols = collect($res->json('data'))->keyBy('status');

        $this->assertSame(Lead::STATUSES, collect($res->json('data'))->pluck('status')->all());
        $this->assertSame(5, $cols['new']['count']);
        $this->assertCount(3, $cols['new']['leads']);
        $this->assertEquals(1000000, $cols['won']['total_value']);

        $this->getJson('/api/leads/board/new?per_page=3&page=2', $this->h())->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/leads/board/nope', $this->h())->assertNotFound();
    }

    public function test_stats(): void
    {
        $this->makeLead(['status' => 'new', 'priority' => 'high']);
        $this->makeLead(['status' => 'follow_up', 'next_follow_up_at' => now()->subDay()]);
        $this->makeLead(['status' => 'follow_up', 'next_follow_up_at' => now()->endOfDay()->subMinute(), 'assigned_to' => $this->admin->id]);
        $this->makeLead(['status' => 'won']);

        $d = $this->getJson('/api/leads/stats', $this->h())->assertOk()->json('data');
        $this->assertSame(4, $d['total']);
        $this->assertSame(3, $d['open']);
        $this->assertSame(1, $d['uncontacted']);
        $this->assertSame(1, $d['high_intent_uncontacted']);
        $this->assertSame(1, $d['follow_up_overdue']);
        $this->assertSame(1, $d['follow_up_today']);
        $this->assertSame(1, $d['mine_open']);
        $this->assertSame(2, $d['by_status']['follow_up']);
    }

    public function test_log_call_updates_lead_and_suggests_status(): void
    {
        $lead = $this->makeLead(['status' => 'new']);

        $this->postJson("/api/leads/{$lead->id}/log-call", ['outcome' => 'no_answer'], $this->h())->assertOk();
        $lead->refresh();
        $this->assertSame('unreachable', $lead->status);
        $this->assertSame(1, $lead->contact_attempts);
        $this->assertNotNull($lead->first_contact_at);

        $follow = now()->addDay()->setTime(10, 0)->toIso8601String();
        $this->postJson("/api/leads/{$lead->id}/log-call", [
            'outcome' => 'answered', 'note' => 'Katalog istedi', 'next_follow_up_at' => $follow,
        ], $this->h())->assertOk()->assertJsonPath('data.status', 'follow_up');

        $lead->refresh();
        $this->assertSame(2, $lead->contact_attempts);
        $this->assertSame('answered', $lead->last_outcome);
        $this->assertNotNull($lead->next_follow_up_at);

        $this->postJson("/api/leads/{$lead->id}/log-call", ['outcome' => 'not_interested'], $this->h())->assertOk();
        $lead->refresh();
        $this->assertSame('lost', $lead->status);
        $this->assertSame('İlgilenmiyor', $lead->lost_reason);
        $this->assertNull($lead->next_follow_up_at, 'Kapanan lead takipte kalmamalı');

        $this->assertSame(3, Activity::withoutGlobalScopes()->where('lead_id', $lead->id)->where('type', 'call')->count());
        $this->assertSame(4, LeadStatusHistory::where('lead_id', $lead->id)->count()); // oluşturma + 3 geçiş
    }

    public function test_log_call_explicit_status_and_validation(): void
    {
        $lead = $this->makeLead(['status' => 'follow_up']);
        $this->postJson("/api/leads/{$lead->id}/log-call", ['outcome' => 'xyz'], $this->h())->assertUnprocessable();
        $this->postJson("/api/leads/{$lead->id}/log-call", ['outcome' => 'busy', 'new_status' => 'appointment'], $this->h())
            ->assertOk()->assertJsonPath('data.status', 'appointment');
    }

    public function test_update_status_writes_history_with_note(): void
    {
        $lead = $this->makeLead();
        $this->putJson("/api/leads/{$lead->id}/status", ['status' => 'lost', 'lost_reason' => 'Bütçe', 'note' => 'Fiyat yüksek'], $this->h())->assertOk();
        $h = LeadStatusHistory::where('lead_id', $lead->id)->latest('id')->first();
        $this->assertSame('new', $h->from_status);
        $this->assertSame('lost', $h->to_status);
        $this->assertSame('Fiyat yüksek', $h->note);
        $this->assertSame('Bütçe', $lead->fresh()->lost_reason);

        $this->putJson("/api/leads/{$lead->id}/status", ['status' => 'negotiating'], $this->h())->assertUnprocessable();
    }

    public function test_bulk_actions(): void
    {
        $sales = $this->makeSalesUser();
        $l1 = $this->makeLead();
        $l2 = $this->makeLead();

        $this->postJson('/api/leads/bulk', ['ids' => [$l1->id, $l2->id], 'action' => 'assign', 'payload' => ['assigned_to' => $sales->id]], $this->h())
            ->assertOk()->assertJsonPath('affected', 2);
        $this->postJson('/api/leads/bulk', ['ids' => [$l1->id], 'action' => 'tag', 'payload' => ['tag' => 'yatırımcı']], $this->h())->assertOk();
        $this->postJson('/api/leads/bulk', ['ids' => [$l1->id, $l2->id], 'action' => 'status', 'payload' => ['status' => 'contacted']], $this->h())->assertOk();

        $this->assertSame($sales->id, $l1->fresh()->assigned_to);
        $this->assertSame(['yatırımcı'], $l1->fresh()->tags);
        $this->assertSame('contacted', $l2->fresh()->status);

        $this->getJson('/api/leads?tags=yatırımcı', $this->h())->assertJsonPath('meta.total', 1);

        $this->postJson('/api/leads/bulk', ['ids' => [$l2->id], 'action' => 'delete'], $this->h())->assertOk();
        $this->assertNull(Lead::withoutGlobalScopes()->find($l2->id));
    }

    public function test_bulk_delete_forbidden_for_sales(): void
    {
        $sales = $this->makeSalesUser();
        \Laravel\Sanctum\Sanctum::actingAs($sales);
        $l = $this->makeLead();
        $this->postJson('/api/leads/bulk', ['ids' => [$l->id], 'action' => 'delete'], $this->h())->assertForbidden();
    }

    public function test_merge_moves_activities_and_removes_other(): void
    {
        $keep = $this->makeLead(['title' => 'Asıl', 'phone' => '5301112233']);
        $dup = $this->makeLead(['title' => 'Kopya', 'email' => 'x@y.com', 'external_source' => 'sheet', 'external_id' => 'l:9', 'priority' => 'high']);
        Activity::create(['project_id' => $this->project->id, 'lead_id' => $dup->id, 'type' => 'note', 'subject' => 'Not', 'notes' => 'eski not', 'is_completed' => true]);

        $this->postJson("/api/leads/{$keep->id}/merge/{$dup->id}", [], $this->h())->assertOk();

        $keep->refresh();
        $this->assertNull(Lead::withoutGlobalScopes()->find($dup->id));
        $this->assertSame('x@y.com', $keep->email);
        $this->assertSame('l:9', $keep->external_id);
        $this->assertSame('high', $keep->priority);
        $this->assertContains('eski not', $this->notesOf($keep));
    }

    public function test_timeline_merges_activities_status_changes(): void
    {
        $lead = $this->makeLead();
        $this->postJson("/api/leads/{$lead->id}/log-call", ['outcome' => 'answered', 'note' => 'ilgili'], $this->h());
        $items = $this->getJson("/api/leads/{$lead->id}/timeline", $this->h())->assertOk()->json('data');
        $kinds = collect($items)->pluck('kind')->unique()->sort()->values()->all();
        $this->assertSame(['activity', 'status'], $kinds);
    }

    public function test_export_csv(): void
    {
        $this->makeLead(['title' => 'Ayşe Örnek', 'full_name' => 'Ayşe Örnek', 'phone' => '5301112233', 'status' => 'follow_up']);
        $res = $this->get('/api/leads/export', $this->h())->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Ayşe Örnek', $csv);
        $this->assertStringContainsString('Takipte', $csv);
    }

    public function test_store_matches_existing_customer_by_phone(): void
    {
        $c = $this->makeCustomer(['phone' => '0530 111 22 33']);
        $res = $this->postJson('/api/leads', [
            'title' => 'Yeni fırsat', 'phone' => '+90 530 111 22 33', 'active_project_id' => $this->project->id,
        ], $this->h())->assertCreated();
        $this->assertSame($c->id, $res->json('data.customer_id'));
        $this->assertSame('5301112233', $res->json('data.phone_normalized'));
    }

    public function test_audit_log_records_changes(): void
    {
        $lead = $this->makeLead();
        $this->putJson("/api/leads/{$lead->id}", ['priority' => 'high'], $this->h())->assertOk();
        $log = AuditLog::where('model', 'Lead')->where('model_id', $lead->id)->where('action', 'updated')->first();
        $this->assertNotNull($log);
        $this->assertSame('normal', $log->before['priority']);
        $this->assertSame('high', $log->after['priority']);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    public function test_assignees_lists_project_users_and_admins(): void
    {
        $sales = $this->makeSalesUser('Banu');
        \App\Models\User::create(['name' => 'Başka', 'email' => 'baska@test.local', 'password' => 'secret123']);
        $names = collect($this->getJson('/api/leads/assignees', $this->h())->assertOk()->json('data'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Banu', 'Yönetici'], $names);
    }
}
