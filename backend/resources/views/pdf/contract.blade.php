<!DOCTYPE html>
<html lang="tr"><head><meta charset="UTF-8">
<style>
@page { margin: 22mm 18mm 22mm 18mm; }
body { font-family: DejaVu Sans, sans-serif; font-size: 10px; line-height: 1.45; color: #1e293b; }
header { position: fixed; top: -15mm; left: 0; right: 0; height: 10mm; font-size: 8px; color: #64748b; border-bottom: 1px solid #e2e8f0; }
footer { position: fixed; bottom: -15mm; left: 0; right: 0; height: 10mm; font-size: 8px; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 3px; }
.wm { position: fixed; top: 38%; left: 8%; font-size: 90px; color: rgba(220, 38, 38, 0.08); transform: rotate(-30deg); }
@include('pdf._contract_styles')
</style></head>
<body>
<header><table style="margin:0"><tr><td style="border:0">{{ $c->project?->company_name ?: $c->project?->name }}</td><td style="border:0;text-align:right">{{ $c->contract_no }} · {{ $c->title }}</td></tr></table></header>
<footer><table style="margin:0"><tr><td style="border:0">Taraf parafları: ____________ &nbsp; ____________</td><td style="border:0;text-align:right"></td></tr></table></footer>
@if($draft)<div class="wm">TASLAK</div>@endif
<main>{!! $body !!}</main>
</body></html>
