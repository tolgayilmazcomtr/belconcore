<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Unit;
use App\Services\Contracts\TurkishNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AccountingHelpers;
use Tests\Concerns\CrmHelpers;
use Tests\TestCase;

class ContractModuleTest extends TestCase
{
    use RefreshDatabase, CrmHelpers, AccountingHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCrm();
        $this->artisan('contracts:sync-templates');
    }

    private function tplId(string $slug): int
    {
        return ContractTemplate::where('slug', $slug)->value('id');
    }

    protected function unit(string $no = '12', string $status = 'available'): Unit
    {
        $b = Block::firstOrCreate(['project_id' => $this->project->id, 'name' => 'B Blok', 'code' => 'B']);
        return Unit::create(['project_id' => $this->project->id, 'block_id' => $b->id, 'unit_no' => $no, 'floor_no' => '4', 'unit_type' => '3+1',
            'gross_area' => 160, 'net_area' => 135, 'status' => $status, 'list_price' => 8000000]);
    }

    protected function customer(): Customer
    {
        return Customer::create(['project_id' => $this->project->id, 'type' => 'individual', 'first_name' => 'Ayşe', 'last_name' => 'Örnek',
            'phone' => '530 111 22 33', 'tax_number' => '11111111111', 'address' => 'Örnek Mah. 1. Sk. No:2', 'city' => 'Van']);
    }

    protected function saleData(Unit $u, Customer $c, array $extra = []): array
    {
        return $extra + [
            'template_id' => $this->tplId('daire-satis-taksitli'), 'customer_id' => $c->id, 'unit_id' => $u->id, 'total_value' => 8000000,
            'contract_date' => now()->toDateString(), 'status' => 'draft',
            'unit_overrides' => ['cephe' => 'Güney'],
            'fields' => ['alan_toleransi' => '5', 'noter_suresi' => '30', 'cayma_suresi' => '14', 'fesih_tazminat_orani' => '2', 'iade_suresi' => '60', 'nusha' => '2'],
            'payment_plan' => [
                ['label' => 'Kapora', 'date' => now()->toDateString(), 'amount' => 250000, 'method' => 'cash', 'status' => 'paid'],
                ['label' => 'Peşinat', 'date' => now()->addDays(10)->toDateString(), 'amount' => 1750000, 'method' => 'bank', 'status' => 'pending'],
                ['label' => '1. taksit', 'date' => now()->addMonth()->toDateString(), 'amount' => 6000000, 'method' => 'bank', 'status' => 'pending'],
            ],
        ];
    }

    public function test_turkish_amount_in_words(): void
    {
        $this->assertSame('Sekiz Milyon Türk Lirası', TurkishNumber::money(8000000));
        $this->assertSame('Altı Milyon Dokuz Yüz Elli Bin Türk Lirası', TurkishNumber::money(6950000));
        $this->assertSame('Bin Bir Türk Lirası Elli Kuruş', TurkishNumber::money(1001.5));
    }

    public function test_system_templates_are_available(): void
    {
        $r = $this->getJson('/api/contract-templates', $this->h())->assertOk();
        $slugs = collect($r->json('data'))->pluck('slug')->filter()->all();
        foreach (['daire-satis-taksitli', 'daire-satis-temlik', 'kat-karsiligi', 'taseron', 'taseron-kaba-insaat', 'malzeme-alim'] as $s) $this->assertContains($s, $slugs);
        $this->assertArrayNotHasKey('body', $r->json('data.0'));
    }

    public function test_sale_contract_is_composed_with_unit_customer_and_plan(): void
    {
        $u = $this->unit();
        $c = $this->customer();
        $this->putJson('/api/contract-settings', ['yetkili' => 'Ali Örnek', 'mahkeme' => 'Van', 'teslim_tarihi' => '2027-06-30'], $this->h())->assertOk();

        $prev = $this->postJson('/api/contracts/compose/preview', $this->saleData($u, $c), $this->h())->assertOk();
        $this->assertStringContainsString('Ayşe Örnek', $prev->json('data.html'));
        $this->assertStringContainsString('class="eksik"', $prev->json('data.html'));   // ör. firma IBAN girilmedi
        $this->assertArrayHasKey('firma.iban', $prev->json('data.missing'));

        $res = $this->postJson('/api/contracts/compose', $this->saleData($u, $c), $this->h())->assertCreated();
        $id = $res->json('data.id');
        $k = Contract::find($id);
        $this->assertSame('SZ-' . now()->format('Y') . '-0001', $k->contract_no);
        $this->assertSame('customer_sale', $k->type);
        $this->assertSame($c->id, $k->customer_id);
        $this->assertStringContainsString('Sekiz Milyon Türk Lirası', $k->body);
        $this->assertStringContainsString('B-12', $k->body);
        $this->assertStringContainsString('Güney', $k->body);
        $this->assertStringContainsString('30.06.2027', $k->body);
        $this->assertStringNotContainsString('class="eksik"', $k->body);           // son metinde boşluklar noktalı
        $this->assertStringNotContainsString('{{', $k->body);
        $this->assertCount(3, $k->installments);
        $this->assertSame(1, $k->installments->where('status', 'paid')->count());
        $this->assertSame('reserved', $u->fresh()->status);

        // İmzalandı → daire satıldı, müşteriye bağlandı
        $this->putJson("/api/contracts/{$id}/status", ['status' => 'active'], $this->h())->assertOk();
        $u->refresh();
        $this->assertSame('sold', $u->status);
        $this->assertSame($c->id, $u->customer_id);
        $this->assertNotNull($k->fresh()->signed_at);

        // Müşteri kartından bulunur
        $list = $this->getJson('/api/contracts?customer_id=' . $c->id, $this->h())->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('body', $list[0]);

        // İptal → daire serbest
        $this->putJson("/api/contracts/{$id}/status", ['status' => 'cancelled'], $this->h())->assertOk();
        $this->assertSame('available', $u->fresh()->status);
        $this->assertNull($u->fresh()->customer_id);
    }

    public function test_recompose_keeps_paid_installments_and_saves_revision(): void
    {
        $u = $this->unit();
        $c = $this->customer();
        $id = $this->postJson('/api/contracts/compose', $this->saleData($u, $c), $this->h())->assertCreated()->json('data.id');
        $data = $this->saleData($u, $c, ['total_value' => 7500000]);
        $data['payment_plan'][2]['amount'] = 5500000;
        $this->putJson("/api/contracts/{$id}/compose", $data, $this->h())->assertOk();
        $k = Contract::find($id);
        $this->assertStringContainsString('Yedi Milyon Beş Yüz Bin Türk Lirası', $k->body);
        $this->assertSame(3, $k->installments()->count());
        $this->assertEquals(7500000, $k->installments()->sum('amount'));
        $this->assertSame(1, $k->revisions()->count());
    }

    public function test_body_edit_is_sanitized_revisioned_and_restorable(): void
    {
        $id = $this->postJson('/api/contracts/compose', $this->saleData($this->unit(), $this->customer()), $this->h())->json('data.id');
        $orig = Contract::find($id)->body;
        $this->putJson("/api/contracts/{$id}/body", ['body' => '<h1>Yeni</h1><p onclick="x()">Metin<script>alert(1)</script></p>'], $this->h())->assertOk();
        $k = Contract::find($id);
        $this->assertSame('<h1>Yeni</h1><p>Metin</p>', $k->body);
        $revs = $this->getJson("/api/contracts/{$id}/revisions", $this->h())->assertOk()->json('data');
        $this->assertCount(1, $revs);
        $this->postJson("/api/contracts/{$id}/revisions/{$revs[0]['id']}/restore", [], $this->h())->assertOk();
        $this->assertSame($orig, Contract::find($id)->body);
    }

    public function test_pdf_and_word_exports(): void
    {
        $id = $this->postJson('/api/contracts/compose', $this->saleData($this->unit(), $this->customer()), $this->h())->json('data.id');
        $pdf = $this->get("/api/contracts/{$id}/pdf", $this->h())->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('content-type'));
        $doc = $this->get("/api/contracts/{$id}/word", $this->h())->assertOk();
        $this->assertStringContainsString('application/msword', $doc->headers->get('content-type'));
        $this->assertStringContainsString('Ayşe Örnek', $doc->getContent());
        $this->assertStringContainsString('.doc', $doc->headers->get('content-disposition'));
    }

    public function test_contractor_contract_with_barter_units_and_account_card(): void
    {
        $acc = $this->cari('Örnek Yapı Taahhüt', 'supplier');
        $u1 = $this->unit('3');
        $u2 = $this->unit('4');
        $res = $this->postJson('/api/contracts/compose', [
            'template_id' => $this->tplId('taseron-kaba-insaat'), 'accounting_account_id' => $acc, 'total_value' => 15000000, 'status' => 'active',
            'start_date' => '2027-01-01', 'end_date' => '2027-10-01',
            'fields' => ['is_adi' => 'KABA İNŞAAT', 'isin_kapsami' => "1. KALIP\n- Tüm kalıp işleri\n- Döküm hazırlığı", 'teminat_orani' => '5'],
            'barter_units' => [['unit_id' => $u1->id, 'value' => 7250000], ['unit_id' => $u2->id, 'value' => 5000000]],
            'payment_plan' => [['label' => 'Nakit hakediş', 'date' => '2027-02-01', 'amount' => 2750000, 'method' => 'bank']],
        ], $this->h())->assertCreated();
        $k = Contract::find($res->json('data.id'));
        $this->assertSame('contractor', $k->type);
        $this->assertSame('Örnek Yapı Taahhüt', $k->counterparty);
        $this->assertStringContainsString('<li>Tüm kalıp işleri</li>', $k->body);
        $this->assertStringContainsString('12.250.000,00 TL', $k->body);   // barter toplamı
        $this->assertSame('reserved', $u1->fresh()->status);
        $this->assertSame('Örnek Yapı Taahhüt', $u1->fresh()->owner_name);
        $card = $this->getJson("/api/accounting/accounts/{$acc}/card", $this->h())->assertOk();
        $this->assertCount(1, $card->json('data.contracts'));
        $this->putJson("/api/contracts/{$k->id}/status", ['status' => 'cancelled'], $this->h())->assertOk();
        $this->assertSame('available', $u1->fresh()->status);
    }

    public function test_land_share_contract_marks_owner_units(): void
    {
        $u = $this->unit('1');
        $res = $this->postJson('/api/contracts/compose', [
            'template_id' => $this->tplId('kat-karsiligi'), 'status' => 'active',
            'parties' => [['ad_soyad' => 'Ayşe Örnek', 'tc_no' => '11111111111', 'adres' => 'Van', 'pay' => '1/2'], ['ad_soyad' => 'Mehmet Örnek', 'tc_no' => '22222222222', 'adres' => 'Van', 'pay' => '1/2']],
            'distribution' => [['unit_id' => $u->id, 'owner' => 'Ayşe Örnek', 'note' => 'Peyzaj']],
        ], $this->h())->assertCreated();
        $k = Contract::find($res->json('data.id'));
        $this->assertSame('land_share', $k->type);
        $this->assertSame('Ayşe Örnek, Mehmet Örnek', $k->counterparty);
        $this->assertStringContainsString('22222222222', $k->body);
        $this->assertStringContainsString('EK-1 MAHAL LİSTESİ', $k->body);
        $this->assertSame('not_for_sale', $u->fresh()->status);
        $this->assertSame('Ayşe Örnek', $u->fresh()->owner_name);
    }

    public function test_templates_can_be_created_duplicated_but_system_not_deleted(): void
    {
        $sys = $this->tplId('taseron');
        $this->deleteJson("/api/contract-templates/{$sys}", [], $this->h())->assertStatus(422);
        $copy = $this->postJson("/api/contract-templates/{$sys}/duplicate", [], $this->h())->assertCreated()->json('data');
        $this->assertFalse($copy['is_system']);
        $this->putJson("/api/contract-templates/{$copy['id']}", ['body' => '<p>{{cari.unvan}} ile anlaşma<script>x</script></p>'], $this->h())->assertOk();
        $this->assertSame('<p>{{cari.unvan}} ile anlaşma</p>', ContractTemplate::find($copy['id'])->body);
        $this->deleteJson("/api/contract-templates/{$copy['id']}", [], $this->h())->assertOk();

        $new = $this->postJson('/api/contract-templates', ['name' => 'Kira sözleşmesi', 'type' => 'other', 'body' => '<p>{{alan.kira}} aylık</p>',
            'fields' => [['key' => 'kira', 'label' => 'Kira', 'type' => 'money', 'default' => '10.000 TL']]], $this->h())->assertCreated()->json('data.id');
        $prev = $this->postJson('/api/contract-templates/preview', ['body' => '<p>{{alan.kira}} aylık {{yok.boyle}}</p>', 'fields' => [['key' => 'kira', 'default' => '10.000 TL']]], $this->h())->assertOk();
        $this->assertStringContainsString('10.000 TL aylık', $prev->json('data.html'));
        $this->assertContains('yok.boyle', $prev->json('data.missing'));

        // Sistem şablonu düzenlenip varsayılana döner
        $this->putJson("/api/contract-templates/{$sys}", ['body' => '<p>değişti</p>'], $this->h())->assertOk();
        $this->postJson("/api/contract-templates/{$sys}/reset", [], $this->h())->assertOk();
        $this->assertStringContainsString('TAŞERON SÖZLEŞMESİ', ContractTemplate::find($sys)->body);
        $this->assertNotNull($new);
    }

    public function test_contracts_are_isolated_by_project(): void
    {
        $id = $this->postJson('/api/contracts/compose', $this->saleData($this->unit(), $this->customer()), $this->h())->json('data.id');
        $other = Project::create(['name' => 'Başka Proje']);
        $h = ['X-Project-Id' => (string) $other->id, 'Accept' => 'application/json'];
        $this->getJson("/api/contracts/{$id}", $h)->assertNotFound();
        $this->getJson("/api/contracts/{$id}/document", $h)->assertNotFound();
        $this->get("/api/contracts/{$id}/pdf", $h)->assertNotFound();
        $this->putJson("/api/contracts/{$id}", ['title' => 'x'], $h)->assertNotFound();
        $this->deleteJson("/api/contracts/{$id}", [], $h)->assertNotFound();
        // Başka projenin müşterisi / dairesi ile sözleşme kurulamaz
        $this->postJson('/api/contracts/compose', ['template_id' => $this->tplId('daire-satis-taksitli'), 'unit_id' => Unit::first()->id], $h)->assertStatus(422);
    }
}
