<?php

namespace App\Services\Accounting;

/**
 * Fatura satır ve toplam hesabı (Türk faturalarına uygun):
 *   satır tutarı   = miktar × birim fiyat
 *   iskonto        = satır tutarı × iskonto %
 *   matrah (net)   = satır tutarı − iskonto
 *   KDV            = matrah × KDV %
 *   KDV tevkifatı  = KDV × tevkifat oranı (ör. 4/10 = 0,4)
 *   satır toplamı  = matrah + KDV − tevkifat
 * Fatura: stopaj = Σ matrah × stopaj oranı; ödenecek = Σ matrah + Σ KDV − Σ tevkifat − stopaj.
 */
class InvoiceCalculator
{
    /**
     * @param array<int, array{quantity: float|int|string, unit_price: float|int|string, tax_rate: float|int|string, discount_rate?: mixed, tevkifat_rate?: mixed}> $items
     * @return array{lines: array<int, array>, subtotal: float, discount_total: float, tax_total: float, tevkifat_total: float, stopaj_amount: float, total: float}
     */
    public static function compute(array $items, float $stopajRate = 0): array
    {
        $lines = [];
        $sub = $disc = $tax = $tev = 0.0;
        foreach ($items as $it) {
            $gross = round((float) $it['quantity'] * (float) $it['unit_price'], 2);
            $d = round($gross * (float) ($it['discount_rate'] ?? 0) / 100, 2);
            $net = round($gross - $d, 2);
            $t = round($net * (float) $it['tax_rate'] / 100, 2);
            $tv = round($t * (float) ($it['tevkifat_rate'] ?? 0), 2);
            $lines[] = ['discount_amount' => $d, 'net_amount' => $net, 'tax_amount' => $t, 'tevkifat_amount' => $tv, 'total' => round($net + $t - $tv, 2)];
            $sub += $net; $disc += $d; $tax += $t; $tev += $tv;
        }
        $stopaj = round($sub * $stopajRate, 2);
        return [
            'lines' => $lines,
            'subtotal' => round($sub, 2),
            'discount_total' => round($disc, 2),
            'tax_total' => round($tax, 2),
            'tevkifat_total' => round($tev, 2),
            'stopaj_amount' => $stopaj,
            'total' => round($sub + $tax - $tev - $stopaj, 2),
        ];
    }
}
