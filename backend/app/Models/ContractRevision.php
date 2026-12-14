<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractRevision extends Model
{
    protected $fillable = ['contract_id', 'body', 'note', 'created_by'];

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
