<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'customer_id' => $this->customer_id,
            'unit_id' => $this->unit_id,
            'title' => $this->title,
            'description' => $this->description,
            'source' => $this->source,
            'status' => $this->status,
            'expected_value' => $this->expected_value,
            'assigned_to' => $this->assigned_to,

            'full_name' => $this->full_name,
            'phone' => $this->phone,
            'phone_normalized' => $this->phone_normalized,
            'email' => $this->email,
            'external_source' => $this->external_source,
            'external_id' => $this->external_id,
            'platform' => $this->platform,
            'campaign_id' => $this->campaign_id,
            'campaign_name' => $this->campaign_name,
            'adset_id' => $this->adset_id,
            'adset_name' => $this->adset_name,
            'ad_id' => $this->ad_id,
            'ad_name' => $this->ad_name,
            'form_id' => $this->form_id,
            'form_name' => $this->form_name,
            'purpose' => $this->purpose,
            'contact_preference' => $this->contact_preference,
            'form_answers' => $this->form_answers,
            'priority' => $this->priority,
            'last_outcome' => $this->last_outcome,
            'contact_attempts' => $this->contact_attempts,
            'first_contact_at' => $this->first_contact_at,
            'last_contact_at' => $this->last_contact_at,
            'next_follow_up_at' => $this->next_follow_up_at,
            'lost_reason' => $this->lost_reason,
            'tags' => $this->tags ?? [],
            'score' => $this->score,
            'submitted_at' => $this->submitted_at,
            'is_duplicate_of' => $this->is_duplicate_of,
            'transferred_from_project_id' => $this->transferred_from_project_id,
            'transferred_at' => $this->transferred_at,
            'transferred_from' => $this->whenLoaded('transferredFrom', fn() => $this->transferredFrom ? ['id' => $this->transferredFrom->id, 'name' => $this->transferredFrom->name] : null),
            'activities_count' => $this->whenCounted('activities'),

            'customer' => new CustomerResource($this->whenLoaded('customer')),
            'assignee' => new UserResource($this->whenLoaded('assignee')),
            'unit' => new UnitResource($this->whenLoaded('unit')),
            'activities' => ActivityResource::collection($this->whenLoaded('activities')),
            'offers' => OfferResource::collection($this->whenLoaded('offers')),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
