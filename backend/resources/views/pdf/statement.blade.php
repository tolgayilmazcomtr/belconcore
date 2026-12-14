@php $m = fn($v) => number_format((float) $v, 2, ',', '.'); @endphp
<!DOCTYPE html>
<html lang="tr"><head><meta charset="UTF-8">@include('pdf._base_styles')</head>
<body><div class="page">
  <table class="grid" style="margin-bottom:14px; border-bottom:2px solid #0f172a;">
    <tr>
      <td><h1>{{ $project?->company_name ?: $project?->name }}</h1><div class="muted">{{ $project?->name }}</div></td>
      <td class="r"><h1 style="color:#1d4ed8">CARİ HESAP EKSTRESİ</h1>
        <div class="muted">{{ $d['from'] ? \Carbon\Carbon::parse($d['from'])->format('d.m.Y') : 'Başlangıç' }} – {{ $d['to'] ? \Carbon\Carbon::parse($d['to'])->format('d.m.Y') : now()->format('d.m.Y') }}</div></td>
    </tr>
  </table>
  <div class="box" style="margin-bottom:12px"><div class="label">Cari</div><div class="b">{{ $d['account']['name'] }}</div>
    <div class="muted">{{ $d['account']['tax_number'] ? 'VKN/TCKN: ' . $d['account']['tax_number'] : '' }} {{ $d['account']['phone'] }}</div></div>
  <table class="data">
    <thead><tr><th>Tarih</th><th>Belge</th><th>Açıklama</th><th class="r">Borç</th><th class="r">Alacak</th><th class="r">Bakiye</th></tr></thead>
    <tbody>
      <tr><td colspan="5" class="b">Devreden bakiye</td><td class="r b">{{ $m($d['opening_balance']) }}</td></tr>
      @foreach ($d['rows'] as $i => $r)
      <tr class="{{ $i % 2 ? 'alt' : '' }}"><td>{{ \Carbon\Carbon::parse($r['date'])->format('d.m.Y') }}</td><td>{{ $r['ref'] }}</td><td>{{ $r['description'] }}</td>
        <td class="r">{{ $r['debit'] ? $m($r['debit']) : '' }}</td><td class="r">{{ $r['credit'] ? $m($r['credit']) : '' }}</td><td class="r">{{ $m($r['balance']) }}</td></tr>
      @endforeach
      <tr class="total"><td colspan="3">Toplam</td><td class="r">{{ $m($d['totals']['debit']) }}</td><td class="r">{{ $m($d['totals']['credit']) }}</td><td class="r">{{ $m($d['closing_balance']) }}</td></tr>
    </tbody>
  </table>
  <p class="small muted" style="margin-top:8px">Bakiye pozitifse cari firmamıza borçludur, negatifse firmamız cariye borçludur. Tutarlar TL.</p>
</div></body></html>
