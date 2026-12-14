<?php

namespace App\Services\Crm;

use App\Models\Lead;

class IngestResult
{
    public function __construct(
        public string $action,               // created | updated | unchanged
        public ?Lead $lead = null,
        public int $notesAdded = 0,
        public int $notesSkipped = 0,
        public bool $customerCreated = false,
        public bool $customerMatched = false,
        public string $matchedBy = 'none',   // external_id | phone | email | none
        public bool $reapplied = false,
        public array $warnings = [],
    ) {}
}
