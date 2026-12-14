@php
  $m = fn($v) => number_format((float) $v, 2, ',', '.') . ' ₺';
  $method = $r['method'] === 'net_funding' ? 'Net finansman (gider − gelir)' : 'Toplam gider';
@endphp
<!DOCTYPE html>
<html lang="tr"><head><meta charset="UTF-8">@include('pdf._base_styles')</head>
<body><div class="page">
  <table class="grid" style="margin-bottom:12px; border-bottom:2px solid #0f172a;">
    <tr><td><h1>{{ $project?->company_name ?: $project?->name }}</h1><div class="muted">{{ $project?->name }}</div></td>
      <td class="r"><h1 style="color:#1d4ed8">ORTAK HESAPLARI</h1><div class="muted">{{ \Carbon\Carbon::parse($r['as_of'])->format('d.m.Y') }} itibarıyla · Yöntem: {{ $method }}</div></td></tr>
  </table>

  <table class="grid" style="margin-bottom:10px"><tr>
    <td class="box"><div class="label">Proje giderleri</div><div class="b">{{ $m($r['project']['total_expense']) }}</div></td><td style="width:6px"></td>
    <td class="box"><div class="label">Proje gelirleri</div><div class="b">{{ $m($r['project']['total_income']) }}</div></td><td style="width:6px"></td>
    <td class="box"><div class="label">Paylaştırılan tutar</div><div class="b">{{ $m($r['project']['base']) }}</div></td><td style="width:6px"></td>
    <td class="box"><div class="label">Ortakların net katkısı</div><div class="b">{{ $m($r['project']['partner_balance_total']) }}</div></td><td style="width:6px"></td>
    <td class="box"><div class="label">Projede kullanılmayan</div><div class="b">{{ $m($r['project']['residual']) }}</div></td>
  </tr></table>

  <table class="data" style="margin-bottom:12px">
    <thead><tr><th>Ortak</th><th class="r">Pay</th><th class="r">Koyduğu</th><th class="r">Cebinden gider</th><th class="r">Ayni</th><th class="r">Çektiği</th><th class="r">Kendi aldığı gelir</th><th class="r">Kâr payı</th><th class="r">Bakiye</th><th class="r">Olması gereken</th><th class="r">Durum</th></tr></thead>
    <tbody>
      @foreach ($r['partners'] as $i => $p)
      <tr class="{{ $i % 2 ? 'alt' : '' }}">
        <td class="b">{{ $p['name'] }}</td><td class="r">%{{ rtrim(rtrim(number_format($p['share_pct'], 2, ',', '.'), '0'), ',') }}</td>
        <td class="r">{{ $m($p['capital_in']) }}</td><td class="r">{{ $m($p['expense_on_behalf']) }}</td><td class="r">{{ $m($p['in_kind']) }}</td>
        <td class="r">{{ $m($p['withdrawal']) }}</td><td class="r">{{ $m($p['income_kept']) }}</td><td class="r">{{ $m($p['profit_distribution']) }}</td>
        <td class="r b">{{ $m($p['balance']) }}</td><td class="r">{{ $m($p['required'] + $p['residual_share']) }}</td>
        <td class="r b">{{ $p['settlement_position'] > 0.5 ? 'Alacaklı ' . $m($p['settlement_position']) : ($p['settlement_position'] < -0.5 ? 'Borçlu ' . $m(-$p['settlement_position']) : 'Denk') }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>

  <div class="section"><div class="b" style="margin-bottom:4px">Denkleştirme için önerilen ödemeler</div>
    @if (count($r['transfers']) === 0)
      <div class="muted">Ortaklar paylarına göre denk; ödeme gerekmiyor.</div>
    @else
      <table class="data" style="width:60%"><thead><tr><th>Ödeyecek</th><th>Alacak</th><th class="r">Tutar</th></tr></thead><tbody>
        @foreach ($r['transfers'] as $t)<tr><td>{{ $t['from'] }}</td><td>{{ $t['to'] }}</td><td class="r b">{{ $m($t['amount']) }}</td></tr>@endforeach
      </tbody></table>
    @endif
  </div>

  <div style="margin-top:12px"><div class="b" style="margin-bottom:4px">Kâr dağıtımı (tahmini)</div>
    <table class="data" style="width:80%"><thead><tr><th>Ortak</th><th class="r">Gerçekleşen kâr payı</th><th class="r">Tahmini proje kârı payı</th><th class="r">Alınan kâr payı</th><th class="r">Kalan (tahmini)</th></tr></thead><tbody>
      @foreach ($r['profit']['per_partner'] as $p)<tr><td>{{ $p['name'] }}</td><td class="r">{{ $m($p['realized_share']) }}</td><td class="r">{{ $m($p['projected_share']) }}</td><td class="r">{{ $m($p['distributed']) }}</td><td class="r b">{{ $m($p['remaining_projected']) }}</td></tr>@endforeach
    </tbody></table>
    <p class="small muted" style="margin-top:4px">Tahmini kâr = satış sözleşmeleri {{ $m($r['profit']['sales_contracts']) }} + satılmamış stok (liste) {{ $m($r['profit']['unsold_stock']) }} − maliyet tahmini {{ $m($r['profit']['cost_estimate']) }}.</p>
  </div>
  <p class="small muted" style="margin-top:10px">Bakiye: ortağın projeden alacağı (koyduğu + cebinden ödediği + ayni katkı − çektiği − kendi aldığı gelir − kâr payı). Olması gereken: proje giderlerinin, gerçekleştikleri tarihteki pay oranına göre payı + projede kullanılmayan tutarın güncel paya göre payı.</p>
</div></body></html>
