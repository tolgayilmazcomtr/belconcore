@php
  $m = fn($v) => number_format((float) $v, 2, ',', '.') . ' ₺';
  $p = fn($v) => '%' . rtrim(rtrim(number_format((float) $v * 100, 2, ',', '.'), '0'), ',');
  $statusLabel = ['draft' => 'TASLAK', 'approved' => 'ONAYLANDI', 'paid' => 'ÖDENDİ'][$pp->status] ?? $pp->status;
@endphp
<!DOCTYPE html>
<html lang="tr"><head><meta charset="UTF-8">@include('pdf._base_styles')</head>
<body><div class="page">
  <table class="grid" style="margin-bottom:14px; border-bottom:2px solid #0f172a; padding-bottom:8px;">
    <tr>
      <td>
        <h1>{{ $project->company_name ?: $project->name }}</h1>
        <div class="muted">{{ $project->name }}</div>
      </td>
      <td class="r">
        <h1 style="color:#1d4ed8">HAKEDİŞ #{{ $pp->no }}</h1>
        <div class="b">{{ $statusLabel }}</div>
        <div class="muted">Tarih: {{ $pp->date?->format('d.m.Y') }}</div>
      </td>
    </tr>
  </table>

  <table class="grid" style="margin-bottom:12px;">
    <tr>
      <td class="box" style="width:50%"><div class="label">Yüklenici / Taşeron</div><div class="b">{{ $contract->counterparty ?: '—' }}</div><div class="muted">{{ $contract->title }}</div></td>
      <td style="width:8px"></td>
      <td class="box"><div class="label">Hakediş dönemi</div>
        <div class="b">{{ $pp->period_start?->format('d.m.Y') ?? '—' }} – {{ $pp->period_end?->format('d.m.Y') ?? '—' }}</div>
        <div class="muted">Sözleşme bedeli: {{ $m($contract->total_value) }}</div></td>
    </tr>
  </table>

  <table class="data" style="margin-bottom:12px;">
    <thead><tr><th>#</th><th>İş kalemi</th><th class="r">Miktar</th><th>Birim</th><th class="r">Birim fiyat</th><th class="r">Tutar</th></tr></thead>
    <tbody>
      @foreach ($pp->items as $i => $it)
      <tr class="{{ $i % 2 ? 'alt' : '' }}">
        <td>{{ $i + 1 }}</td>
        <td>{{ $it->description }}@if($it->costItem)<div class="small muted">{{ $it->costItem->category }} › {{ $it->costItem->name }}</div>@endif</td>
        <td class="r">{{ number_format($it->quantity, 3, ',', '.') }}</td>
        <td>{{ $it->unit }}</td>
        <td class="r">{{ $m($it->unit_price) }}</td>
        <td class="r">{{ $m($it->amount) }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>

  <table class="grid"><tr>
    <td style="width:48%">
      <table class="data">
        <thead><tr><th colspan="2">Kümülatif durum</th></tr></thead>
        <tr><td>Önceki hakedişler (brüt)</td><td class="r">{{ $m($prevGross) }}</td></tr>
        <tr class="alt"><td>Bu hakediş (brüt)</td><td class="r">{{ $m($pp->gross_amount) }}</td></tr>
        <tr><td class="b">Toplam yapılan iş</td><td class="r b">{{ $m($prevGross + $pp->gross_amount) }}</td></tr>
        <tr class="alt"><td>Sözleşmeye göre kalan</td><td class="r">{{ $m(max(0, $contract->total_value - $prevGross - $pp->gross_amount)) }}</td></tr>
        <tr><td>Önceki ödenecekler (net)</td><td class="r">{{ $m($prevNet) }}</td></tr>
      </table>
    </td>
    <td style="width:4%"></td>
    <td>
      <table class="data">
        <thead><tr><th colspan="2">Bu hakediş</th></tr></thead>
        <tr><td>Brüt iş tutarı</td><td class="r">{{ $m($pp->gross_amount) }}</td></tr>
        <tr class="alt"><td>KDV ({{ $p($pp->kdv_rate) }})</td><td class="r">+ {{ $m($pp->kdv_amount) }}</td></tr>
        @if($pp->tevkifat_amount > 0)<tr><td>KDV tevkifatı ({{ $p($pp->tevkifat_rate) }})</td><td class="r">− {{ $m($pp->tevkifat_amount) }}</td></tr>@endif
        @if($pp->stopaj_amount > 0)<tr class="alt"><td>Stopaj ({{ $p($pp->stopaj_rate) }})</td><td class="r">− {{ $m($pp->stopaj_amount) }}</td></tr>@endif
        @if($pp->teminat_amount > 0)<tr><td>Teminat kesintisi ({{ $p($pp->teminat_rate) }})</td><td class="r">− {{ $m($pp->teminat_amount) }}</td></tr>@endif
        @if($pp->advance_deduction > 0)<tr class="alt"><td>Avans mahsubu</td><td class="r">− {{ $m($pp->advance_deduction) }}</td></tr>@endif
        @if($pp->other_deduction > 0)<tr><td>Diğer kesinti{{ $pp->other_deduction_note ? ' (' . $pp->other_deduction_note . ')' : '' }}</td><td class="r">− {{ $m($pp->other_deduction) }}</td></tr>@endif
        <tr class="total"><td>ÖDENECEK NET TUTAR</td><td class="r">{{ $m($pp->net_payable) }}</td></tr>
      </table>
      @if($pp->status === 'paid')
        <div class="small muted" style="margin-top:6px">Ödendi: {{ $pp->paid_date?->format('d.m.Y') }} · {{ $pp->financeAccount?->name }}</div>
      @endif
    </td>
  </tr></table>

  @if($pp->notes)<div style="margin-top:10px" class="box"><div class="label">Not</div>{{ $pp->notes }}</div>@endif

  <table class="sig" style="margin-top:28px;"><tr>
    <td>Hazırlayan</td><td style="width:8px;border:none"></td>
    <td>Yüklenici<br>{{ $contract->counterparty }}</td><td style="width:8px;border:none"></td>
    <td>Onaylayan<br>{{ $pp->approver?->name }}</td>
  </tr></table>
</div></body></html>
