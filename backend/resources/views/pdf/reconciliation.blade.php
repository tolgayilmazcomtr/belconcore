@php
  $m = fn($v) => number_format(abs((float) $v), 2, ',', '.') . ' ₺';
  $side = $balance > 0.009 ? 'borç' : ($balance < -0.009 ? 'alacak' : null);
@endphp
<!DOCTYPE html>
<html lang="tr"><head><meta charset="UTF-8">@include('pdf._base_styles')</head>
<body><div class="page" style="font-size:11px; line-height:1.6">
  <table class="grid" style="margin-bottom:18px; border-bottom:2px solid #0f172a;">
    <tr><td><h1>{{ $project?->company_name ?: $project?->name }}</h1><div class="muted">{{ $project?->company_address }}</div><div class="muted">{{ $project?->tax_office }} {{ $project?->tax_number }}</div></td>
      <td class="r"><h1 style="color:#1d4ed8">MUTABAKAT MEKTUBU</h1><div class="muted">{{ now()->format('d.m.Y') }}</div></td></tr>
  </table>
  <p><b>Sayın {{ $acc->name }}</b>@if($acc->tax_number) <span class="muted">(VKN/TCKN: {{ $acc->tax_number }})</span>@endif,</p>
  <p style="margin-top:8px">Kayıtlarımıza göre {{ $asOf->format('d.m.Y') }} tarihi itibarıyla firmanızın
    @if($side === 'borç') firmamıza <b>{{ $m($balance) }} BORÇ</b> bakiyesi
    @elseif($side === 'alacak') firmamızdan <b>{{ $m($balance) }} ALACAK</b> bakiyesi
    @else <b>bakiyesi bulunmamaktadır (0,00 ₺)</b>
    @endif
    @if($side) bulunmaktadır.@endif</p>
  <p style="margin-top:8px">Mutabık olup olmadığınızı aşağıdaki bölümü doldurarak bildirmenizi; mutabık değilseniz hesap ekstrenizi göndermenizi rica ederiz.</p>
  <p style="margin-top:8px">Saygılarımızla,<br>{{ $project?->company_name ?: $project?->name }}</p>
  <div class="box" style="margin-top:28px">
    <div class="b" style="margin-bottom:8px">Cari firma beyanı</div>
    <div>☐ Mutabıkız &nbsp;&nbsp;&nbsp; ☐ Mutabık değiliz — bizim kayıtlarımıza göre bakiye: ............................ ₺ (borç / alacak)</div>
    <table class="sig" style="margin-top:20px"><tr><td>Tarih</td><td style="width:8px;border:none"></td><td>Kaşe / imza</td></tr></table>
  </div>
</div></body></html>
