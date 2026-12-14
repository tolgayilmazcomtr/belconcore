<?php

namespace App\Services\Crm;

use Carbon\CarbonInterface;

/**
 * Dış kaynaktan (Sheet, API, Meta) gelen tek bir lead'in normalize edilmiş hali.
 * notes: [['text' => string, 'occurred_at' => ?CarbonInterface, 'type' => 'note'|'call', 'outcome' => ?string, 'subject' => ?string], ...]
 */
class LeadData
{
    public function __construct(
        public int $projectId,
        public string $externalSource = 'api',
        public ?string $externalId = null,
        public ?string $fullName = null,
        public ?string $phone = null,
        public ?string $email = null,
        public ?string $title = null,
        public ?string $sourceLabel = null,
        public ?string $platform = null,
        public ?string $campaignId = null,
        public ?string $campaignName = null,
        public ?string $adsetId = null,
        public ?string $adsetName = null,
        public ?string $adId = null,
        public ?string $adName = null,
        public ?string $formId = null,
        public ?string $formName = null,
        public ?string $purpose = null,
        public ?string $contactPreference = null,
        public ?array $formAnswers = null,
        public ?string $priority = null,
        public ?string $status = null,
        public ?string $lastOutcome = null,
        public ?string $lostReason = null,
        public int $contactAttempts = 0,
        public ?CarbonInterface $submittedAt = null,
        public array $notes = [],
        public array $tags = [],
    ) {}
}
