@php
  $m = fn($v) => number_format((float) $v, 2, ',', '.') . ' ₺';
  $receipt = $v->direction === 'receipt';
@endphp
<!DOCTYPE html>
<html lang="tr"><head><meta charset="UTF-8">@include('pdf._base_styles')</head>
<body><div class="page">
  <table class="grid" style="margin-bottom:10px; border-bottom:2px solid #0f172a;">
    <tr><td><h1>{{ $v->project?->company_name ?: $v->project?->name }}</h1><div class="muted">{{ $v->project?->name }}</div></td>
      <td class="r"><h1 style="color:#1d4ed8">{{ $receipt ? 'TAHSİLAT MAKBUZU' : 'ÖDEME FİŞİ' }}</h1><div class="b">{{ $v->no }}</div><div class="muted">{{ $v->date->format('d.m.Y') }}</div></td></tr>
  </table>
  <div class="box" style="margin-bottom:10px"><div class="label">{{ $receipt ? 'Ödeyen' : 'Ödenen' }}</div><div class="b">{{ $v->account?->name }}</div>@if($v->description)<div class="muted">{{ $v->description }}</div>@endif</div>
  <table class="data" style="margin-bottom:10px">
    <thead><tr><th>Ödeme şekli</th><th>Ayrıntı</th><th class="r">Tutar</th></tr></thead>
    <tbody>
      @foreach ($v->lines as $i => $l)
      <tr class="{{ $i % 2 ? 'alt' : '' }}"><td>{{ $methods[$l->method] ?? $l->method }}</td>
        <td>
          @if(in_array($l->method, ['cash','bank','credit_card'])) {{ $l->financeAccount?->name }} @endif
          @if(in_array($l->method, ['check','note','endorse'])) No: {{ $l->check_no ?? $l->check?->check_no }} · Vade: {{ ($l->due_date ?? $l->check?->due_date)?->format('d.m.Y') }} {{ $l->bank_name ? '· ' . $l->bank_name : '' }} @endif
          @if($l->method === 'barter' && $l->unit) Daire: {{ $l->unit->block?->name ? $l->unit->block->name . ' / ' : '' }}No {{ $l->unit->unit_no }} {{ $l->unit->unit_type }} @endif
          {{ $l->description ? '· ' . $l->description : '' }}
        </td>
        <td class="r">{{ $m($l->amount) }}</td></tr>
      @endforeach
      <tr class="total"><td colspan="2">TOPLAM</td><td class="r">{{ $m($v->total) }}</td></tr>
    </tbody>
  </table>
  @if($v->allocations->where('role', 'settle')->count())
  <div class="small"><span class="b">Kapatılan belgeler:</span>
    @foreach ($v->allocations->where('role', 'settle') as $a)
      {{ $a->invoice ? ($a->invoice->invoice_no ?: 'Fatura #' . $a->invoice->id) : 'Taksit #' . $a->installment_id }} ({{ $m($a->amount) }})@if(!$loop->last), @endif
    @endforeach
  </div>
  @endif
  <table class="sig" style="margin-top:24px;"><tr><td>Teslim eden</td><td style="width:8px;border:none"></td><td>Teslim alan</td></tr></table>
</div></body></html>
