<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contract extends Model
{
    protected $fillable = [
        'project_id', 'type', 'title', 'counterparty', 'accounting_account_id',
        'unit_id', 'total_value', 'start_date', 'end_date', 'status',
        'description', 'document_path', 'document_name', 'created_by', 'cost_item_id',
        'contract_no', 'template_id', 'customer_id', 'contract_date', 'signed_at', 'body', 'variables', 'parties', 'tags',
    ];

    public const TYPES = ContractTemplate::TYPES;

    protected $casts = [
        'total_value' => 'float',
        'start_date'  => 'date',
        'end_date'    => 'date',
        'contract_date' => 'date',
        'signed_at'   => 'date',
        'variables'   => 'array',
        'parties'     => 'array',
        'tags'        => 'array',
    ];

    public function project()          { return $this->belongsTo(Project::class); }
    public function accountingAccount(){ return $this->belongsTo(AccountingAccount::class, 'accounting_account_id'); }
    public function creator()          { return $this->belongsTo(User::class, 'created_by'); }
    public function customer()         { return $this->belongsTo(Customer::class); }
    public function unit()             { return $this->belongsTo(Unit::class); }
    public function template()         { return $this->belongsTo(ContractTemplate::class, 'template_id'); }
    public function revisions()        { return $this->hasMany(ContractRevision::class)->orderByDesc('id'); }
    public function installments()     { return $this->hasMany(ContractInstallment::class)->orderBy('due_date'); }
}
