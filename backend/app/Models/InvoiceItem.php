<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceItem extends Model
{
    protected $fillable = [
        'invoice_id', 'description', 'quantity', 'unit',
        'unit_price', 'tax_rate', 'tax_amount', 'total', 'sort_order',
        'discount_rate', 'discount_amount', 'net_amount', 'tevkifat_rate', 'tevkifat_amount', 'cost_item_id',
    ];

    protected $casts = [
        'quantity'   => 'float',
        'unit_price' => 'float',
        'tax_rate'   => 'float',
        'tax_amount' => 'float',
        'total'      => 'float',
        'discount_rate'   => 'float',
        'discount_amount' => 'float',
        'net_amount'      => 'float',
        'tevkifat_rate'   => 'float',
        'tevkifat_amount' => 'float',
    ];

    public function invoice() { return $this->belongsTo(Invoice::class); }
    public function costItem() { return $this->belongsTo(CostItem::class); }
}
