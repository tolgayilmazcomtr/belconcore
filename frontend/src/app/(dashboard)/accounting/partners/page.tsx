'use client';

import React, { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { CostItemSelect, FinanceAccountSelect, useAccountingLists } from '@/components/accounting/AccountingSelects';
import { Loader2, Users, FileText, Plus, Trash2, ArrowRight, CheckCircle2, Download, Handshake } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

const tl = (n: number | null | undefined) => new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', maximumFractionDigits: 0 }).format(n ?? 0);
const dateTR = (d?: string | null) => (d ? new Date(d.slice(0, 10) + 'T12:00:00').toLocaleDateString('tr-TR') : '—');
const today = () => new Date().toISOString().slice(0, 10);
const pctTxt = (n: number) => `%${Number(n.toFixed(2))}`;

// Ortak başına sabit renk (sıra değil kimlik): referans kategorik paletin ilk slotları
const PARTNER_COLORS = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'];

const TYPE_INFO: Record<string, { label: string; sign: 1 | -1; cash: boolean; hint: string }> = {
    capital_in: { label: 'Sermaye / para koydu', sign: 1, cash: true, hint: 'Ortak projenin kasasına/bankasına para yatırdı.' },
    expense_on_behalf: { label: 'Proje giderini cebinden ödedi', sign: 1, cash: false, hint: 'Proje gideri ortağın kendi hesabından ödendi (kasaya uğramadı).' },
    in_kind: { label: 'Ayni katkı (arsa, malzeme)', sign: 1, cash: false, hint: 'Para dışı katkı; değeri girilir, proje maliyetine eklenir.' },
    withdrawal: { label: 'Para çekti', sign: -1, cash: true, hint: 'Ortak proje kasasından para aldı.' },
    income_kept: { label: 'Proje gelirini kendi aldı', sign: -1, cash: false, hint: 'Ör. daire peşinatını kendi hesabına aldı.' },
    profit_distribution: { label: 'Kâr payı aldı', sign: -1, cash: true, hint: 'Kâr dağıtımı olarak ödeme.' },
    partner_to_partner: { label: 'Başka ortağa ödedi', sign: 1, cash: false, hint: 'Ortaklar arası doğrudan ödeme (kasayı etkilemez).' },
    adjustment: { label: 'Düzeltme', sign: 1, cash: false, hint: 'Artı veya eksi tutar girilebilir.' },
};

type Tab = 'summary' | 'transactions' | 'partners';

export default function PartnersPage() {
    const { activeProject } = useProjectStore();
    const [tab, setTab] = useState<Tab>('summary');
    const [partners, setPartners] = useState<any[] | null>(null);
    const [shareSum, setShareSum] = useState(0);
    const [report, setReport] = useState<any>(null);
    const [method, setMethod] = useState<'expense' | 'net_funding'>('expense');
    const [asOf, setAsOf] = useState(today());
    const [forbidden, setForbidden] = useState(false);
    const [reloadKey, setReloadKey] = useState(0);
    const reload = useCallback(() => setReloadKey(k => k + 1), []);

    useEffect(() => {
        if (!activeProject) return;
        let alive = true;
        Promise.all([api.get('/partners'), api.get('/partners/settlement', { params: { method, as_of: asOf } })])
            .then(([p, s]) => { if (!alive) return; setPartners(p.data.data); setShareSum(p.data.share_sum); setReport(s.data.data); })
            .catch(e => { if (alive && e?.response?.status === 403) setForbidden(true); });
        return () => { alive = false; };
    }, [activeProject, method, asOf, reloadKey]);

    const color = (id: number) => PARTNER_COLORS[Math.max(0, (partners ?? []).findIndex(p => p.id === id)) % PARTNER_COLORS.length];

    const pdf = async () => {
        try {
            const r = await api.get('/partners/settlement', { params: { method, as_of: asOf, format: 'pdf' }, responseType: 'blob' });
            window.open(URL.createObjectURL(r.data), '_blank');
        } catch { toast.error('PDF açılamadı.'); }
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;
    if (forbidden) return <div className="p-10 text-center text-slate-500">Ortak hesaplarını yalnızca yönetici ve muhasebe rolleri görebilir.</div>;

    return (
        <div className="max-w-[1500px] mx-auto w-full px-3 sm:px-4 pt-6 pb-10 space-y-4">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-slate-900 flex items-center gap-2"><Handshake className="w-6 h-6" /> Ortak Hesapları</h1>
                    <p className="text-sm text-slate-500 mt-1">Kim ne koydu, ne aldı, kim kime borçlu · {activeProject.name}</p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    {([['summary', 'Özet ve denkleştirme'], ['transactions', 'Hareketler'], ['partners', 'Ortaklar ve paylar']] as [Tab, string][]).map(([id, l]) => (
                        <button key={id} onClick={() => setTab(id)} className={`text-xs px-3 py-1.5 rounded-md border ${tab === id ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200'}`}>{l}</button>
                    ))}
                </div>
            </div>

            {partners === null ? <div className="flex justify-center py-20"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>
                : partners.length === 0 && tab !== 'partners' ? (
                    <div className="bg-white rounded-xl border p-10 text-center text-slate-500 space-y-3">
                        <Users className="w-8 h-8 mx-auto text-slate-300" />
                        <p>Henüz ortak tanımlanmamış.</p>
                        <button onClick={() => setTab('partners')} className="text-sm px-3 py-1.5 rounded bg-slate-900 text-white">Ortak ekle</button>
                    </div>
                ) : tab === 'summary' ? (
                    <Summary r={report} color={color} method={method} setMethod={setMethod} asOf={asOf} setAsOf={setAsOf} onPdf={pdf} onSettled={reload} shareSum={shareSum} />
                ) : tab === 'transactions' ? (
                    <Transactions partners={partners} color={color} onChanged={reload} />
                ) : (
                    <PartnersTab partners={partners} shareSum={shareSum} color={color} onChanged={reload} />
                )}
        </div>
    );
}

function Summary({ r, color, method, setMethod, asOf, setAsOf, onPdf, onSettled, shareSum }: any) {
    const [busy, setBusy] = useState<string | null>(null);
    if (!r) return <div className="flex justify-center py-10"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div>;

    const markPaid = async (t: any) => {
        if (!confirm(`${t.from} → ${t.to}: ${tl(t.amount)} ödendi olarak kaydedilsin mi?`)) return;
        setBusy(`${t.from_partner_id}-${t.to_partner_id}`);
        try {
            await api.post('/partners/settle', { from_partner_id: t.from_partner_id, to_partner_id: t.to_partner_id, amount: t.amount, date: today() });
            toast.success('Ödeme kaydedildi.');
            onSettled();
        } catch (e: any) { toast.error(e?.response?.data?.message || 'Kaydedilemedi.'); } finally { setBusy(null); }
    };

    const max = Math.max(1, ...r.partners.map((p: any) => Math.max(p.balance, p.required + p.residual_share)));

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className="text-slate-500">Hesap yöntemi:</span>
                <select value={method} onChange={e => setMethod(e.target.value)} className="border rounded px-2 py-1 bg-white">
                    <option value="expense">Toplam gider (her gider pay oranında paylaşılır)</option>
                    <option value="net_funding">Net finansman (gider − gelir)</option>
                </select>
                <span className="text-slate-500 sm:ml-2">Tarih itibarıyla:</span>
                <input type="date" value={asOf} onChange={e => setAsOf(e.target.value)} className="border rounded px-2 py-1 bg-white" />
                <button onClick={onPdf} className="ml-auto px-3 py-1.5 rounded border bg-white flex items-center gap-1"><FileText className="w-3.5 h-3.5" /> Toplantı için PDF</button>
            </div>
            {!r.shares_ok && (
                <p className="text-sm bg-amber-50 border border-amber-200 text-amber-800 rounded-lg px-3 py-2">Pay oranlarının toplamı %{shareSum} — %100 olmalı. &quot;Ortaklar ve paylar&quot; sekmesinden düzeltin.</p>
            )}

            <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
                {[
                    ['Proje giderleri', tl(r.project.total_expense), 'kasa giderleri + cepten ödenen + ayni katkı'],
                    ['Proje gelirleri', tl(r.project.total_income), 'kasa gelirleri + ortağın kendi aldığı gelir'],
                    ['Paylaştırılan', tl(r.project.base), method === 'expense' ? 'toplam gider' : 'gider − gelir'],
                    ['Ortakların net katkısı', tl(r.project.partner_balance_total), 'koyulan − alınan'],
                    ['Projede kullanılmayan', tl(r.project.residual), 'pay oranında ayrıldı'],
                ].map(([l, v, s]) => (
                    <div key={l} className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">{l}</p><p className="text-base sm:text-lg font-bold font-mono break-words mt-0.5">{v}</p><p className="text-[11px] text-slate-400">{s}</p></div>
                ))}
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
                {r.partners.map((p: any) => {
                    const target = p.required + p.residual_share;
                    const pos = p.settlement_position;
                    return (
                        <div key={p.partner_id} className="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
                            <div className="flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <span className="w-3 h-3 rounded-full" style={{ background: color(p.partner_id) }} />
                                    <span className="font-semibold text-slate-800">{p.name}</span>
                                </div>
                                <span className="text-sm font-mono text-slate-600">{pctTxt(p.share_pct)}</span>
                            </div>
                            <div className="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                                <span className="text-slate-500">Koyduğu</span><span className="text-right font-mono">{tl(p.capital_in)}</span>
                                <span className="text-slate-500">Cebinden ödediği gider</span><span className="text-right font-mono">{tl(p.expense_on_behalf)}</span>
                                {p.in_kind > 0 && <><span className="text-slate-500">Ayni katkı</span><span className="text-right font-mono">{tl(p.in_kind)}</span></>}
                                <span className="text-slate-500">Çektiği</span><span className="text-right font-mono text-red-600">−{tl(p.withdrawal)}</span>
                                {p.income_kept > 0 && <><span className="text-slate-500">Kendi aldığı gelir</span><span className="text-right font-mono text-red-600">−{tl(p.income_kept)}</span></>}
                                {p.profit_distribution > 0 && <><span className="text-slate-500">Aldığı kâr payı</span><span className="text-right font-mono text-red-600">−{tl(p.profit_distribution)}</span></>}
                                {(p.paid_to_partners > 0 || p.received_from_partners > 0) && <><span className="text-slate-500">Ortaklara ödediği / aldığı</span><span className="text-right font-mono">{tl(p.paid_to_partners)} / {tl(p.received_from_partners)}</span></>}
                            </div>
                            <div className="space-y-1">
                                <div className="flex justify-between text-xs"><span className="text-slate-600">Bakiye (fiili katkı)</span><span className="font-mono font-semibold">{tl(p.balance)}</span></div>
                                <div className="h-2 bg-slate-100 rounded-full"><div className="h-2 rounded-full" style={{ width: `${Math.max(0, p.balance) / max * 100}%`, background: color(p.partner_id) }} /></div>
                                <div className="flex justify-between text-xs"><span className="text-slate-600">Payına düşen</span><span className="font-mono">{tl(target)}</span></div>
                                <div className="h-2 bg-slate-100 rounded-full"><div className="h-2 rounded-full bg-slate-400" style={{ width: `${Math.max(0, target) / max * 100}%` }} /></div>
                            </div>
                            <div className={`text-sm font-semibold rounded-lg px-3 py-2 ${pos > 0.5 ? 'bg-emerald-50 text-emerald-800' : pos < -0.5 ? 'bg-red-50 text-red-700' : 'bg-slate-50 text-slate-600'}`}>
                                {pos > 0.5 ? `Alacaklı: ${tl(pos)}` : pos < -0.5 ? `Borçlu: ${tl(-pos)}` : 'Denk'}
                            </div>
                        </div>
                    );
                })}
            </div>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                <h2 className="text-sm font-semibold text-slate-800 mb-1">Kim kime ne kadar ödemeli?</h2>
                <p className="text-[11px] text-slate-500 mb-3">Paylara göre denkleşmek için en az sayıda ödeme. Ödeme yapıldığında &quot;Ödendi&quot; ile kaydedin; kasa etkilenmez.</p>
                {r.transfers.length === 0 ? (
                    <p className="text-sm text-emerald-700 flex items-center gap-2"><CheckCircle2 className="w-4 h-4" /> Ortaklar paylarına göre denk, ödeme gerekmiyor.</p>
                ) : (
                    <div className="space-y-2">
                        {r.transfers.map((t: any) => (
                            <div key={`${t.from_partner_id}-${t.to_partner_id}`} className="flex flex-wrap items-center gap-3 border rounded-lg px-3 py-2">
                                <span className="flex items-center gap-1.5 font-medium"><span className="w-2.5 h-2.5 rounded-full" style={{ background: color(t.from_partner_id) }} />{t.from}</span>
                                <ArrowRight className="w-4 h-4 text-slate-400" />
                                <span className="flex items-center gap-1.5 font-medium"><span className="w-2.5 h-2.5 rounded-full" style={{ background: color(t.to_partner_id) }} />{t.to}</span>
                                <span className="font-mono font-bold ml-auto">{tl(t.amount)}</span>
                                <button onClick={() => markPaid(t)} disabled={busy === `${t.from_partner_id}-${t.to_partner_id}`} className="text-xs px-2.5 py-1 rounded bg-emerald-600 text-white">Ödendi</button>
                            </div>
                        ))}
                    </div>
                )}
            </section>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                <h2 className="text-sm font-semibold text-slate-800 mb-1">Kâr dağıtımı simülasyonu</h2>
                <p className="text-[11px] text-slate-500 mb-3">
                    Gerçekleşen kâr (gelir − gider): <b>{tl(r.profit.realized)}</b> · Tahmini proje kârı: <b>{tl(r.profit.projected)}</b>
                    {' '}(satış sözleşmeleri {tl(r.profit.sales_contracts)} + satılmamış stok {tl(r.profit.unsold_stock)} − maliyet tahmini {tl(r.profit.cost_estimate)})
                </p>
                <div className="overflow-x-auto"><table className="w-full min-w-[640px] text-sm">
                    <thead className="text-[11px] uppercase text-slate-500"><tr className="border-b"><th className="text-left py-2">Ortak</th><th className="text-right">Pay</th><th className="text-right">Gerçekleşen kâr payı</th><th className="text-right">Tahmini kâr payı</th><th className="text-right">Alınan kâr payı</th><th className="text-right">Kalan (tahmini)</th></tr></thead>
                    <tbody>{r.profit.per_partner.map((p: any) => (
                        <tr key={p.partner_id} className="border-b last:border-0">
                            <td className="py-1.5">{p.name}</td><td className="text-right font-mono">{pctTxt(p.share_pct)}</td>
                            <td className="text-right font-mono">{tl(p.realized_share)}</td><td className="text-right font-mono">{tl(p.projected_share)}</td>
                            <td className="text-right font-mono">{tl(p.distributed)}</td><td className="text-right font-mono font-semibold">{tl(p.remaining_projected)}</td>
                        </tr>
                    ))}</tbody>
                </table></div>
            </section>
        </div>
    );
}

function Transactions({ partners, color, onChanged }: { partners: any[]; color: (id: number) => string; onChanged: () => void }) {
    const { activeProject } = useProjectStore();
    const [list, setList] = useState<any[] | null>(null);
    const [filter, setFilter] = useState<string>('');
    const [statement, setStatement] = useState<any>(null);
    const [key, setKey] = useState(0);
    const blank = { partner_id: String(partners[0]?.id ?? ''), type: 'capital_in', amount: '', date: today(), counter_partner_id: '', description: '' };
    const [f, setF] = useState(blank);
    const [acc, setAcc] = useState<number | ''>('');
    const [costItem, setCostItem] = useState<number | ''>('');
    const [saving, setSaving] = useState(false);
    const info = TYPE_INFO[f.type];

    useEffect(() => {
        let alive = true;
        api.get('/partner-transactions', { params: filter ? { partner_id: filter } : {} }).then(r => { if (alive) setList(r.data.data); }).catch(() => {});
        if (filter) api.get(`/partners/${filter}/statement`).then(r => { if (alive) setStatement(r.data.data); }).catch(() => {});
        else setStatement(null);
        return () => { alive = false; };
    }, [filter, key]);

    const save = async () => {
        const amount = parseFloat(f.amount.replace(',', '.'));
        if (!amount) { toast.error('Tutar girin.'); return; }
        setSaving(true);
        try {
            await api.post('/partner-transactions', {
                partner_id: Number(f.partner_id), type: f.type, amount, date: f.date, description: f.description || null,
                counter_partner_id: f.type === 'partner_to_partner' ? Number(f.counter_partner_id) : null,
                finance_account_id: info.cash && acc ? acc : null,
                cost_item_id: f.type === 'expense_on_behalf' && costItem ? costItem : null,
            });
            toast.success('Hareket kaydedildi.');
            setF({ ...blank, partner_id: f.partner_id, type: f.type });
            setKey(k => k + 1);
            onChanged();
            if (info.cash && acc && activeProject) useAccountingLists.getState().load(activeProject.id, true);
        } catch (e: any) {
            const errs = e?.response?.data?.errors;
            toast.error(errs ? String(Object.values(errs)[0]) : e?.response?.data?.message || 'Kaydedilemedi.');
        } finally { setSaving(false); }
    };

    const remove = async (t: any) => {
        if (!confirm('Hareket silinsin mi? Kasaya işlendiyse kasa hareketi de silinir.')) return;
        try { await api.delete(`/partner-transactions/${t.id}`); setKey(k => k + 1); onChanged(); }
        catch (e: any) { toast.error(e?.response?.data?.message || e?.response?.data?.errors?.date?.[0] || 'Silinemedi.'); }
    };

    const csv = async () => {
        const r = await api.get(`/partners/${filter}/statement`, { params: { format: 'csv' }, responseType: 'blob' });
        const a = document.createElement('a'); a.href = URL.createObjectURL(r.data); a.download = `ortak-ekstre-${filter}.csv`; a.click();
    };

    const inp = 'h-8 text-sm border border-slate-200 rounded px-2 bg-white w-full';
    return (
        <div className="space-y-4">
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                <h2 className="text-sm font-semibold text-slate-800">Hareket ekle</h2>
                <div className="grid grid-cols-2 md:grid-cols-6 gap-2 text-xs">
                    <label className="space-y-1"><span className="text-slate-500">Ortak</span>
                        <select className={inp} value={f.partner_id} onChange={e => setF({ ...f, partner_id: e.target.value })}>{partners.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
                    <label className="space-y-1 md:col-span-2"><span className="text-slate-500">İşlem</span>
                        <select className={inp} value={f.type} onChange={e => setF({ ...f, type: e.target.value })}>{Object.entries(TYPE_INFO).map(([k, v]) => <option key={k} value={k}>{v.sign > 0 ? '＋' : '－'} {v.label}</option>)}</select></label>
                    <label className="space-y-1"><span className="text-slate-500">Tutar (₺)</span><input className={inp} inputMode="decimal" value={f.amount} onChange={e => setF({ ...f, amount: e.target.value })} /></label>
                    <label className="space-y-1"><span className="text-slate-500">Tarih</span><input type="date" className={inp} value={f.date} onChange={e => setF({ ...f, date: e.target.value })} /></label>
                    {f.type === 'partner_to_partner' && (
                        <label className="space-y-1"><span className="text-slate-500">Kime ödedi</span>
                            <select className={inp} value={f.counter_partner_id} onChange={e => setF({ ...f, counter_partner_id: e.target.value })}>
                                <option value="">Seçin…</option>{partners.filter(p => String(p.id) !== f.partner_id).map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                            </select></label>
                    )}
                    {info.cash && (
                        <label className="space-y-1"><span className="text-slate-500">Kasa / banka</span><FinanceAccountSelect value={acc} onChange={setAcc} className="w-full h-8 text-sm" /></label>
                    )}
                    {f.type === 'expense_on_behalf' && (
                        <label className="space-y-1"><span className="text-slate-500">İş kalemi</span><CostItemSelect value={costItem} onChange={setCostItem} className="w-full h-8 text-sm" /></label>
                    )}
                    <label className="space-y-1 md:col-span-2"><span className="text-slate-500">Açıklama</span><input className={inp} value={f.description} onChange={e => setF({ ...f, description: e.target.value })} /></label>
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-[11px] text-slate-500">{info.hint} {info.cash ? 'Kasa seçilirse proje kasasına otomatik işlenir.' : ''}</p>
                    <button onClick={save} disabled={saving} className="px-4 py-1.5 text-sm bg-slate-900 text-white rounded flex items-center gap-1">{saving ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Plus className="w-3.5 h-3.5" />} Kaydet</button>
                </div>
            </section>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
                <div className="flex flex-wrap items-center gap-2 px-4 py-3 border-b">
                    <h2 className="text-sm font-semibold text-slate-800 mr-auto">Hareketler</h2>
                    <select value={filter} onChange={e => setFilter(e.target.value)} className="text-xs border rounded px-2 py-1 bg-white">
                        <option value="">Tüm ortaklar</option>{partners.map(p => <option key={p.id} value={p.id}>{p.name} (ekstre)</option>)}
                    </select>
                    {filter && <button onClick={csv} className="text-xs px-2.5 py-1 rounded border flex items-center gap-1"><Download className="w-3.5 h-3.5" /> Excel</button>}
                </div>
                {statement ? (
                    <div className="overflow-x-auto"><table className="w-full min-w-[680px] text-sm">
                        <thead className="text-[11px] uppercase text-slate-500"><tr className="border-b"><th className="text-left py-2 px-3">Tarih</th><th className="text-left">İşlem</th><th className="text-left">Açıklama</th><th className="text-right">Lehine (+)</th><th className="text-right">Aleyhine (−)</th><th className="text-right px-3">Bakiye</th></tr></thead>
                        <tbody>{statement.rows.map((r: any) => (
                            <tr key={r.id} className="border-b last:border-0"><td className="py-1.5 px-3">{dateTR(r.date)}</td><td>{r.label}</td><td className="text-slate-600">{r.description}{r.finance_account ? ` · ${r.finance_account}` : ''}</td>
                                <td className="text-right font-mono text-emerald-700">{r.plus ? tl(r.plus) : ''}</td><td className="text-right font-mono text-red-600">{r.minus ? tl(r.minus) : ''}</td><td className="text-right font-mono font-semibold px-3">{tl(r.balance)}</td></tr>
                        ))}</tbody>
                    </table></div>
                ) : list === null ? <div className="p-6 flex justify-center"><Loader2 className="w-5 h-5 animate-spin" /></div> : list.length === 0 ? <p className="p-6 text-center text-sm text-slate-500">Henüz hareket yok.</p> : (
                    <div className="overflow-x-auto"><table className="w-full min-w-[640px] text-sm">
                        <thead className="text-[11px] uppercase text-slate-500"><tr className="border-b"><th className="text-left py-2 px-3">Tarih</th><th className="text-left">Ortak</th><th className="text-left">İşlem</th><th className="text-left">Açıklama</th><th className="text-right">Tutar</th><th className="px-3" /></tr></thead>
                        <tbody>{list.map(t => {
                            const ti = TYPE_INFO[t.type];
                            return (
                                <tr key={t.id} className="border-b last:border-0">
                                    <td className="py-1.5 px-3">{dateTR(t.date)}</td>
                                    <td><span className="inline-flex items-center gap-1.5"><span className="w-2 h-2 rounded-full" style={{ background: color(t.partner_id) }} />{t.partner?.name}</span>{t.counter_partner && <span className="text-slate-500"> → {t.counter_partner.name}</span>}</td>
                                    <td>{ti?.label ?? t.type}</td>
                                    <td className="text-slate-600">{t.description}{t.finance_account ? ` · ${t.finance_account.name}` : ''}</td>
                                    <td className={`text-right font-mono ${ti?.sign < 0 ? 'text-red-600' : 'text-emerald-700'}`}>{ti?.sign < 0 ? '−' : '+'}{tl(Math.abs(t.amount))}</td>
                                    <td className="px-3 text-right"><button onClick={() => remove(t)} className="p-1 text-red-600"><Trash2 className="w-3.5 h-3.5" /></button></td>
                                </tr>
                            );
                        })}</tbody>
                    </table></div>
                )}
            </section>
        </div>
    );
}

function PartnersTab({ partners, shareSum, color, onChanged }: { partners: any[]; shareSum: number; color: (id: number) => string; onChanged: () => void }) {
    const [name, setName] = useState('');
    const [effective, setEffective] = useState(today());
    const [pcts, setPcts] = useState<Record<number, string>>(() => Object.fromEntries(partners.map(p => [p.id, String(p.current_share ?? 0)])));
    const sum = Object.values(pcts).reduce((a, v) => a + (parseFloat(v.replace(',', '.')) || 0), 0);

    const add = async () => {
        if (!name.trim()) return;
        try { await api.post('/partners', { name: name.trim() }); setName(''); onChanged(); toast.success('Ortak eklendi; pay oranını girmeyi unutmayın.'); }
        catch { toast.error('Eklenemedi.'); }
    };
    const saveShares = async () => {
        try {
            await api.put('/partners/shares', { effective_from: effective, shares: partners.map(p => ({ partner_id: p.id, share_pct: parseFloat((pcts[p.id] ?? '0').replace(',', '.')) || 0 })) });
            toast.success(`${dateTR(effective)} tarihinden itibaren geçerli paylar kaydedildi.`);
            onChanged();
        } catch (e: any) { toast.error(e?.response?.data?.errors?.shares?.[0] || 'Kaydedilemedi.'); }
    };
    const remove = async (p: any) => {
        if (!confirm(`${p.name} silinsin mi?`)) return;
        try { await api.delete(`/partners/${p.id}`); onChanged(); } catch (e: any) { toast.error(e?.response?.data?.message || 'Silinemedi.'); }
    };

    return (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                <h2 className="text-sm font-semibold text-slate-800">Ortaklar</h2>
                {partners.map(p => (
                    <div key={p.id} className="flex items-center gap-3 border rounded-lg px-3 py-2">
                        <span className="w-3 h-3 rounded-full" style={{ background: color(p.id) }} />
                        <span className="font-medium flex-1 min-w-0 break-words">{p.name}</span>
                        <span className="text-xs text-slate-500">bakiye {tl(p.balance)}</span>
                        <button onClick={() => remove(p)} className="p-1 text-red-600"><Trash2 className="w-3.5 h-3.5" /></button>
                    </div>
                ))}
                <div className="flex gap-2">
                    <input value={name} onChange={e => setName(e.target.value)} placeholder="Ortak adı (kişi veya şirket)" className="flex-1 min-w-0 h-9 border rounded px-2 text-sm" onKeyDown={e => { if (e.key === 'Enter') add(); }} />
                    <button onClick={add} className="px-3 h-9 rounded bg-slate-900 text-white text-sm flex items-center gap-1"><Plus className="w-4 h-4" /> Ekle</button>
                </div>
            </section>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                <h2 className="text-sm font-semibold text-slate-800">Pay oranları</h2>
                <p className="text-[11px] text-slate-500">Paylar değişirse yeni oranları değişiklik tarihiyle kaydedin; önceki giderler eski oranla, sonrakiler yeni oranla paylaştırılır. Şu anki toplam: %{shareSum}.</p>
                <div className="flex flex-wrap items-center gap-2 text-xs"><span className="text-slate-500">Geçerlilik başlangıcı</span><input type="date" value={effective} onChange={e => setEffective(e.target.value)} className="border rounded px-2 py-1" /></div>
                {partners.map(p => (
                    <div key={p.id} className="flex items-center gap-3">
                        <span className="w-3 h-3 rounded-full" style={{ background: color(p.id) }} />
                        <span className="flex-1 min-w-0 break-words text-sm">{p.name}</span>
                        <input inputMode="decimal" value={pcts[p.id] ?? ''} onChange={e => setPcts(s => ({ ...s, [p.id]: e.target.value }))} className="w-24 h-8 border rounded px-2 text-right text-sm" />
                        <span className="text-sm text-slate-500">%</span>
                    </div>
                ))}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className={`text-sm font-semibold ${Math.abs(sum - 100) < 0.01 ? 'text-emerald-700' : 'text-red-600'}`}>Toplam %{Number(sum.toFixed(2))}</span>
                    <button onClick={saveShares} disabled={Math.abs(sum - 100) > 0.01} className="px-4 py-1.5 text-sm bg-slate-900 text-white rounded disabled:opacity-50">Payları kaydet</button>
                </div>
                {partners.some(p => p.shares?.length > 1) && (
                    <div className="text-[11px] text-slate-500 border-t pt-2">
                        Geçmiş: {Array.from(new Set(partners.flatMap(p => (p.shares ?? []).map((s: any) => s.effective_from.slice(0, 10))))).sort().map(d => (
                            <span key={d as string} className="mr-3">{dateTR(d as string)}: {partners.map(p => `${p.name} %${Number((p.shares.find((s: any) => s.effective_from.slice(0, 10) === d)?.share_pct ?? 0))}`).join(', ')}</span>
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}
