<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class CustomerDuplicateTest extends TestCase
{
    use RefreshDatabase, CrmHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
    }

    public function test_finds_duplicates_by_normalized_phone_and_merges(): void
    {
        $a = $this->makeCustomer(['phone' => '0530 111 22 33']);
        $b = $this->makeCustomer(['phone' => '+905301112233', 'email' => 'ayse@example.com']);
        $this->makeCustomer(['phone' => '5551112233', 'first_name' => 'Tek']);
        $lead = $this->makeLead(['customer_id' => $b->id]);

        $groups = $this->getJson('/api/customers/duplicates', $this->h())->assertOk()->json('data');
        $this->assertCount(1, $groups);
        $this->assertSame('5301112233', $groups[0]['key']);

        $this->postJson('/api/customers/merge', ['keep_id' => $a->id, 'merge_ids' => [$b->id]], $this->h())->assertOk();

        $this->assertNull(Customer::withoutGlobalScopes()->find($b->id));
        $this->assertSame($a->id, $lead->fresh()->customer_id);
        $this->assertSame('ayse@example.com', $a->fresh()->email);
    }

    public function test_index_keeps_full_list_without_page_params_and_paginates_with_them(): void
    {
        for ($i = 0; $i < 3; $i++) $this->makeCustomer(['first_name' => "M{$i}"]);
        $this->getJson('/api/customers', $this->h())->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/customers?per_page=2', $this->h())->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);
    }
}
