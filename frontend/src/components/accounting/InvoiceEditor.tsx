'use client';

import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { AccountPicker } from '@/components/accounting/AccountPicker';
import { CostItemSelect } from '@/components/accounting/AccountingSelects';
import { TagInput } from '@/components/accounting/TagInput';
import {
    CURRENCIES, STOPAJ, TAX_RATES, TEVKIFAT, UNITS, addDaysISO, calcLine, money, num, tl, todayISO,
} from '@/lib/accounting';
import { Loader2, Plus, Trash2, Copy, Paperclip, ArrowLeft, Save, Wallet, FileText } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

interface Line { description: string; quantity: string; unit: string; unit_price: string; discount_rate: string; tax_rate: number; tevkifat_rate: number; cost_item_id: number | '' }
const blank = (tax = 20, costItem: number | '' = ''): Line => ({ description: '', quantity: '1', unit: 'Adet', unit_price: '', discount_rate: '', tax_rate: tax, tevkifat_rate: 0, cost_item_id: costItem });

export function InvoiceEditor({ invoiceId, initialType = 'purchase', initialKind = 'normal', initialAccountId }: {
    invoiceId?: number; initialType?: 'sales' | 'purchase'; initialKind?: 'normal' | 'return'; initialAccountId?: number;
}) {
    const router = useRouter();
    const { activeProject, setActiveProject } = useProjectStore();
    const [projects, setProjects] = useState<any[]>([]);
    const [loading, setLoading] = useState(!!invoiceId);
    const [saving, setSaving] = useState(false);
    const [type, setType] = useState<'sales' | 'purchase'>(initialType);
    const [kind, setKind] = useState<'normal' | 'return'>(initialKind);
    const [accountId, setAccountId] = useState<number | null>(initialAccountId ?? null);
    const [h, setH] = useState({
        invoice_no: '', date: todayISO(), due_date: '', document_type: 'paper', currency: 'TRY', fx_rate: '1',
        stopaj_rate: 0, category: '', description: '', notes: '', status: 'sent',
    });
    const [tags, setTags] = useState<string[]>([]);
    const [defaultCost, setDefaultCost] = useState<number | ''>('');
    const [lines, setLines] = useState<Line[]>([blank()]);
    const [file, setFile] = useState<File | null>(null);
    const [existingAttachment, setExistingAttachment] = useState<{ url?: string; name?: string } | null>(null);
    const [paid, setPaid] = useState(0);
    const [suggest, setSuggest] = useState<any[]>([]);
    const fileRef = useRef<HTMLInputElement>(null);

    useEffect(() => { api.get('/projects').then(r => setProjects(r.data.data || [])).catch(() => {}); }, []);

    // Düzenleme: faturayı yükle
    useEffect(() => {
        if (!invoiceId) return;
        let alive = true;
        api.get(`/accounting/invoices/${invoiceId}`).then(r => {
            if (!alive) return;
            const i = r.data.data;
            setType(i.type); setKind(i.kind ?? 'normal'); setAccountId(i.account_id);
            setH({
                invoice_no: i.invoice_no ?? '', date: i.date?.slice(0, 10), due_date: i.due_date?.slice(0, 10) ?? '', document_type: i.document_type,
                currency: i.currency ?? 'TRY', fx_rate: String(i.fx_rate ?? 1), stopaj_rate: Number(i.stopaj_rate ?? 0), category: i.category ?? '',
                description: i.description ?? '', notes: i.notes ?? '', status: i.status === 'draft' ? 'draft' : 'sent',
            });
            setTags(i.tags ?? []); setDefaultCost(i.cost_item_id ?? ''); setPaid(Number(i.paid_amount ?? 0));
            setLines((i.items ?? []).map((it: any) => ({
                description: it.description, quantity: String(it.quantity), unit: it.unit ?? 'Adet', unit_price: String(it.unit_price),
                discount_rate: it.discount_rate ? String(it.discount_rate) : '', tax_rate: Number(it.tax_rate), tevkifat_rate: Number(it.tevkifat_rate ?? 0), cost_item_id: it.cost_item_id ?? '',
            })));
            if (i.attachment_path) setExistingAttachment({ url: `${process.env.NEXT_PUBLIC_API_URL}/storage/${i.attachment_path}`, name: i.attachment_name });
        }).catch(() => toast.error('Fatura yüklenemedi.')).finally(() => setLoading(false));
        return () => { alive = false; };
    }, [invoiceId]);

    // Satır önerileri (önceki faturalardan)
    useEffect(() => {
        if (!activeProject) return;
        api.get('/accounting/invoices/item-suggestions', { params: { type } }).then(r => setSuggest(r.data.data || [])).catch(() => {});
    }, [activeProject, type]);

    const setLine = (i: number, patch: Partial<Line>) => setLines(ls => ls.map((l, j) => (j === i ? { ...l, ...patch } : l)));
    const applySuggestion = (i: number, desc: string) => {
        const s = suggest.find(x => x.description === desc);
        if (!s) return;
        setLine(i, { unit: s.unit || 'Adet', unit_price: lines[i].unit_price || String(s.unit_price), tax_rate: Number(s.tax_rate), tevkifat_rate: Number(s.tevkifat_rate ?? 0), cost_item_id: s.cost_item_id ?? lines[i].cost_item_id });
    };

    const calc = useMemo(() => {
        const rows = lines.map(l => calcLine(num(l.quantity), num(l.unit_price), num(l.discount_rate), l.tax_rate, l.tevkifat_rate));
        const sum = (k: keyof ReturnType<typeof calcLine>) => rows.reduce((a, r) => a + r[k], 0);
        const sub = Math.round(sum('net') * 100) / 100;
        const stopaj = Math.round(sub * h.stopaj_rate * 100) / 100;
        const byRate: Record<number, number> = {};
        lines.forEach((l, i) => { byRate[l.tax_rate] = (byRate[l.tax_rate] ?? 0) + rows[i].tax; });
        return { rows, gross: sum('gross'), discount: sum('discount'), net: sub, tax: sum('tax'), tevkifat: sum('tevkifat'), stopaj, byRate,
            total: Math.round((sub + sum('tax') - sum('tevkifat') - stopaj) * 100) / 100 };
    }, [lines, h.stopaj_rate]);

    const fx = h.currency === 'TRY' ? 1 : num(h.fx_rate) || 1;

    const save = async (opts: { draft?: boolean; thenPay?: boolean } = {}) => {
        if (!accountId) { toast.error('Cari seçin.'); return; }
        const valid = lines.filter(l => l.description.trim() && num(l.quantity) > 0);
        if (!valid.length) { toast.error('En az bir kalem girin.'); return; }
        if (paid > 0 && calc.total + 0.009 < paid) { toast.error(`Bu faturaya ${tl(paid)} ödeme yapılmış; toplam bunun altına inemez.`); return; }
        setSaving(true);
        const body: any = {
            active_project_id: activeProject?.id, type, kind, account_id: accountId,
            invoice_no: h.invoice_no || null, date: h.date, due_date: h.due_date || null, document_type: h.document_type,
            currency: h.currency, fx_rate: fx, stopaj_rate: h.stopaj_rate, category: h.category || null, description: h.description || null,
            notes: h.notes || null, tags, cost_item_id: defaultCost || null,
            status: opts.draft ? 'draft' : 'sent', draft: !!opts.draft,
            items: valid.map(l => ({
                description: l.description.trim(), quantity: num(l.quantity), unit: l.unit || 'Adet', unit_price: num(l.unit_price),
                discount_rate: num(l.discount_rate), tax_rate: l.tax_rate, tevkifat_rate: l.tevkifat_rate, cost_item_id: l.cost_item_id || defaultCost || null,
            })),
        };
        try {
            const r = invoiceId ? await api.put(`/accounting/invoices/${invoiceId}`, body) : await api.post('/accounting/invoices', body);
            const id = r.data.data.id;
            if (file) {
                const fd = new FormData(); fd.append('file', file);
                await api.post(`/accounting/invoices/${id}/attachment`, fd, { headers: { 'Content-Type': 'multipart/form-data' } }).catch(() => toast.error('Fatura kaydedildi ama ek yüklenemedi.'));
            }
            toast.success(invoiceId ? 'Fatura güncellendi.' : 'Fatura kaydedildi.');
            if (opts.thenPay && kind === 'normal') {
                router.push(`/accounting/vouchers/new?direction=${type === 'sales' ? 'receipt' : 'payment'}&account_id=${accountId}&invoice_id=${id}`);
            } else router.push(`/accounting/invoices/${id}`);
        } catch (e: any) {
            const errs = e?.response?.data?.errors;
            toast.error(errs ? String(Object.values(errs)[0]) : e?.response?.data?.message || 'Kaydedilemedi.');
        } finally { setSaving(false); }
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;
    if (loading) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;

    const inp = 'w-full h-9 text-sm border border-slate-200 rounded-md px-2 bg-white focus:outline-none focus:ring-1 focus:ring-blue-400';
    const cell = 'h-8 text-sm border border-slate-200 rounded px-1.5 bg-white w-full focus:outline-none focus:ring-1 focus:ring-blue-400';
    const L = ({ children }: { children: React.ReactNode }) => <span className="text-[11px] font-medium text-slate-500">{children}</span>;
    const title = `${type === 'sales' ? 'Satış' : 'Alış'}${kind === 'return' ? ' iade' : ''} faturası`;

    return (
        <div className="max-w-[1400px] mx-auto w-full px-3 sm:px-4 pt-5 space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <button onClick={() => router.back()} className="p-1.5 rounded hover:bg-white"><ArrowLeft className="w-5 h-5" /></button>
                <h1 className="text-xl font-bold text-slate-900 flex items-center gap-2 min-w-0"><FileText className="w-5 h-5" /> {invoiceId ? 'Faturayı düzenle' : `Yeni ${title.toLocaleLowerCase('tr')}`}</h1>
                <div className="ml-auto flex rounded-md border border-slate-200 bg-white p-0.5 text-xs">
                    {(['purchase', 'sales'] as const).map(t => (
                        <button key={t} disabled={!!invoiceId} onClick={() => { setType(t); setAccountId(null); }}
                            className={`px-3 py-1.5 rounded ${type === t ? 'bg-slate-900 text-white' : 'text-slate-600'} disabled:opacity-60`}>{t === 'sales' ? 'Satış' : 'Alış'}</button>
                    ))}
                </div>
                <div className="flex rounded-md border border-slate-200 bg-white p-0.5 text-xs">
                    {(['normal', 'return'] as const).map(k => (
                        <button key={k} disabled={!!invoiceId} onClick={() => setKind(k)}
                            className={`px-3 py-1.5 rounded ${kind === k ? 'bg-slate-900 text-white' : 'text-slate-600'} disabled:opacity-60`}>{k === 'normal' ? 'Normal' : 'İade'}</button>
                    ))}
                </div>
            </div>

            {/* Başlık bilgileri */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 grid grid-cols-2 md:grid-cols-4 xl:grid-cols-6 gap-3">
                <label className="space-y-1 col-span-2"><L>Proje</L>
                    <select className={inp} value={activeProject.id} disabled={!!invoiceId}
                        onChange={e => {
                            const p = projects.find(x => x.id === Number(e.target.value));
                            if (p && confirm(`Fatura "${p.name}" projesine girilecek. Aktif proje değiştirilsin mi?`)) { setActiveProject(p); setAccountId(null); }
                        }}>
                        {(projects.length ? projects : [activeProject]).map((p: any) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select></label>
                <label className="space-y-1 col-span-2"><L>{type === 'sales' ? 'Müşteri (cari)' : 'Tedarikçi / taşeron (cari)'} *</L>
                    <AccountPicker value={accountId} type={type === 'sales' ? 'customer' : 'supplier'} onChange={(id, a) => {
                        setAccountId(id);
                        if (a?.payment_term_days && !h.due_date) setH(p => ({ ...p, due_date: addDaysISO(p.date, a.payment_term_days) }));
                    }} /></label>
                <label className="space-y-1"><L>Fatura no</L><input className={inp} value={h.invoice_no} onChange={e => setH({ ...h, invoice_no: e.target.value })} placeholder="ör. ABC2026000123" /></label>
                <label className="space-y-1"><L>Belge tipi</L>
                    <select className={inp} value={h.document_type} onChange={e => setH({ ...h, document_type: e.target.value })}>
                        <option value="e-invoice">e-Fatura</option><option value="e-archive">e-Arşiv</option><option value="paper">Kâğıt</option>
                    </select></label>
                <label className="space-y-1"><L>Fatura tarihi *</L><input type="date" className={inp} value={h.date} onChange={e => setH({ ...h, date: e.target.value })} /></label>
                <label className="space-y-1"><L>Vade tarihi</L>
                    <div className="flex gap-1">
                        <input type="date" className={inp} value={h.due_date} onChange={e => setH({ ...h, due_date: e.target.value })} />
                    </div>
                    <div className="flex gap-1">{[0, 30, 60, 90].map(d => <button key={d} type="button" onClick={() => setH({ ...h, due_date: addDaysISO(h.date, d) })} className="text-[10px] px-1.5 rounded border text-slate-500 hover:bg-slate-50">{d === 0 ? 'Peşin' : `${d} gün`}</button>)}</div>
                </label>
                <label className="space-y-1"><L>Para birimi</L>
                    <select className={inp} value={h.currency} onChange={e => setH({ ...h, currency: e.target.value, fx_rate: e.target.value === 'TRY' ? '1' : h.fx_rate })}>
                        {CURRENCIES.map(c => <option key={c} value={c}>{c}</option>)}
                    </select></label>
                {h.currency !== 'TRY' && (
                    <label className="space-y-1"><L>Kur (1 {h.currency} = ? ₺)</L><input className={inp} inputMode="decimal" value={h.fx_rate} onChange={e => setH({ ...h, fx_rate: e.target.value })} /></label>
                )}
                <label className="space-y-1"><L>Stopaj</L>
                    <select className={inp} value={h.stopaj_rate} onChange={e => setH({ ...h, stopaj_rate: Number(e.target.value) })}>
                        {STOPAJ.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                    </select></label>
                {type === 'purchase' && (
                    <label className="space-y-1 col-span-2"><L>İş kalemi (tüm satırlar için varsayılan)</L>
                        <CostItemSelect value={defaultCost} onChange={setDefaultCost} className="w-full h-9 text-sm" /></label>
                )}
                <label className="space-y-1"><L>Kategori</L><input className={inp} value={h.category} onChange={e => setH({ ...h, category: e.target.value })} placeholder="ör. Malzeme" /></label>
                <label className="space-y-1 col-span-2 xl:col-span-3"><L>Etiketler</L><TagInput value={tags} onChange={setTags} placeholder="ör. blok A, kaba inşaat" /></label>
                <label className="space-y-1 col-span-2 xl:col-span-3"><L>Açıklama</L><input className={inp} value={h.description} onChange={e => setH({ ...h, description: e.target.value })} /></label>
            </section>

            {/* Satırlar */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-x-auto">
                <datalist id="inv-suggest">{suggest.map(s => <option key={s.description} value={s.description} />)}</datalist>
                <datalist id="inv-units">{UNITS.map(u => <option key={u} value={u} />)}</datalist>
                <table className="w-full text-sm min-w-[1100px]">
                    <thead className="text-[11px] uppercase tracking-wide text-slate-500 bg-slate-50">
                        <tr>
                            <th className="text-left py-2 pl-3 w-8">#</th><th className="text-left">Mal / hizmet</th><th className="text-right w-20">Miktar</th><th className="text-left w-24">Birim</th>
                            <th className="text-right w-32">Birim fiyat</th><th className="text-right w-16">İsk. %</th><th className="w-20">KDV</th><th className="w-20">Tevkifat</th>
                            {type === 'purchase' && <th className="text-left w-44">İş kalemi</th>}
                            <th className="text-right w-32 pr-2">Tutar</th><th className="w-16" />
                        </tr>
                    </thead>
                    <tbody>
                        {lines.map((l, i) => (
                            <tr key={i} className="border-t">
                                <td className="pl-3 text-slate-400">{i + 1}</td>
                                <td className="py-1 pr-1"><input list="inv-suggest" className={cell} value={l.description} placeholder="ör. C30 hazır beton"
                                    onChange={e => setLine(i, { description: e.target.value })} onBlur={e => applySuggestion(i, e.target.value)} /></td>
                                <td className="pr-1"><input className={`${cell} text-right`} inputMode="decimal" value={l.quantity} onChange={e => setLine(i, { quantity: e.target.value })} /></td>
                                <td className="pr-1"><input list="inv-units" className={cell} value={l.unit} onChange={e => setLine(i, { unit: e.target.value })} /></td>
                                <td className="pr-1"><input className={`${cell} text-right`} inputMode="decimal" value={l.unit_price} onChange={e => setLine(i, { unit_price: e.target.value })} placeholder="0,00" /></td>
                                <td className="pr-1"><input className={`${cell} text-right`} inputMode="decimal" value={l.discount_rate} onChange={e => setLine(i, { discount_rate: e.target.value })} placeholder="0" /></td>
                                <td className="pr-1"><select className={cell} value={l.tax_rate} onChange={e => setLine(i, { tax_rate: Number(e.target.value) })}>{TAX_RATES.map(r => <option key={r} value={r}>%{r}</option>)}</select></td>
                                <td className="pr-1"><select className={cell} value={l.tevkifat_rate} onChange={e => setLine(i, { tevkifat_rate: Number(e.target.value) })}>{TEVKIFAT.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select></td>
                                {type === 'purchase' && <td className="pr-1"><CostItemSelect value={l.cost_item_id} onChange={v => setLine(i, { cost_item_id: v })} className="w-full h-8" /></td>}
                                <td className="text-right font-mono pr-2">{money(calc.rows[i]?.total, h.currency)}</td>
                                <td className="pr-2">
                                    <div className="flex gap-0.5 justify-end">
                                        <button title="Çoğalt" onClick={() => setLines(ls => [...ls.slice(0, i + 1), { ...l }, ...ls.slice(i + 1)])} className="p-1 text-slate-400 hover:text-slate-700"><Copy className="w-3.5 h-3.5" /></button>
                                        {lines.length > 1 && <button title="Sil" onClick={() => setLines(ls => ls.filter((_, j) => j !== i))} className="p-1 text-red-500"><Trash2 className="w-3.5 h-3.5" /></button>}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <div className="px-3 py-2 border-t">
                    <button onClick={() => setLines(ls => [...ls, blank(ls[ls.length - 1]?.tax_rate ?? 20, defaultCost)])} className="text-xs text-blue-600 flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> Satır ekle</button>
                </div>
            </section>

            <div className="grid grid-cols-1 lg:grid-cols-[1fr_380px] gap-4">
                <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                    <label className="space-y-1 block"><L>Not (faturada / iç not)</L><textarea className="w-full text-sm border border-slate-200 rounded-md p-2" rows={3} value={h.notes} onChange={e => setH({ ...h, notes: e.target.value })} /></label>
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        <input ref={fileRef} type="file" accept=".pdf,.jpg,.jpeg,.png,.xml" className="hidden" onChange={e => setFile(e.target.files?.[0] ?? null)} />
                        <button onClick={() => fileRef.current?.click()} className="px-3 py-1.5 border rounded-md flex items-center gap-1.5"><Paperclip className="w-4 h-4" /> Fatura görseli / PDF ekle</button>
                        {file ? <span className="text-slate-600 break-all">{file.name}</span> : existingAttachment?.name ? <span className="text-slate-600 break-all">Mevcut ek: {existingAttachment.name}</span> : <span className="text-slate-400 text-xs">e-Fatura PDF, XML veya fotoğraf</span>}
                    </div>
                    {paid > 0 && <p className="text-xs text-amber-700">Bu faturaya {tl(paid)} ödeme/tahsilat bağlı. Toplam bunun altına indirilemez.</p>}
                </section>

                <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 text-sm space-y-1.5">
                    {[
                        ['Ara toplam', calc.gross, ''],
                        ['İskonto', calc.discount, '−'],
                        ['Matrah', calc.net, ''],
                        ...Object.entries(calc.byRate).filter(([, v]) => v > 0).map(([r, v]) => [`KDV %${r}`, v, '+']),
                        ['KDV tevkifatı', calc.tevkifat, '−'],
                        ['Stopaj', calc.stopaj, '−'],
                    ].filter(([l, v]) => Number(v) > 0 || l === 'Matrah').map(([l, v, s]) => (
                        <div key={String(l)} className="flex justify-between"><span className="text-slate-600">{l}</span><span className="font-mono">{s}{money(Number(v), h.currency)}</span></div>
                    ))}
                    <div className="flex justify-between border-t pt-2 mt-1 text-lg font-bold"><span>{kind === 'return' ? 'İade toplamı' : 'Ödenecek'}</span><span className="font-mono">{money(calc.total, h.currency)}</span></div>
                    {h.currency !== 'TRY' && <div className="flex justify-between text-xs text-slate-500"><span>TL karşılığı</span><span className="font-mono">{tl(calc.total * fx)}</span></div>}
                </section>
            </div>

            {/* Eylem çubuğu: kaydırma alanının altına yapışık (fixed değil; kenar çubuğunun üstüne binmez, içeriği örtmez) */}
            <div className="sticky bottom-0 -mx-3 sm:-mx-4 bg-white/95 backdrop-blur border-t px-3 sm:px-4 py-3 flex flex-wrap justify-end gap-2 z-30">
                <button onClick={() => router.back()} className="px-4 py-2 text-sm border rounded-md">Vazgeç</button>
                {!invoiceId && <button onClick={() => save({ draft: true })} disabled={saving} className="px-4 py-2 text-sm border rounded-md">Taslak kaydet</button>}
                <button onClick={() => save()} disabled={saving} className="px-4 py-2 text-sm bg-slate-900 text-white rounded-md flex items-center gap-1.5">
                    {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />} Kaydet
                </button>
                {kind === 'normal' && (
                    <button onClick={() => save({ thenPay: true })} disabled={saving} className="px-4 py-2 text-sm bg-emerald-600 text-white rounded-md flex items-center gap-1.5">
                        <Wallet className="w-4 h-4" /> Kaydet ve {type === 'sales' ? 'tahsilat al' : 'ödeme yap'}
                    </button>
                )}
            </div>
        </div>
    );
}
