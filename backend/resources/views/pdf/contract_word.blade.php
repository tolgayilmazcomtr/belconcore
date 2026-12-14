<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">
<head><meta charset="UTF-8"><title>{{ $c->contract_no }} {{ $c->title }}</title>
<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom></w:WordDocument></xml><![endif]-->
<style>
@page WordSection1 { size: 21cm 29.7cm; margin: 2.2cm 1.8cm 2.2cm 1.8cm; }
div.WordSection1 { page: WordSection1; }
body { font-family: Calibri, Arial, sans-serif; font-size: 10.5pt; line-height: 1.35; }
@include('pdf._contract_styles')
h1 { font-size: 15pt; } h2 { font-size: 11.5pt; } h3 { font-size: 11pt; }
</style></head>
<body><div class="WordSection1">{!! $body !!}</div></body></html>
