<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Scopes\ProjectScope;
use App\Services\Crm\PhoneNormalizer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Lead extends Model
{
    use HasFactory, Auditable;

    /** Pipeline sırası (Kanban sütun sırası). 'qualified' eski kayıtlar için korunur. */
    public const STATUSES = [
        'new', 'unreachable', 'contacted', 'follow_up', 'qualified', 'appointment', 'proposal', 'won', 'lost', 'invalid',
    ];

    /** Kapalı (aktif takip gerektirmeyen) durumlar */
    public const CLOSED_STATUSES = ['won', 'lost', 'invalid'];

    public const PRIORITIES = ['low', 'normal', 'high'];

    public const PURPOSES = ['residence', 'investment', 'info'];

    public const CONTACT_PREFERENCES = ['price_first', 'phone', 'office_visit'];

    public const EXTERNAL_SOURCES = ['meta', 'sheet', 'basak', 'manual', 'api'];

    protected $guarded = ['id'];

    protected $casts = [
        'form_answers'      => 'array',
        'tags'              => 'array',
        'expected_value'    => 'float',
        'contact_attempts'  => 'integer',
        'score'             => 'integer',
        'first_contact_at'  => 'datetime',
        'last_contact_at'   => 'datetime',
        'next_follow_up_at' => 'datetime',
        'submitted_at'      => 'datetime',
        'transferred_at'    => 'datetime',
    ];

    protected static function booted()
    {
        static::addGlobalScope(new ProjectScope);

        static::saving(function (Lead $lead) {
            if ($lead->isDirty('phone')) {
                $lead->phone_normalized = PhoneNormalizer::normalize($lead->phone);
            }
            if ($lead->isDirty('email') && $lead->email) {
                $lead->email = mb_strtolower(trim($lead->email));
            }
        });
    }

    public static function statusRule(): string
    {
        return 'in:' . implode(',', self::STATUSES);
    }

    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED_STATUSES, true);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function activities()
    {
        return $this->hasMany(Activity::class);
    }

    public function offers()
    {
        return $this->hasMany(Offer::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(LeadStatusHistory::class);
    }

    public function transferredFrom()
    {
        return $this->belongsTo(Project::class, 'transferred_from_project_id');
    }

    public function duplicateOf()
    {
        return $this->belongsTo(Lead::class, 'is_duplicate_of');
    }
}
