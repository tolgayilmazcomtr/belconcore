import api from '@/lib/api';

/* eslint-disable @typescript-eslint/no-explicit-any */

export const CONTRACT_TYPES: Record<string, string> = {
    customer_sale: 'Daire satış', land_share: 'Kat karşılığı arsa', contractor: 'Taşeron', supplier: 'Tedarik / alım', other: 'Diğer',
};

export const CONTRACT_STATUS: Record<string, { label: string; cls: string }> = {
    draft: { label: 'Taslak', cls: 'bg-amber-50 text-amber-700 border-amber-200' },
    active: { label: 'İmzalandı', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    completed: { label: 'Tamamlandı', cls: 'bg-slate-100 text-slate-700 border-slate-200' },
    cancelled: { label: 'İptal', cls: 'bg-red-50 text-red-700 border-red-200' },
};

export const PLAN_METHODS: Record<string, string> = {
    cash: 'Nakit', bank: 'Havale / EFT', check: 'Çek', note: 'Senet', apartment: 'Daire (barter)', vehicle: 'Araç takası', credit: 'Banka kredisi', other: 'Diğer',
};

export const FIELD_TYPES: Record<string, string> = { text: 'Metin', textarea: 'Uzun metin', money: 'Tutar', number: 'Sayı', percent: 'Yüzde', date: 'Tarih' };

export const customerName = (c: any) => (c ? (c.type === 'corporate' && c.company_name ? c.company_name : `${c.first_name ?? ''} ${c.last_name ?? ''}`.trim()) || c.company_name || `#${c.id}` : '');

export const unitCode = (u: any) => (u ? `${u.block?.code || u.block?.name ? (u.block?.code || u.block?.name) + '-' : ''}${u.unit_no}` : '');
export const unitLabel = (u: any) => (u ? `${unitCode(u)} · ${u.block?.name ? u.block.name + ' · ' : ''}Kat ${u.floor_no ?? '-'} · ${u.unit_type}${u.gross_area ? ` · ${Number(u.gross_area)} m²` : ''}` : '');

export const UNIT_STATUS: Record<string, { label: string; cls: string }> = {
    available: { label: 'Satılık', cls: 'text-emerald-700 bg-emerald-50' },
    reserved: { label: 'Rezerve', cls: 'text-amber-700 bg-amber-50' },
    sold: { label: 'Satıldı', cls: 'text-red-700 bg-red-50' },
    not_for_sale: { label: 'Satışa kapalı', cls: 'text-slate-600 bg-slate-100' },
};

/** Sunucudan dosya indirir; ad Content-Disposition'dan alınır */
export async function downloadFile(url: string, fallback: string, open = false) {
    const r = await api.get(url, { responseType: 'blob' });
    const cd: string = r.headers['content-disposition'] || '';
    const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
    const name = m ? decodeURIComponent(m[1]) : fallback;
    const href = URL.createObjectURL(r.data);
    if (open) { window.open(href, '_blank'); return; }
    const a = document.createElement('a');
    a.href = href; a.download = name; a.click();
    setTimeout(() => URL.revokeObjectURL(href), 4000);
}

let variablesCache: Promise<any> | null = null;
export function loadVariables(): Promise<{ groups: { group: string; items: { key: string; label: string; sample: string }[] }[]; methods: Record<string, string> }> {
    variablesCache ??= api.get('/contract-templates/variables').then(r => ({ groups: r.data.data, methods: r.data.methods })).catch(e => { variablesCache = null; throw e; });
    return variablesCache;
}

export const apiError = (e: any, fb = 'İşlem başarısız.') =>
    e?.response?.data?.errors ? String(Object.values(e.response.data.errors).flat()[0]) : e?.response?.data?.message || fb;
