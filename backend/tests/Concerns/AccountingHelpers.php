<?php

namespace Tests\Concerns;

trait AccountingHelpers
{
    protected function pid(): array
    {
        return ['active_project_id' => $this->project->id];
    }

    protected function kasa(string $name = 'Merkez Kasa', float $opening = 0): int
    {
        return $this->postJson('/api/finance/accounts', $this->pid() + ['type' => 'cash', 'name' => $name, 'opening_balance' => $opening], $this->h())
            ->assertCreated()->json('data.id');
    }

    protected function cari(string $name = 'Örnek Cari', string $type = 'both'): int
    {
        return $this->postJson('/api/accounting/accounts', $this->pid() + ['type' => $type, 'name' => $name], $this->h())
            ->assertSuccessful()->json('data.id');
    }

    protected function invoice(string $type, float $net, int $taxRate = 20, array $extra = []): array
    {
        return $this->postJson('/api/accounting/invoices', $this->pid() + $extra + [
            'type' => $type, 'date' => $extra['date'] ?? now()->toDateString(),
            'items' => [['description' => 'Kalem', 'quantity' => 1, 'unit_price' => $net, 'tax_rate' => $taxRate]],
        ], $this->h())->assertSuccessful()->json('data');
    }

    protected function balance(int $financeAccountId): float
    {
        return (float) \App\Models\FinanceAccount::find($financeAccountId)->balance;
    }

    protected function contract(string $type, float $total, array $extra = []): int
    {
        return $this->postJson('/api/contracts', $this->pid() + $extra + ['type' => $type, 'title' => ucfirst($type) . ' sözleşmesi', 'total_value' => $total], $this->h())
            ->assertSuccessful()->json('data.id');
    }

    protected function costItem(string $name, string $category, float $planned): int
    {
        return $this->postJson('/api/costs', $this->pid() + ['name' => $name, 'category' => $category, 'planned_total' => $planned], $this->h())
            ->assertSuccessful()->json('data.id');
    }
}
