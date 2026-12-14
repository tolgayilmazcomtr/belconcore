<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Scopes\ProjectScope;
use App\Services\Crm\PhoneNormalizer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory, Auditable;

    protected $guarded = ['id'];

    protected static function booted()
    {
        static::addGlobalScope(new ProjectScope);

        static::saving(function (Customer $c) {
            if ($c->isDirty('phone')) {
                $c->phone_normalized = PhoneNormalizer::normalize($c->phone);
            }
        });
    }

    public function displayName(): string
    {
        return $this->type === 'corporate' && $this->company_name
            ? $this->company_name
            : trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function leads()
    {
        return $this->hasMany(Lead::class);
    }

    public function offers()
    {
        return $this->hasMany(Offer::class);
    }
}
