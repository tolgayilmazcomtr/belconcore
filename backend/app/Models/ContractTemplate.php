<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ContractTemplate extends Model
{
    use SoftDeletes;

    public const TYPES = [
        'customer_sale' => 'Daire satış',
        'land_share'    => 'Kat karşılığı arsa',
        'contractor'    => 'Taşeron',
        'supplier'      => 'Tedarik / alım',
        'other'         => 'Diğer',
    ];

    protected $fillable = [
        'project_id', 'slug', 'type', 'category', 'name', 'description', 'body', 'fields',
        'is_system', 'is_active', 'version', 'created_by', 'updated_by',
    ];

    protected $casts = ['fields' => 'array', 'is_system' => 'boolean', 'is_active' => 'boolean'];

    /** Aktif projeye görünen şablonlar: ortak (project_id null) + o projeye ait */
    public function scopeVisibleTo($q, ?int $projectId)
    {
        return $q->where(fn($w) => $w->whereNull('project_id')->orWhere('project_id', $projectId));
    }

    public function contracts() { return $this->hasMany(Contract::class, 'template_id'); }
}
