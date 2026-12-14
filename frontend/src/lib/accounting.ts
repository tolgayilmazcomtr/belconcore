// Muhasebe ortak yardımcıları

export const tl = (n: number | null | undefined, dec = 2) =>
    new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', minimumFractionDigits: dec, maximumFractionDigits: dec }).format(n ?? 0);

export const money = (n: number | null | undefined, currency = 'TRY', dec = 2) =>
    new Intl.NumberFormat('tr-TR', { style: 'currency', currency, minimumFractionDigits: dec, maximumFractionDigits: dec }).format(n ?? 0);

export const num = (s: string | number | null | undefined): number => {
    if (typeof s === 'number') return s;
    if (!s) return 0;
    // "1.250,50" ve "1250.50" ikisini de kabul et
    const t = String(s).trim();
    const normalized = t.includes(',') ? t.replace(/\./g, '').replace(',', '.') : t;
    const n = parseFloat(normalized);
    return isFinite(n) ? n : 0;
};

export const dateTR = (d?: string | null) => (d ? new Date(d.slice(0, 10) + 'T12:00:00').toLocaleDateString('tr-TR') : '—');
export const todayISO = () => new Date().toISOString().slice(0, 10);
export const addDaysISO = (iso: string, days: number) => { const d = new Date(iso + 'T12:00:00'); d.setDate(d.getDate() + days); return d.toISOString().slice(0, 10); };

export const ACCOUNT_TYPES: Record<string, string> = { customer: 'Müşteri', supplier: 'Tedarikçi / taşeron', both: 'Müşteri + tedarikçi' };

export const INVOICE_STATUS: Record<string, { label: string; cls: string }> = {
    draft: { label: 'Taslak', cls: 'bg-slate-100 text-slate-600' },
    sent: { label: 'Açık', cls: 'bg-blue-50 text-blue-700' },
    partial: { label: 'Kısmi ödendi', cls: 'bg-amber-50 text-amber-700' },
    paid: { label: 'Kapandı', cls: 'bg-emerald-50 text-emerald-700' },
    cancelled: { label: 'İptal', cls: 'bg-red-50 text-red-600 line-through' },
};

export const UNITS = ['Adet', 'm²', 'm³', 'm', 'kg', 'ton', 'lt', 'Saat', 'Gün', 'Ay', 'Takım', 'Paket', 'Sefer', 'Götürü'];
export const TAX_RATES = [0, 1, 10, 20];
export const TEVKIFAT: [number, string][] = [[0, '—'], [0.2, '2/10'], [0.3, '3/10'], [0.4, '4/10'], [0.5, '5/10'], [0.7, '7/10'], [0.9, '9/10'], [1, 'Tam']];
export const STOPAJ: [number, string][] = [[0, 'Yok'], [0.03, '%3 (inşaat hakedişi)'], [0.1, '%10'], [0.15, '%15'], [0.2, '%20 (kira / serbest meslek)']];
export const CURRENCIES = ['TRY', 'USD', 'EUR', 'GBP'];

export const VOUCHER_METHODS: Record<string, string> = {
    cash: 'Nakit', bank: 'Banka / havale-EFT', credit_card: 'Kredi kartı', check: 'Çek', note: 'Senet', endorse: 'Müşteri çeki ciro', barter: 'Daire (barter)',
};

export const MOVEMENT_TYPES: Record<string, string> = {
    invoice: 'Fatura', invoice_return: 'İade faturası', receipt: 'Tahsilat', payment: 'Ödeme', legacy_payment: 'Fatura ödemesi',
    check_bounce: 'Karşılıksız / iade çek', barter: 'Daire ile ödeme', opening: 'Açılış bakiyesi', transfer: 'Virman', adjustment: 'Düzeltme',
};

/** Satır hesabı — backend InvoiceCalculator ile birebir aynı */
export function calcLine(q: number, price: number, disc: number, tax: number, tev: number) {
    const r = (x: number) => Math.round(x * 100) / 100;
    const gross = r(q * price);
    const d = r(gross * disc / 100);
    const net = r(gross - d);
    const t = r(net * tax / 100);
    const tv = r(t * tev);
    return { gross, discount: d, net, tax: t, tevkifat: tv, total: r(net + t - tv) };
}

/** Bakiye metni: pozitif → cari bize borçlu (alacağımız), negatif → biz borçluyuz */
export function balanceText(b: number) {
    if (b > 0.009) return { text: `${tl(b)} alacağımız`, short: `${tl(b)} (B)`, cls: 'text-emerald-700' };
    if (b < -0.009) return { text: `${tl(-b)} borcumuz`, short: `${tl(-b)} (A)`, cls: 'text-red-600' };
    return { text: 'Kapalı', short: tl(0), cls: 'text-slate-500' };
}
