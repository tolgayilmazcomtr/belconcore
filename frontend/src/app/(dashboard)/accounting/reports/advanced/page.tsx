'use client';

import React, { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { Loader2, Download, FileText, Lock, Unlock, AlertTriangle } from 'lucide-react';

// ── Grafik renkleri (dataviz referans paleti) ──
const C_IN = '#2a78d6';   // giriş / gelir
const C_OUT = '#eb6834';  // çıkış / gider

type Tab = 'pnl' | 'cashflow' | 'receivables' | 'payables' | 'budget' | 'unit-sales' | 'vat' | 'statement';
const TABS: { id: Tab; label: string; dated?: boolean }[] = [
    { id: 'pnl', label: 'Gelir – Gider', dated: true },
    { id: 'cashflow', label: 'Nakit Akışı (12 ay)' },
    { id: 'receivables', label: 'Alacaklar' },
    { id: 'payables', label: 'Borçlar' },
    { id: 'budget', label: 'Bütçe & m²' },
    { id: 'unit-sales', label: 'Daire Satışları' },
    { id: 'vat', label: 'KDV', dated: true },
    { id: 'statement', label: 'Cari Ekstre' },
];

const tl = (n: number | null | undefined, dec = 0) =>
    n === null || n === undefined ? '—' : new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', maximumFractionDigits: dec, minimumFractionDigits: dec }).format(n);
const pct = (n: number | null | undefined) => (n === null || n === undefined ? '—' : `%${(n * 100).toFixed(1)}`);
const monthLabel = (m: string) => new Date(m + '-01T12:00:00').toLocaleDateString('tr-TR', { month: 'short', year: '2-digit' });
const dateTR = (d?: string | null) => (d ? new Date(d + 'T12:00:00').toLocaleDateString('tr-TR') : '—');
const iso = (d: Date) => d.toISOString().slice(0, 10);

/* eslint-disable @typescript-eslint/no-explicit-any */

function Stat({ label, value, tone = 'text-slate-900', sub }: { label: string; value: string; tone?: string; sub?: string }) {
    return (
        <div className="bg-white rounded-xl border border-slate-200 p-4">
            <p className="text-xs text-slate-500">{label}</p>
            <p className={`text-xl font-bold font-mono tabular-nums mt-1 ${tone}`}>{value}</p>
            {sub && <p className="text-[11px] text-slate-500 mt-0.5">{sub}</p>}
        </div>
    );
}

function Card({ title, sub, children, right }: { title: string; sub?: string; children: React.ReactNode; right?: React.ReactNode }) {
    return (
        <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
            <div className="px-4 pt-4 pb-2 flex items-start justify-between gap-2">
                <div>
                    <h2 className="text-sm font-semibold text-slate-800">{title}</h2>
                    {sub && <p className="text-[11px] text-slate-500 mt-0.5">{sub}</p>}
                </div>
                {right}
            </div>
            <div className="px-4 pb-4 overflow-x-auto">{children}</div>
        </section>
    );
}

/** Aylık iki seri (giriş/çıkış) gruplu çubuk; tek eksen, hover'da değerler */
function PairBars({ rows, a, b, la, lb }: { rows: any[]; a: string; b: string; la: string; lb: string }) {
    const [hover, setHover] = useState<number | null>(null);
    const max = Math.max(1, ...rows.map(r => Math.max(r[a], r[b])));
    const H = 160;
    return (
        <div>
            <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600 mb-2">
                <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm" style={{ background: C_IN }} />{la}</span>
                <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm" style={{ background: C_OUT }} />{lb}</span>
            </div>
            <div className="flex items-end gap-2 border-b border-slate-200 relative" style={{ height: H }}>
                {rows.map((r, i) => (
                    <div key={r.month} className="flex-1 flex items-end justify-center gap-[2px] h-full relative" onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)}>
                        <div className="w-1/3 max-w-[18px] rounded-t" style={{ height: `${(r[a] / max) * 100}%`, background: C_IN }} />
                        <div className="w-1/3 max-w-[18px] rounded-t" style={{ height: `${(r[b] / max) * 100}%`, background: C_OUT }} />
                        {hover === i && (
                            <div className={`absolute top-0 z-10 bg-white border shadow-md rounded px-2 py-1 text-[11px] whitespace-nowrap pointer-events-none ${i >= rows.length / 2 ? 'right-0' : 'left-0'}`}>
                                <div className="font-medium">{monthLabel(r.month)}</div>
                                <div>{la}: <b>{tl(r[a])}</b></div>
                                <div>{lb}: <b>{tl(r[b])}</b></div>
                            </div>
                        )}
                    </div>
                ))}
            </div>
            <div className="flex gap-2 mt-1">{rows.map(r => <div key={r.month} className="flex-1 text-center text-[10px] text-slate-500">{monthLabel(r.month)}</div>)}</div>
        </div>
    );
}

/** Tahmini bakiye çizgisi (tek seri); sıfırın altı kırmızı bölge */
function BalanceLine({ rows }: { rows: { month: string; balance: number }[] }) {
    const [hover, setHover] = useState<number | null>(null);
    const W = 800, H = 160, L = 8, R = 8, T = 10, B = 10;
    const vals = rows.map(r => r.balance);
    const min = Math.min(0, ...vals), max = Math.max(1, ...vals);
    const x = (i: number) => L + (rows.length <= 1 ? 0 : (i * (W - L - R)) / (rows.length - 1));
    const y = (v: number) => T + (H - T - B) * (1 - (v - min) / (max - min || 1));
    const d = rows.map((r, i) => `${i ? 'L' : 'M'}${x(i)},${y(r.balance)}`).join(' ');
    return (
        <div className="relative">
            <svg viewBox={`0 0 ${W} ${H}`} className="w-full h-auto" onMouseLeave={() => setHover(null)}
                onMouseMove={e => {
                    const rect = (e.currentTarget as SVGSVGElement).getBoundingClientRect();
                    const i = Math.round((((e.clientX - rect.left) / rect.width) * W - L) / ((W - L - R) / Math.max(1, rows.length - 1)));
                    setHover(Math.max(0, Math.min(rows.length - 1, i)));
                }}>
                {min < 0 && <rect x={L} y={y(0)} width={W - L - R} height={H - B - y(0)} fill="#fee2e2" />}
                <line x1={L} x2={W - R} y1={y(0)} y2={y(0)} stroke="#94a3b8" strokeDasharray="3 3" />
                <path d={d} fill="none" stroke={C_IN} strokeWidth={2} />
                {hover !== null && <circle cx={x(hover)} cy={y(rows[hover].balance)} r={4} fill={C_IN} stroke="#fff" strokeWidth={2} />}
            </svg>
            {hover !== null && (
                <div className="absolute top-0 pointer-events-none bg-white border shadow-md rounded px-2 py-1 text-[11px]" style={{ left: `${Math.min(80, (x(hover) / W) * 100)}%` }}>
                    {monthLabel(rows[hover].month)} sonu: <b>{tl(rows[hover].balance)}</b>
                </div>
            )}
            <div className="flex justify-between text-[10px] text-slate-500">{rows.map(r => <span key={r.month}>{monthLabel(r.month)}</span>)}</div>
        </div>
    );
}

function Bar({ value, max, color = C_IN }: { value: number; max: number; color?: string }) {
    return <div className="h-2 bg-slate-100 rounded-full w-full min-w-[60px]"><div className="h-2 rounded-full" style={{ width: `${max ? Math.min(100, (value / max) * 100) : 0}%`, background: color }} /></div>;
}

const th = 'text-left py-2 px-2 text-[11px] uppercase tracking-wide text-slate-500 font-semibold whitespace-nowrap';
const thr = th.replace('text-left', 'text-right');
const td = 'py-1.5 px-2 whitespace-nowrap';
const tdr = `${td} text-right font-mono tabular-nums`;

export default function AdvancedReportsPage() {
    const { activeProject } = useProjectStore();
    const [tab, setTab] = useState<Tab>('pnl');
    const [from, setFrom] = useState(iso(new Date(new Date().getFullYear(), 0, 1)));
    const [to, setTo] = useState(iso(new Date()));
    const [data, setData] = useState<any>(null);
    const [loading, setLoading] = useState(false);
    const [accounts, setAccounts] = useState<{ id: number; name: string }[]>([]);
    const [accountId, setAccountId] = useState<string>('');
    const [lock, setLock] = useState<string | null>(null);
    const [lockInput, setLockInput] = useState('');

    const dated = TABS.find(t => t.id === tab)?.dated || tab === 'statement';
    const params = useCallback(() => ({
        ...(dated ? { from, to } : {}),
        ...(tab === 'statement' ? { account_id: accountId } : {}),
    }), [dated, from, to, tab, accountId]);

    const load = useCallback(async () => {
        if (tab === 'statement' && !accountId) { setData(null); return; }
        setLoading(true);
        try {
            const res = await api.get(`/accounting/reports/${tab}`, { params: params() });
            setData(res.data.data);
        } catch {
            toast.error('Rapor yüklenemedi.');
        } finally {
            setLoading(false);
        }
    }, [tab, params, accountId]);

    useEffect(() => { if (activeProject) load(); }, [activeProject, load]);

    useEffect(() => {
        if (!activeProject) return;
        api.get('/accounting/accounts').then(r => setAccounts(r.data.data || [])).catch(() => {});
        api.get('/accounting/period-lock').then(r => { setLock(r.data.data.locked_until); setLockInput(r.data.data.locked_until ?? ''); }).catch(() => {});
    }, [activeProject]);

    const download = async (format: 'csv' | 'pdf') => {
        try {
            const res = await api.get(`/accounting/reports/${tab}`, { params: { ...params(), format }, responseType: 'blob' });
            const url = URL.createObjectURL(res.data);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${tab}-${iso(new Date())}.${format}`;
            a.click();
            URL.revokeObjectURL(url);
        } catch { toast.error('İndirilemedi.'); }
    };

    const saveLock = async (value: string | null) => {
        try {
            const r = await api.put('/accounting/period-lock', { locked_until: value });
            setLock(r.data.data.locked_until);
            toast.success(value ? `${dateTR(value)} tarihine kadar dönem kilitlendi.` : 'Dönem kilidi kaldırıldı.');
        } catch (e: any) {
            toast.error(e?.response?.data?.message || 'Kaydedilemedi.');
        }
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;

    return (
        <div className="max-w-[1500px] mx-auto w-full px-3 sm:px-4 pt-6 pb-10 space-y-4">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-slate-900">Gelişmiş Raporlar</h1>
                    <p className="text-sm text-slate-500 mt-1">{activeProject.name} · tüm tutarlar TL · sunucuda hesaplanır</p>
                </div>
                <div className="flex flex-wrap items-center gap-2 text-xs bg-white border rounded-lg px-3 py-2">
                    {lock ? <Lock className="w-3.5 h-3.5 text-amber-600" /> : <Unlock className="w-3.5 h-3.5 text-slate-400" />}
                    <span className="text-slate-600">Dönem kilidi:</span>
                    <input type="date" value={lockInput} max={iso(new Date())} onChange={e => setLockInput(e.target.value)} className="border rounded px-1.5 py-0.5" />
                    <button onClick={() => saveLock(lockInput || null)} className="px-2 py-0.5 rounded bg-slate-900 text-white">Kaydet</button>
                    {lock && <button onClick={() => { setLockInput(''); saveLock(null); }} className="px-2 py-0.5 rounded border">Kaldır</button>}
                    <span className="text-slate-400 hidden md:inline">{lock ? `${dateTR(lock)} ve öncesi değiştirilemez` : 'kilit yok'}</span>
                </div>
            </div>

            <div className="flex flex-wrap items-center gap-1.5">
                {TABS.map(t => (
                    <button key={t.id} onClick={() => { setTab(t.id); setData(null); }}
                        className={`text-xs px-3 py-1.5 rounded-md border ${tab === t.id ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'}`}>
                        {t.label}
                    </button>
                ))}
                <div className="sm:ml-auto flex flex-wrap items-center gap-2 w-full sm:w-auto">
                    {tab === 'statement' && (
                        <select value={accountId} onChange={e => setAccountId(e.target.value)} className="text-xs border rounded px-2 py-1.5 bg-white w-full sm:w-56">
                            <option value="">Cari seçin…</option>
                            {accounts.map(a => <option key={a.id} value={a.id}>{a.name}</option>)}
                        </select>
                    )}
                    {dated && (
                        <div className="flex flex-wrap items-center gap-1 text-xs bg-white border rounded px-2 py-1">
                            <input type="date" value={from} max={to} onChange={e => setFrom(e.target.value)} className="outline-none" />
                            <span className="text-slate-400">–</span>
                            <input type="date" value={to} min={from} onChange={e => setTo(e.target.value)} className="outline-none" />
                        </div>
                    )}
                    <button onClick={() => download('csv')} disabled={!data} className="text-xs px-2.5 py-1.5 rounded border bg-white flex items-center gap-1 disabled:opacity-50">
                        <Download className="w-3.5 h-3.5" /> Excel (CSV)
                    </button>
                    {tab === 'statement' && (
                        <button onClick={() => download('pdf')} disabled={!data} className="text-xs px-2.5 py-1.5 rounded border bg-white flex items-center gap-1 disabled:opacity-50">
                            <FileText className="w-3.5 h-3.5" /> PDF
                        </button>
                    )}
                </div>
            </div>

            {loading && !data ? (
                <div className="flex justify-center py-20"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>
            ) : !data ? (
                <div className="bg-white rounded-xl border p-10 text-center text-slate-500 text-sm">{tab === 'statement' ? 'Ekstresini görmek istediğiniz cariyi seçin.' : 'Veri yok.'}</div>
            ) : (
                <div className={`space-y-4 ${loading ? 'opacity-60' : ''}`}>
                    {tab === 'pnl' && <Pnl d={data} />}
                    {tab === 'cashflow' && <Cashflow d={data} />}
                    {(tab === 'receivables' || tab === 'payables') && <Aging d={data} />}
                    {tab === 'budget' && <Budget d={data} />}
                    {tab === 'unit-sales' && <UnitSales d={data} />}
                    {tab === 'vat' && <Vat d={data} />}
                    {tab === 'statement' && <Statement d={data} />}
                </div>
            )}
        </div>
    );
}

function Pnl({ d }: { d: any }) {
    const t = d.totals;
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
                <Stat label="Satışlar (KDV hariç)" value={tl(t.revenue)} />
                <Stat label="Alışlar / giderler (KDV hariç)" value={tl(t.cost)} />
                <Stat label="Brüt kâr" value={tl(t.profit)} tone={t.profit >= 0 ? 'text-emerald-700' : 'text-red-600'} sub={t.margin !== null ? `Marj ${pct(t.margin)}` : undefined} />
                <Stat label="Kasaya giren" value={tl(t.cash_in)} />
                <Stat label="Kasadan çıkan" value={tl(t.cash_out)} />
                <Stat label="Net nakit" value={tl(t.cash_net)} tone={t.cash_net >= 0 ? 'text-emerald-700' : 'text-red-600'} />
            </div>
            <Card title="Aylık gelir ve gider" sub="Fatura bazlı (KDV hariç)">
                <PairBars rows={d.months} a="revenue" b="cost" la="Satış" lb="Alış / gider" />
            </Card>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <Card title="Gider kalemleri" sub="Fatura bazlı ve ödenen (kasa)">
                    <table className="w-full text-sm">
                        <thead><tr className="border-b"><th className={th}>Kategori / iş kalemi</th><th className={thr}>Faturalanan</th><th className={thr}>Ödenen</th></tr></thead>
                        <tbody>{d.expense_categories.map((r: any) => (
                            <tr key={r.category} className="border-b last:border-0"><td className={td}>{r.category}</td><td className={tdr}>{tl(r.invoiced)}</td><td className={tdr}>{tl(r.paid)}</td></tr>
                        ))}</tbody>
                    </table>
                </Card>
                <Card title="Aylık tablo">
                    <table className="w-full text-sm">
                        <thead><tr className="border-b"><th className={th}>Ay</th><th className={thr}>Satış</th><th className={thr}>Alış</th><th className={thr}>Brüt kâr</th><th className={thr}>Net nakit</th></tr></thead>
                        <tbody>{d.months.map((r: any) => (
                            <tr key={r.month} className="border-b last:border-0"><td className={td}>{monthLabel(r.month)}</td><td className={tdr}>{tl(r.revenue)}</td><td className={tdr}>{tl(r.cost)}</td>
                                <td className={`${tdr} ${r.profit < 0 ? 'text-red-600' : ''}`}>{tl(r.profit)}</td><td className={`${tdr} ${r.cash_net < 0 ? 'text-red-600' : ''}`}>{tl(r.cash_net)}</td></tr>
                        ))}</tbody>
                    </table>
                </Card>
            </div>
        </>
    );
}

function Cashflow({ d }: { d: any }) {
    const low = d.lowest;
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-5 gap-3">
                <Stat label="Bugünkü kasa + banka" value={tl(d.opening_balance)} />
                <Stat label="Gecikmiş tahsilat" value={tl(d.overdue.in)} tone="text-amber-700" sub="vadesi geçmiş, bu aya eklendi" />
                <Stat label="Gecikmiş ödeme" value={tl(d.overdue.out)} tone="text-red-600" sub="vadesi geçmiş, bu aya eklendi" />
                <Stat label="12 ay sonu tahmini" value={tl(d.closing_balance)} tone={d.closing_balance >= 0 ? 'text-emerald-700' : 'text-red-600'} />
                <Stat label="En düşük ay" value={low ? tl(low.balance) : '—'} tone={low && low.balance < 0 ? 'text-red-600' : 'text-slate-900'} sub={low ? monthLabel(low.month) : undefined} />
            </div>
            {low && low.balance < 0 && (
                <div className="flex items-center gap-2 text-sm bg-red-50 border border-red-200 text-red-800 rounded-lg px-4 py-2">
                    <AlertTriangle className="w-4 h-4" /> {monthLabel(low.month)} sonunda kasa {tl(low.balance)} açık verebilir. Tahsilatları hızlandırın veya ödemeleri öteleyin.
                </div>
            )}
            <div className="grid grid-cols-1 xl:grid-cols-2 gap-4">
                <Card title="Beklenen giriş ve çıkış" sub="Taksit, çek, açık fatura ve onaylı hakedişlerden">
                    <PairBars rows={d.months} a="in" b="out" la="Giriş" lb="Çıkış" />
                </Card>
                <Card title="Tahmini kasa bakiyesi" sub="Ay sonu, bugünkü bakiyeden başlayarak">
                    <BalanceLine rows={d.months} />
                </Card>
            </div>
            <Card title="Aylık ayrıntı" sub={`Tarihi belirsiz kalan planlı maliyet (bütçe − gerçekleşen): ${tl(d.unscheduled_costs)} — bu tutar tahmine dahil değil`}>
                <table className="w-full text-sm">
                    <thead><tr className="border-b">
                        <th className={th}>Ay</th><th className={thr}>Taksit tahsilatı</th><th className={thr}>Çek tahsili</th><th className={thr}>Fatura tahsilatı</th>
                        <th className={thr}>Taksit ödemesi</th><th className={thr}>Çek ödemesi</th><th className={thr}>Fatura ödemesi</th><th className={thr}>Hakediş</th>
                        <th className={thr}>Net</th><th className={thr}>Bakiye</th>
                    </tr></thead>
                    <tbody>{d.months.map((r: any) => (
                        <tr key={r.month} className="border-b last:border-0">
                            <td className={td}>{monthLabel(r.month)}</td>
                            {['installments_in', 'checks_in', 'invoices_in', 'installments_out', 'checks_out', 'invoices_out', 'progress_out'].map(k => <td key={k} className={tdr}>{r.details[k] ? tl(r.details[k]) : '—'}</td>)}
                            <td className={`${tdr} ${r.net < 0 ? 'text-red-600' : ''}`}>{tl(r.net)}</td>
                            <td className={`${tdr} font-semibold ${r.balance < 0 ? 'text-red-600' : ''}`}>{tl(r.balance)}</td>
                        </tr>
                    ))}</tbody>
                </table>
            </Card>
        </>
    );
}

const BUCKETS: [string, string][] = [['not_due', 'Vadesi gelmemiş'], ['d1_30', '1–30 gün'], ['d31_60', '31–60 gün'], ['d61_90', '61–90 gün'], ['d90p', '90+ gün']];

function Aging({ d }: { d: any }) {
    const recv = d.side === 'receivable';
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-6 gap-3">
                <Stat label={recv ? 'Toplam alacak' : 'Toplam borç'} value={tl(d.totals.total)} />
                {BUCKETS.map(([k, l]) => <Stat key={k} label={l} value={tl(d.totals[k])} tone={k === 'not_due' ? 'text-slate-900' : k === 'd90p' ? 'text-red-600' : 'text-amber-700'} />)}
            </div>
            <Card title={recv ? 'Cari bazında alacaklar' : 'Cari bazında borçlar'} sub="Açık faturalar ve bekleyen sözleşme taksitleri; gecikme gününe göre">
                <table className="w-full text-sm">
                    <thead><tr className="border-b"><th className={th}>Cari</th>{BUCKETS.map(([k, l]) => <th key={k} className={thr}>{l}</th>)}<th className={thr}>Toplam</th><th className={th} /></tr></thead>
                    <tbody>{d.counterparties.map((r: any) => (
                        <tr key={r.counterparty} className="border-b last:border-0">
                            <td className={td}>{r.counterparty} <span className="text-[11px] text-slate-400">({r.count})</span></td>
                            {BUCKETS.map(([k]) => <td key={k} className={`${tdr} ${k !== 'not_due' && r[k] > 0 ? (k === 'd90p' ? 'text-red-600' : 'text-amber-700') : ''}`}>{r[k] ? tl(r[k]) : '—'}</td>)}
                            <td className={`${tdr} font-semibold`}>{tl(r.total)}</td>
                            <td className="px-2 w-40"><Bar value={r.total} max={d.counterparties[0]?.total || 1} color={recv ? C_IN : C_OUT} /></td>
                        </tr>
                    ))}</tbody>
                </table>
            </Card>
            <Card title="En çok geciken kayıtlar">
                <table className="w-full text-sm">
                    <thead><tr className="border-b"><th className={th}>Cari</th><th className={th}>Belge</th><th className={th}>Vade</th><th className={thr}>Gecikme</th><th className={thr}>Tutar</th></tr></thead>
                    <tbody>{d.items.slice(0, 25).map((r: any) => (
                        <tr key={`${r.kind}-${r.id}`} className="border-b last:border-0">
                            <td className={td}>{r.counterparty}</td><td className={`${td} max-w-[320px] truncate`}>{r.ref}</td><td className={td}>{dateTR(r.due_date)}</td>
                            <td className={`${tdr} ${r.days_overdue > 0 ? 'text-red-600' : 'text-slate-400'}`}>{r.days_overdue > 0 ? `${r.days_overdue} gün` : '—'}</td><td className={tdr}>{tl(r.amount)}</td>
                        </tr>
                    ))}</tbody>
                </table>
            </Card>
        </>
    );
}

function Budget({ d }: { d: any }) {
    const t = d.totals;
    const used = t.planned > 0 ? t.realized / t.planned : 0;
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
                <Stat label="Bütçe" value={tl(t.planned)} />
                <Stat label="Taahhüt (sözleşme)" value={tl(t.committed)} />
                <Stat label="Gerçekleşen" value={tl(t.realized)} sub={`Bütçenin ${pct(used)}'i`} />
                <Stat label="Ödenen" value={tl(t.paid)} />
                <Stat label="Kalan bütçe" value={tl(t.remaining)} tone={t.remaining < 0 ? 'text-red-600' : 'text-emerald-700'} />
                <Stat label="m² maliyeti (bütçe / gerçek)" value={d.per_m2 ? `${tl(d.per_m2.planned)} / ${tl(d.per_m2.realized)}` : '—'}
                    sub={d.area_m2 ? `${new Intl.NumberFormat('tr-TR').format(d.area_m2)} m² · ${d.unit_count} bağımsız bölüm` : 'Maliyet ayarlarında toplam m² girin'} />
            </div>
            {d.unlinked_expense > 0 && (
                <p className="text-xs text-slate-500">Bir iş kalemine bağlanmamış kasa gideri: <b>{tl(d.unlinked_expense)}</b>. Kasa hareketi ve alış faturası girerken iş kalemi seçerseniz bu tabloya yansır.</p>
            )}
            {d.categories.map((c: any) => (
                <Card key={c.category} title={c.category} sub={`Bütçe ${tl(c.planned)} · gerçekleşen ${tl(c.realized)} · kalan ${tl(c.remaining)}`}>
                    <table className="w-full text-sm">
                        <thead><tr className="border-b"><th className={th}>İş kalemi</th><th className={thr}>Bütçe</th><th className={thr}>Taahhüt</th><th className={thr}>Gerçekleşen</th><th className={th} /><th className={thr}>Ödenen</th><th className={thr}>Kalan</th><th className={thr}>Sapma</th></tr></thead>
                        <tbody>{c.items.map((r: any) => (
                            <tr key={r.id} className="border-b last:border-0">
                                <td className={td}>{r.name}</td><td className={tdr}>{tl(r.planned)}</td><td className={tdr}>{tl(r.committed)}</td><td className={tdr}>{tl(r.realized)}</td>
                                <td className="px-2 w-32"><Bar value={r.realized} max={Math.max(r.planned, r.realized)} color={r.realized > r.planned ? C_OUT : C_IN} /></td>
                                <td className={tdr}>{tl(r.paid)}</td>
                                <td className={`${tdr} ${r.remaining < 0 ? 'text-red-600' : ''}`}>{tl(r.remaining)}</td>
                                <td className={`${tdr} ${r.variance_rate > 0 ? 'text-red-600' : 'text-slate-500'}`}>{r.variance_rate === null ? '—' : `${r.variance_rate > 0 ? '+' : ''}${(r.variance_rate * 100).toFixed(1)}%`}</td>
                            </tr>
                        ))}</tbody>
                    </table>
                </Card>
            ))}
        </>
    );
}

const UNIT_STATUS: Record<string, string> = { available: 'Müsait', reserved: 'Rezerve', sold: 'Satıldı', not_for_sale: 'Satışa kapalı' };

function UnitSales({ d }: { d: any }) {
    const t = d.totals;
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
                <Stat label="Satılan / rezerve / müsait" value={`${t.sold} / ${t.reserved} / ${t.available}`} sub={`${t.units} bağımsız bölüm`} />
                <Stat label="Satış bedeli (sözleşme)" value={tl(t.sale_price)} />
                <Stat label="Tahsil edilen" value={tl(t.paid)} tone="text-emerald-700" />
                <Stat label="Kalan alacak" value={tl(t.remaining)} />
                <Stat label="Gecikmiş" value={tl(t.overdue)} tone={t.overdue > 0 ? 'text-red-600' : 'text-slate-900'} />
                <Stat label="Satılmamış stok (liste)" value={tl(t.stock_list_value)} />
            </div>
            {t.sold_without_contract > 0 && (
                <p className="text-xs text-amber-700">{t.sold_without_contract} satılan/rezerve dairenin satış sözleşmesi yok. Tahsilat takibi için Sözleşmeler ekranından daireye bağlı satış sözleşmesi oluşturun.</p>
            )}
            <Card title="Daire bazında satış ve tahsilat">
                <table className="w-full text-sm">
                    <thead><tr className="border-b">
                        <th className={th}>Blok / No</th><th className={th}>Tip</th><th className={th}>Durum</th><th className={th}>Sahibi / sözleşme</th>
                        <th className={thr}>Satış bedeli</th><th className={thr}>Tahsil</th><th className={th} /><th className={thr}>Kalan</th><th className={thr}>Gecikmiş</th><th className={th}>Sonraki vade</th>
                    </tr></thead>
                    <tbody>{d.units.map((r: any) => (
                        <tr key={r.unit_id} className="border-b last:border-0">
                            <td className={td}>{r.block ? `${r.block} / ` : ''}{r.unit_no}</td><td className={td}>{r.unit_type}</td><td className={td}>{UNIT_STATUS[r.status] ?? r.status}</td>
                            <td className={`${td} max-w-[220px] truncate`}>{r.owner || r.contract_title || '—'}</td>
                            <td className={tdr}>{r.sale_price ? tl(r.sale_price) : '—'}</td><td className={tdr}>{r.paid ? tl(r.paid) : '—'}</td>
                            <td className="px-2 w-24">{r.sale_price > 0 && <Bar value={r.paid} max={r.sale_price} />}</td>
                            <td className={tdr}>{r.remaining ? tl(r.remaining) : '—'}</td>
                            <td className={`${tdr} ${r.overdue > 0 ? 'text-red-600 font-semibold' : ''}`}>{r.overdue ? tl(r.overdue) : '—'}</td>
                            <td className={td}>{r.next_due_date ? `${dateTR(r.next_due_date)} · ${tl(r.next_due_amount)}` : '—'}</td>
                        </tr>
                    ))}</tbody>
                </table>
            </Card>
        </>
    );
}

function Vat({ d }: { d: any }) {
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <Stat label="Hesaplanan KDV (satış)" value={tl(d.totals.output_vat)} />
                <Stat label="İndirilecek KDV (alış)" value={tl(d.totals.input_vat)} />
                <Stat label={d.totals.payable >= 0 ? 'Ödenecek KDV' : 'Devreden KDV'} value={tl(Math.abs(d.totals.payable))} tone={d.totals.payable >= 0 ? 'text-red-600' : 'text-emerald-700'} />
            </div>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <Card title="Aylık KDV">
                    <table className="w-full text-sm">
                        <thead><tr className="border-b"><th className={th}>Ay</th><th className={thr}>Hesaplanan</th><th className={thr}>İndirilecek</th><th className={thr}>Fark</th></tr></thead>
                        <tbody>{d.months.map((r: any) => (
                            <tr key={r.month} className="border-b last:border-0"><td className={td}>{monthLabel(r.month)}</td><td className={tdr}>{tl(r.output_vat, 2)}</td><td className={tdr}>{tl(r.input_vat, 2)}</td><td className={`${tdr} ${r.payable < 0 ? 'text-emerald-700' : ''}`}>{tl(r.payable, 2)}</td></tr>
                        ))}</tbody>
                    </table>
                </Card>
                <Card title="Oran bazında">
                    <table className="w-full text-sm">
                        <thead><tr className="border-b"><th className={th}>Oran</th><th className={thr}>Satış matrahı</th><th className={thr}>Satış KDV</th><th className={thr}>Alış matrahı</th><th className={thr}>Alış KDV</th></tr></thead>
                        <tbody>{d.by_rate.map((r: any) => (
                            <tr key={r.rate} className="border-b last:border-0"><td className={td}>%{r.rate}</td><td className={tdr}>{tl(r.sales_base, 2)}</td><td className={tdr}>{tl(r.sales_vat, 2)}</td><td className={tdr}>{tl(r.purchase_base, 2)}</td><td className={tdr}>{tl(r.purchase_vat, 2)}</td></tr>
                        ))}</tbody>
                    </table>
                </Card>
            </div>
        </>
    );
}

function Statement({ d }: { d: any }) {
    const bal = d.closing_balance;
    return (
        <>
            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-3">
                <Stat label="Devreden" value={tl(d.opening_balance, 2)} />
                <Stat label="Borç toplamı" value={tl(d.totals.debit, 2)} />
                <Stat label="Alacak toplamı" value={tl(d.totals.credit, 2)} />
                <Stat label="Bakiye" value={tl(Math.abs(bal), 2)} tone={bal > 0 ? 'text-emerald-700' : bal < 0 ? 'text-red-600' : 'text-slate-900'}
                    sub={bal > 0 ? 'Cari bize borçlu' : bal < 0 ? 'Biz cariye borçluyuz' : 'Kapalı'} />
            </div>
            <Card title={`Ekstre · ${d.account.name}`}>
                <table className="w-full text-sm">
                    <thead><tr className="border-b"><th className={th}>Tarih</th><th className={th}>Belge</th><th className={th}>Açıklama</th><th className={thr}>Borç</th><th className={thr}>Alacak</th><th className={thr}>Bakiye</th></tr></thead>
                    <tbody>{d.rows.map((r: any, i: number) => (
                        <tr key={i} className="border-b last:border-0">
                            <td className={td}>{dateTR(r.date)}</td><td className={td}>{r.ref}</td><td className={`${td} max-w-[360px] truncate`}>{r.description}</td>
                            <td className={tdr}>{r.debit ? tl(r.debit, 2) : ''}</td><td className={tdr}>{r.credit ? tl(r.credit, 2) : ''}</td><td className={`${tdr} font-semibold`}>{tl(r.balance, 2)}</td>
                        </tr>
                    ))}</tbody>
                </table>
            </Card>
        </>
    );
}
