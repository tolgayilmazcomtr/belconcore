'use client';

import React, { useCallback, useEffect, useMemo, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { CostItemSelect, FinanceAccountSelect, useAccountingLists } from '@/components/accounting/AccountingSelects';
import { Loader2, Plus, Trash2, FileText, Check, Undo2, Wallet, Pencil, HardHat, X } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

interface ContractRow { id: number; type: string; title: string; counterparty?: string; total_value: number; status: string; cost_item_id?: number | null }
interface Item { description: string; unit: string; quantity: string; unit_price: string; cost_item_id: number | '' }
interface PP {
    id: number; no: number; date: string; period_start?: string; period_end?: string; status: 'draft' | 'approved' | 'paid';
    gross_amount: number; kdv_rate: number; tevkifat_rate: number; stopaj_rate: number; teminat_rate: number;
    advance_deduction: number; other_deduction: number; other_deduction_note?: string;
    kdv_amount: number; tevkifat_amount: number; stopaj_amount: number; teminat_amount: number; net_payable: number;
    paid_date?: string; cost_item_id?: number | null; notes?: string; items: any[];
}

const tl = (n: number | null | undefined) => new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', maximumFractionDigits: 2 }).format(n ?? 0);
const dateTR = (d?: string | null) => (d ? new Date(d.slice(0, 10) + 'T12:00:00').toLocaleDateString('tr-TR') : '—');
const today = () => new Date().toISOString().slice(0, 10);
const STATUS: Record<string, { label: string; cls: string }> = {
    draft: { label: 'Taslak', cls: 'bg-slate-100 text-slate-600' },
    approved: { label: 'Onaylandı', cls: 'bg-blue-100 text-blue-700' },
    paid: { label: 'Ödendi', cls: 'bg-emerald-100 text-emerald-700' },
};
const TEVKIFAT: [number, string][] = [[0, 'Yok'], [0.2, '2/10'], [0.3, '3/10'], [0.4, '4/10'], [0.5, '5/10'], [0.7, '7/10'], [0.9, '9/10']];

const blankItem = (): Item => ({ description: '', unit: '', quantity: '', unit_price: '', cost_item_id: '' });

export default function ProgressPaymentsPage() {
    const { activeProject } = useProjectStore();
    const [contracts, setContracts] = useState<ContractRow[] | null>(null);
    const [selected, setSelected] = useState<ContractRow | null>(null);
    const [list, setList] = useState<PP[]>([]);
    const [summary, setSummary] = useState<any>(null);
    const [editing, setEditing] = useState<PP | 'new' | null>(null);
    const [paying, setPaying] = useState<PP | null>(null);

    useEffect(() => {
        if (!activeProject) return;
        api.get('/contracts').then(r => {
            const all: ContractRow[] = (r.data.data || []).filter((c: ContractRow) => c.type !== 'customer_sale');
            setContracts(all);
            setSelected(s => s ?? all[0] ?? null);
        }).catch(() => setContracts([]));
    }, [activeProject]);

    // Seçili sözleşmenin hakedişleri; load() yeniden yükletir. Sözleşme değişirse eski yanıt yok sayılır.
    const [reloadKey, setReloadKey] = useState(0);
    const load = useCallback(() => setReloadKey(k => k + 1), []);
    useEffect(() => {
        if (!selected) return;
        let alive = true;
        api.get(`/contracts/${selected.id}/progress-payments`)
            .then(r => { if (alive) { setList(r.data.data); setSummary(r.data.summary); } })
            .catch(() => toast.error('Hakedişler yüklenemedi.'));
        return () => { alive = false; };
    }, [selected, reloadKey]);

    const act = async (pp: PP, action: 'approve' | 'unapprove' | 'unpay' | 'delete') => {
        const msg = { approve: 'Hakediş onaylansın mı?', unapprove: 'Onay geri alınsın mı?', unpay: 'Ödeme geri alınsın mı? Kasa hareketi silinir.', delete: 'Taslak hakediş silinsin mi?' }[action];
        if (!confirm(msg)) return;
        try {
            if (action === 'delete') await api.delete(`/progress-payments/${pp.id}`);
            else await api.post(`/progress-payments/${pp.id}/${action}`);
            toast.success('İşlem tamam.');
            load();
            if (action === 'unpay' && activeProject) useAccountingLists.getState().load(activeProject.id, true);
        } catch (e: any) { toast.error(e?.response?.data?.message || 'İşlem yapılamadı.'); }
    };

    const pdf = async (pp: PP) => {
        try {
            const r = await api.get(`/progress-payments/${pp.id}/pdf`, { responseType: 'blob' });
            window.open(URL.createObjectURL(r.data), '_blank');
        } catch { toast.error('PDF açılamadı.'); }
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;

    return (
        <div className="max-w-[1500px] mx-auto w-full px-3 sm:px-4 pt-6 pb-10">
            <div className="mb-4">
                <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-slate-900 flex items-center gap-2"><HardHat className="w-6 h-6" /> Taşeron Hakedişleri</h1>
                <p className="text-sm text-slate-500 mt-1">Kesintiler (KDV tevkifatı, stopaj, teminat, avans) otomatik hesaplanır. Ödenen hakediş seçilen kasadan gider olarak düşer.</p>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-[300px_1fr] gap-4">
                <aside className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden h-fit">
                    <div className="px-4 py-3 border-b text-xs font-semibold text-slate-500 uppercase tracking-wide">Taşeron / tedarikçi sözleşmeleri</div>
                    {contracts === null ? <div className="p-6 flex justify-center"><Loader2 className="w-5 h-5 animate-spin text-slate-400" /></div>
                        : contracts.length === 0 ? <p className="p-4 text-sm text-slate-500">Sözleşmeler ekranından taşeron sözleşmesi ekleyin.</p>
                        : contracts.map(c => (
                            <button key={c.id} onClick={() => { setSelected(c); setEditing(null); }}
                                className={`w-full text-left px-4 py-2.5 border-b last:border-0 hover:bg-slate-50 ${selected?.id === c.id ? 'bg-primary/5 border-l-2 border-l-primary' : ''}`}>
                                <p className="text-sm font-medium text-slate-800 truncate">{c.counterparty || c.title}</p>
                                <p className="text-[11px] text-slate-500 truncate">{c.title} · {tl(c.total_value)}</p>
                            </button>
                        ))}
                </aside>

                {selected && (
                    <main className="space-y-4 min-w-0">
                        {summary && (
                            <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
                                {[
                                    ['Sözleşme bedeli', tl(summary.contract_total)],
                                    ['Yapılan iş (onaylı brüt)', tl(summary.gross_approved)],
                                    ['İlerleme', summary.progress_rate !== null ? `%${(summary.progress_rate * 100).toFixed(1)}` : '—'],
                                    ['Ödenen (net)', tl(summary.paid)],
                                    ['Tutulan teminat', tl(summary.teminat_held)],
                                ].map(([l, v]) => (
                                    <div key={l} className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">{l}</p><p className="text-base sm:text-lg font-bold font-mono break-words mt-0.5">{v}</p></div>
                                ))}
                            </div>
                        )}
                        {summary?.progress_rate !== null && summary && (
                            <div className="h-2 bg-slate-100 rounded-full"><div className="h-2 rounded-full bg-[#2a78d6]" style={{ width: `${Math.min(100, summary.progress_rate * 100)}%` }} /></div>
                        )}

                        {editing ? (
                            <PPForm contract={selected} pp={editing === 'new' ? null : editing} lastRates={summary?.last_rates}
                                onCancel={() => setEditing(null)} onSaved={() => { setEditing(null); load(); }} />
                        ) : (
                            <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
                                <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-b">
                                    <h2 className="text-sm font-semibold text-slate-800">{selected.counterparty || selected.title} · hakedişler</h2>
                                    <button onClick={() => setEditing('new')} className="text-xs px-3 py-1.5 rounded bg-slate-900 text-white flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> Yeni hakediş</button>
                                </div>
                                {list.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">Bu sözleşme için henüz hakediş yok.</p> : (
                                    <div className="overflow-x-auto">
                                        <table className="w-full min-w-[820px] text-sm">
                                            <thead className="text-[11px] uppercase tracking-wide text-slate-500"><tr className="border-b">
                                                <th className="text-left py-2 px-3">No</th><th className="text-left px-2">Tarih / dönem</th><th className="text-left px-2">Durum</th>
                                                <th className="text-right px-2">Brüt</th><th className="text-right px-2">KDV</th><th className="text-right px-2">Kesintiler</th><th className="text-right px-2">Net ödenecek</th><th className="px-3" />
                                            </tr></thead>
                                            <tbody>{list.map(pp => {
                                                const ded = pp.tevkifat_amount + pp.stopaj_amount + pp.teminat_amount + pp.advance_deduction + pp.other_deduction;
                                                return (
                                                    <tr key={pp.id} className="border-b last:border-0">
                                                        <td className="py-2 px-3 font-semibold">#{pp.no}</td>
                                                        <td className="px-2">{dateTR(pp.date)}<div className="text-[11px] text-slate-500">{dateTR(pp.period_start)} – {dateTR(pp.period_end)}</div></td>
                                                        <td className="px-2"><span className={`text-xs px-2 py-0.5 rounded ${STATUS[pp.status].cls}`}>{STATUS[pp.status].label}</span>
                                                            {pp.status === 'paid' && <div className="text-[11px] text-slate-500">{dateTR(pp.paid_date)}</div>}</td>
                                                        <td className="px-2 text-right font-mono">{tl(pp.gross_amount)}</td>
                                                        <td className="px-2 text-right font-mono">{tl(pp.kdv_amount)}</td>
                                                        <td className="px-2 text-right font-mono text-red-600">−{tl(ded)}</td>
                                                        <td className="px-2 text-right font-mono font-semibold">{tl(pp.net_payable)}</td>
                                                        <td className="px-3">
                                                            <div className="flex justify-end gap-1">
                                                                <IconBtn title="PDF" onClick={() => pdf(pp)}><FileText className="w-3.5 h-3.5" /></IconBtn>
                                                                {pp.status === 'draft' && <>
                                                                    <IconBtn title="Düzenle" onClick={() => setEditing(pp)}><Pencil className="w-3.5 h-3.5" /></IconBtn>
                                                                    <IconBtn title="Onayla" onClick={() => act(pp, 'approve')}><Check className="w-3.5 h-3.5 text-blue-600" /></IconBtn>
                                                                    <IconBtn title="Sil" onClick={() => act(pp, 'delete')}><Trash2 className="w-3.5 h-3.5 text-red-600" /></IconBtn>
                                                                </>}
                                                                {pp.status === 'approved' && <>
                                                                    <IconBtn title="Öde" onClick={() => setPaying(pp)}><Wallet className="w-3.5 h-3.5 text-emerald-600" /></IconBtn>
                                                                    <IconBtn title="Onayı geri al" onClick={() => act(pp, 'unapprove')}><Undo2 className="w-3.5 h-3.5" /></IconBtn>
                                                                </>}
                                                                {pp.status === 'paid' && <IconBtn title="Ödemeyi geri al" onClick={() => act(pp, 'unpay')}><Undo2 className="w-3.5 h-3.5" /></IconBtn>}
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}</tbody>
                                        </table>
                                    </div>
                                )}
                            </section>
                        )}
                    </main>
                )}
            </div>

            {paying && <PayDialog pp={paying} onClose={() => setPaying(null)} onPaid={() => { setPaying(null); load(); if (activeProject) useAccountingLists.getState().load(activeProject.id, true); }} />}
        </div>
    );
}

function IconBtn({ children, title, onClick }: { children: React.ReactNode; title: string; onClick: () => void }) {
    return <button title={title} onClick={onClick} className="p-1.5 rounded border border-slate-200 hover:bg-slate-50">{children}</button>;
}

function PayDialog({ pp, onClose, onPaid }: { pp: PP; onClose: () => void; onPaid: () => void }) {
    const [acc, setAcc] = useState<number | ''>('');
    const [date, setDate] = useState(today());
    const [busy, setBusy] = useState(false);
    const pay = async () => {
        if (!acc) { toast.error('Kasa / banka seçin.'); return; }
        setBusy(true);
        try {
            await api.post(`/progress-payments/${pp.id}/pay`, { finance_account_id: acc, paid_date: date });
            toast.success('Hakediş ödendi, kasadan düşüldü.');
            onPaid();
        } catch (e: any) { toast.error(e?.response?.data?.message || 'Ödenemedi.'); } finally { setBusy(false); }
    };
    return (
        <div className="fixed inset-0 z-[500] bg-black/40 flex items-center justify-center p-4" onClick={onClose}>
            <div className="bg-white rounded-lg shadow-xl w-full max-w-sm max-h-[90vh] overflow-y-auto p-5 space-y-3" onClick={e => e.stopPropagation()}>
                <h3 className="font-semibold">Hakediş #{pp.no} ödemesi</h3>
                <p className="text-sm">Net ödenecek: <b>{tl(pp.net_payable)}</b></p>
                <label className="block text-xs text-slate-500">Kasa / banka</label>
                <FinanceAccountSelect value={acc} onChange={setAcc} className="w-full h-9 text-sm" emptyLabel="Seçin…" />
                <label className="block text-xs text-slate-500">Ödeme tarihi</label>
                <input type="date" value={date} onChange={e => setDate(e.target.value)} className="w-full h-9 border rounded px-2 text-sm" />
                <div className="flex justify-end gap-2 pt-1">
                    <button onClick={onClose} className="px-3 py-1.5 text-sm border rounded">Vazgeç</button>
                    <button onClick={pay} disabled={busy} className="px-3 py-1.5 text-sm bg-emerald-600 text-white rounded flex items-center gap-1">{busy && <Loader2 className="w-3.5 h-3.5 animate-spin" />} Öde</button>
                </div>
            </div>
        </div>
    );
}

function PPForm({ contract, pp, lastRates, onCancel, onSaved }: {
    contract: ContractRow; pp: PP | null; lastRates?: any; onCancel: () => void; onSaved: () => void;
}) {
    const rates = pp ?? lastRates ?? {};
    const [f, setF] = useState({
        date: pp?.date?.slice(0, 10) ?? today(),
        period_start: pp?.period_start?.slice(0, 10) ?? '',
        period_end: pp?.period_end?.slice(0, 10) ?? today(),
        kdv_rate: String(rates.kdv_rate ?? 0.2),
        tevkifat_rate: String(rates.tevkifat_rate ?? 0),
        stopaj_rate: String(((rates.stopaj_rate ?? 0) * 100).toFixed(2).replace(/\.?0+$/, '')),
        teminat_rate: String(((rates.teminat_rate ?? 0) * 100).toFixed(2).replace(/\.?0+$/, '')),
        advance_deduction: String(pp?.advance_deduction ?? ''),
        other_deduction: String(pp?.other_deduction ?? ''),
        other_deduction_note: pp?.other_deduction_note ?? '',
        notes: pp?.notes ?? '',
    });
    const [costItem, setCostItem] = useState<number | ''>(pp?.cost_item_id ?? contract.cost_item_id ?? '');
    const [items, setItems] = useState<Item[]>(pp?.items?.length
        ? pp.items.map((i: any) => ({ description: i.description, unit: i.unit ?? '', quantity: String(i.quantity), unit_price: String(i.unit_price), cost_item_id: i.cost_item_id ?? '' }))
        : [blankItem()]);
    const [saving, setSaving] = useState(false);
    const set = (k: keyof typeof f, v: string) => setF(p => ({ ...p, [k]: v }));
    const setItem = (i: number, k: keyof Item, v: any) => setItems(list => list.map((it, j) => j === i ? { ...it, [k]: v } : it));

    const calc = useMemo(() => {
        const n = (s: string) => parseFloat(s.replace(',', '.')) || 0;
        const gross = items.reduce((a, it) => a + n(it.quantity) * n(it.unit_price), 0);
        const kdv = gross * n(f.kdv_rate);
        const tev = kdv * n(f.tevkifat_rate);
        const sto = gross * n(f.stopaj_rate) / 100;
        const tem = gross * n(f.teminat_rate) / 100;
        const net = gross + kdv - tev - sto - tem - n(f.advance_deduction) - n(f.other_deduction);
        return { gross, kdv, tev, sto, tem, net };
    }, [items, f]);

    const save = async () => {
        const valid = items.filter(i => i.description.trim() && parseFloat(i.quantity) > 0);
        if (!valid.length) { toast.error('En az bir kalem girin.'); return; }
        setSaving(true);
        const n = (s: string) => parseFloat(s.replace(',', '.')) || 0;
        const body = {
            date: f.date, period_start: f.period_start || null, period_end: f.period_end || null,
            kdv_rate: n(f.kdv_rate), tevkifat_rate: n(f.tevkifat_rate), stopaj_rate: n(f.stopaj_rate) / 100, teminat_rate: n(f.teminat_rate) / 100,
            advance_deduction: n(f.advance_deduction), other_deduction: n(f.other_deduction), other_deduction_note: f.other_deduction_note || null,
            notes: f.notes || null, cost_item_id: costItem || null,
            items: valid.map(i => ({ description: i.description, unit: i.unit || null, quantity: n(i.quantity), unit_price: n(i.unit_price), cost_item_id: i.cost_item_id || null })),
        };
        try {
            if (pp) await api.put(`/progress-payments/${pp.id}`, body);
            else await api.post(`/contracts/${contract.id}/progress-payments`, body);
            toast.success('Hakediş kaydedildi.');
            onSaved();
        } catch (e: any) { toast.error(e?.response?.data?.message || 'Kaydedilemedi.'); } finally { setSaving(false); }
    };

    const inp = 'h-8 text-sm border border-slate-200 rounded px-2 bg-white w-full';
    return (
        <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
            <div className="flex items-center justify-between gap-2 px-4 py-3 border-b">
                <h2 className="text-sm font-semibold min-w-0">{pp ? `Hakediş #${pp.no} düzenle` : 'Yeni hakediş'} · {contract.counterparty || contract.title}</h2>
                <button onClick={onCancel} className="p-1 rounded hover:bg-slate-100"><X className="w-4 h-4" /></button>
            </div>
            <div className="p-3 sm:p-4 space-y-4">
                <div className="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs">
                    <label className="space-y-1"><span className="text-slate-500">Hakediş tarihi</span><input type="date" className={inp} value={f.date} onChange={e => set('date', e.target.value)} /></label>
                    <label className="space-y-1"><span className="text-slate-500">Dönem başı</span><input type="date" className={inp} value={f.period_start} onChange={e => set('period_start', e.target.value)} /></label>
                    <label className="space-y-1"><span className="text-slate-500">Dönem sonu</span><input type="date" className={inp} value={f.period_end} onChange={e => set('period_end', e.target.value)} /></label>
                    <label className="space-y-1"><span className="text-slate-500">İş kalemi (bütçe)</span><CostItemSelect value={costItem} onChange={setCostItem} className="w-full h-8 text-sm" /></label>
                </div>

                <div className="overflow-x-auto">
                    <table className="w-full min-w-[760px] text-sm">
                        <thead className="text-[11px] uppercase text-slate-500"><tr className="border-b">
                            <th className="text-left py-1.5 w-[34%]">Yapılan iş</th><th className="text-left">Birim</th><th className="text-right">Miktar</th><th className="text-right">Birim fiyat</th><th className="text-right">Tutar</th><th className="text-left pl-2">İş kalemi</th><th />
                        </tr></thead>
                        <tbody>{items.map((it, i) => (
                            <tr key={i} className="border-b last:border-0">
                                <td className="py-1 pr-1"><input className={inp} placeholder="ör. C30 beton dökümü" value={it.description} onChange={e => setItem(i, 'description', e.target.value)} /></td>
                                <td className="pr-1 w-20"><input className={inp} placeholder="m³" value={it.unit} onChange={e => setItem(i, 'unit', e.target.value)} /></td>
                                <td className="pr-1 w-24"><input className={`${inp} text-right`} inputMode="decimal" value={it.quantity} onChange={e => setItem(i, 'quantity', e.target.value)} /></td>
                                <td className="pr-1 w-32"><input className={`${inp} text-right`} inputMode="decimal" value={it.unit_price} onChange={e => setItem(i, 'unit_price', e.target.value)} /></td>
                                <td className="text-right font-mono w-32">{tl((parseFloat(it.quantity.replace(',', '.')) || 0) * (parseFloat(it.unit_price.replace(',', '.')) || 0))}</td>
                                <td className="pl-2 w-48"><CostItemSelect value={it.cost_item_id} onChange={v => setItem(i, 'cost_item_id', v)} className="w-full h-8" /></td>
                                <td className="pl-1 w-8">{items.length > 1 && <button onClick={() => setItems(l => l.filter((_, j) => j !== i))} className="p-1 text-red-600"><Trash2 className="w-3.5 h-3.5" /></button>}</td>
                            </tr>
                        ))}</tbody>
                    </table>
                    <button onClick={() => setItems(l => [...l, blankItem()])} className="mt-2 text-xs text-blue-600 flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> Kalem ekle</button>
                </div>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div className="grid grid-cols-2 gap-3 text-xs h-fit">
                        <label className="space-y-1"><span className="text-slate-500">KDV oranı</span>
                            <select className={inp} value={f.kdv_rate} onChange={e => set('kdv_rate', e.target.value)}>{[0, 0.01, 0.1, 0.2].map(r => <option key={r} value={r}>%{r * 100}</option>)}</select></label>
                        <label className="space-y-1"><span className="text-slate-500">KDV tevkifatı</span>
                            <select className={inp} value={f.tevkifat_rate} onChange={e => set('tevkifat_rate', e.target.value)}>{TEVKIFAT.map(([r, l]) => <option key={r} value={r}>{l}</option>)}</select></label>
                        <label className="space-y-1"><span className="text-slate-500">Stopaj (%)</span><input className={inp} inputMode="decimal" value={f.stopaj_rate} onChange={e => set('stopaj_rate', e.target.value)} placeholder="ör. 3" /></label>
                        <label className="space-y-1"><span className="text-slate-500">Teminat kesintisi (%)</span><input className={inp} inputMode="decimal" value={f.teminat_rate} onChange={e => set('teminat_rate', e.target.value)} placeholder="ör. 5" /></label>
                        <label className="space-y-1"><span className="text-slate-500">Avans mahsubu (₺)</span><input className={inp} inputMode="decimal" value={f.advance_deduction} onChange={e => set('advance_deduction', e.target.value)} /></label>
                        <label className="space-y-1"><span className="text-slate-500">Diğer kesinti (₺)</span><input className={inp} inputMode="decimal" value={f.other_deduction} onChange={e => set('other_deduction', e.target.value)} /></label>
                        <label className="space-y-1 col-span-2"><span className="text-slate-500">Diğer kesinti açıklaması</span><input className={inp} value={f.other_deduction_note} onChange={e => set('other_deduction_note', e.target.value)} placeholder="ör. malzeme bedeli, ceza" /></label>
                        <label className="space-y-1 col-span-2"><span className="text-slate-500">Not</span><input className={inp} value={f.notes} onChange={e => set('notes', e.target.value)} /></label>
                    </div>
                    <div className="rounded-lg border bg-slate-50 p-4 text-sm space-y-1.5 h-fit">
                        {[
                            ['Brüt iş tutarı', calc.gross, ''], ['KDV', calc.kdv, '+'], ['KDV tevkifatı', calc.tev, '−'], ['Stopaj', calc.sto, '−'],
                            ['Teminat', calc.tem, '−'], ['Avans mahsubu', parseFloat(f.advance_deduction) || 0, '−'], ['Diğer kesinti', parseFloat(f.other_deduction) || 0, '−'],
                        ].map(([l, v, s]) => (Number(v) > 0 || l === 'Brüt iş tutarı') && (
                            <div key={String(l)} className="flex justify-between"><span className="text-slate-600">{l}</span><span className="font-mono">{s}{tl(Number(v))}</span></div>
                        ))}
                        <div className="flex justify-between border-t pt-2 mt-2 font-bold text-base"><span>Net ödenecek</span><span className="font-mono">{tl(calc.net)}</span></div>
                        <p className="text-[11px] text-slate-500 pt-1">Kayıttan sonra sunucuda aynı formülle yeniden hesaplanır.</p>
                    </div>
                </div>

                <div className="flex justify-end gap-2">
                    <button onClick={onCancel} className="px-3 py-1.5 text-sm border rounded">Vazgeç</button>
                    <button onClick={save} disabled={saving} className="px-4 py-1.5 text-sm bg-slate-900 text-white rounded flex items-center gap-1">{saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />} Taslak olarak kaydet</button>
                </div>
            </div>
        </section>
    );
}
