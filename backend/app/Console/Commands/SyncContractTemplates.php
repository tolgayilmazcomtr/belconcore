<?php

namespace App\Console\Commands;

use App\Models\ContractTemplate;
use App\Services\Contracts\TemplateLibrary;
use Illuminate\Console\Command;

/**
 * Sistem şablonlarını veritabanına ekler. Kullanıcının düzenlemediği sistem şablonları güncel metinle yenilenir;
 * düzenlenmiş olanlara dokunulmaz (kullanıcı "varsayılana döndür" ile isterse yeniler).
 */
class SyncContractTemplates extends Command
{
    protected $signature = 'contracts:sync-templates';
    protected $description = 'Sistem sözleşme şablonlarını ekler / günceller';

    public function handle(): int
    {
        foreach (TemplateLibrary::all() as $slug => $m) {
            $body = TemplateLibrary::body($slug);
            if ($body === null) continue;
            $t = ContractTemplate::withTrashed()->whereNull('project_id')->where('slug', $slug)->first();
            $data = ['type' => $m['type'], 'category' => $m['category'], 'name' => $m['name'], 'description' => $m['description'], 'body' => $body, 'fields' => $m['fields'], 'is_system' => true];
            if (!$t) {
                ContractTemplate::create($data + ['slug' => $slug, 'is_active' => true]);
                $this->line("Eklendi: {$m['name']}");
            } elseif (!$t->updated_by && !$t->trashed()) {
                $t->update($data);
            }
        }
        return self::SUCCESS;
    }
}
