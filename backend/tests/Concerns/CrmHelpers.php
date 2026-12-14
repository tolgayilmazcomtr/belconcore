<?php

namespace Tests\Concerns;

use App\Models\Activity;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;

trait CrmHelpers
{
    protected Project $project;
    protected User $admin;

    protected function setUpCrm(): void
    {
        $this->project = Project::create(['name' => 'Zenith Edremit']);
        Role::findOrCreate('Admin', 'web');
        Role::findOrCreate('Sales', 'web');
        $this->admin = User::create(['name' => 'Yönetici', 'email' => 'admin@test.local', 'password' => 'secret123']);
        $this->admin->assignRole('Admin');
        Sanctum::actingAs($this->admin);
    }

    protected function h(): array
    {
        return ['X-Project-Id' => (string) $this->project->id, 'Accept' => 'application/json'];
    }

    protected function makeSalesUser(string $name = 'Satışçı'): User
    {
        $u = User::create(['name' => $name, 'email' => str()->slug($name) . rand(1, 99999) . '@test.local', 'password' => 'secret123']);
        $u->assignRole('Sales');
        $u->projects()->attach($this->project->id);
        return $u;
    }

    protected function makeLead(array $attrs = []): Lead
    {
        return Lead::withoutGlobalScopes()->create(array_merge([
            'project_id'   => $this->project->id,
            'title'        => 'Test Lead',
            'status'       => 'new',
            'submitted_at' => now(),
        ], $attrs));
    }

    protected function makeCustomer(array $attrs = []): Customer
    {
        return Customer::withoutGlobalScopes()->create(array_merge([
            'project_id' => $this->project->id,
            'type'       => 'individual',
            'first_name' => 'Ayşe',
            'last_name'  => 'Örnek',
        ], $attrs));
    }

    protected function notesOf(Lead $lead): array
    {
        return Activity::withoutGlobalScopes()->where('lead_id', $lead->id)->pluck('notes')->all();
    }
}
