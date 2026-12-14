'use client';

import React, { useCallback, useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import { statusDef, fmtDateTime } from '@/lib/crm';
import {
    Loader2, ArrowUpRight, ArrowDownRight, Minus, PhoneMissed, Flame, CalendarClock, AlertTriangle,
    Users, PhoneCall, MessageSquare, CalendarCheck, FileText, Trophy, XCircle, Timer, Inbox, Activity as ActivityIcon,
} from 'lucide-react';

// ── Grafik renkleri (dataviz referans paleti, açık tema) ──
const C_SERIES_1 = '#2a78d6'; // mavi — gelen lead
const C_SERIES_2 = '#eb6834'; // turuncu — görüşülen kişi

interface Kpis {
    leads_in: number; high_intent_in: number; contacted_leads: number; reached_leads: number; contact_actions: number;
    appointments: number; proposals: number; won: number; lost: number; worked_rate: number | null;
    median_response_min: number | null; response_sample: number;
}
interface BreakRow { key: string; leads: number; worked: number; appointment_plus: number; won: number; lost: number; high_intent: number; appointment_rate: number }
interface Dash {
    range: { from: string; to: string; days: number; prev_from: string; prev_to: string };
    kpis: Kpis; previous: Kpis;
    snapshot: { total: number; open: number; uncontacted: number; high_intent_uncontacted: number; follow_up_overdue: number; follow_up_today: number; unassigned_open: number; by_status: Record<string, number> };
    series: { granularity: 'day' | 'week'; points: { date: string; leads: number; contacted: number; reached: number }[] };
    funnel: { status: string; count: number }[];
    breakdowns: Record<'platform' | 'campaign' | 'ad' | 'purpose', BreakRow[]>;
    outcomes: { outcome: string; label: string; count: number }[];
    lost_reasons: { reason: string; count: number }[];
    team: { user_id: number; name: string; actions: number; leads: number; reached: number; appointments: number }[];
    heatmap: number[][];
    recent: { id: number; lead_id: number; lead: string; type: string; outcome_label: string | null; notes: string | null; user: string | null; at: string }[];
}

// ── Tarih aralığı ön ayarları (Türkiye saati) ──
const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const addDays = (d: Date, n: number) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
type Preset = 'today' | 'yesterday' | '7d' | '30d' | 'month' | 'lastmonth' | 'all' | 'custom';
const PRESETS: { id: Preset; label: string }[] = [
    { id: 'today', label: 'Bugün' }, { id: 'yesterday', label: 'Dün' }, { id: '7d', label: 'Son 7 gün' },
    { id: '30d', label: 'Son 30 gün' }, { id: 'month', label: 'Bu ay' }, { id: 'lastmonth', label: 'Geçen ay' },
    { id: 'all', label: 'Tüm zamanlar' },
];
function presetRange(p: Preset): { from?: string; to?: string; range?: string } {
    const t = new Date();
    switch (p) {
        case 'today': return { from: iso(t), to: iso(t) };
        case 'yesterday': { const y = addDays(t, -1); return { from: iso(y), to: iso(y) }; }
        case '7d': return { from: iso(addDays(t, -6)), to: iso(t) };
        case '30d': return { from: iso(addDays(t, -29)), to: iso(t) };
        case 'month': return { from: iso(new Date(t.getFullYear(), t.getMonth(), 1)), to: iso(t) };
        case 'lastmonth': return { from: iso(new Date(t.getFullYear(), t.getMonth() - 1, 1)), to: iso(new Date(t.getFullYear(), t.getMonth(), 0)) };
        case 'all': return { range: 'all' };
        default: return {};
    }
}

const fmtN = (n: number | null | undefined) => (n ?? 0).toLocaleString('tr-TR');
const pct = (n: number | null | undefined) => (n === null || n === undefined ? '—' : `%${Math.round(n * 100)}`);
const fmtDay = (d: string) => new Date(d + 'T12:00:00').toLocaleDateString('tr-TR', { day: 'numeric', month: 'short' });
const fmtMinutes = (m: number | null) => {
    if (m === null) return '—';
    if (m < 60) return `${m} dk`;
    if (m < 60 * 24) return `${Math.floor(m / 60)} sa ${m % 60} dk`;
    return `${Math.floor(m / 1440)} gün ${Math.floor((m % 1440) / 60)} sa`;
};

function Delta({ cur, prev, inverse = false }: { cur: number; prev: number; inverse?: boolean }) {
    if (prev === 0 && cur === 0) return <span className="text-[11px] text-slate-400 flex items-center gap-0.5"><Minus className="w-3 h-3" /> değişim yok</span>;
    if (prev === 0) return <span className="text-[11px] text-slate-500">önceki: 0</span>;
    const d = (cur - prev) / prev;
    const up = d > 0;
    const good = inverse ? !up : up;
    return (
        <span className={`text-[11px] font-medium flex flex-wrap items-center gap-0.5 ${d === 0 ? 'text-slate-400' : good ? 'text-emerald-700' : 'text-red-600'}`}>
            {d === 0 ? <Minus className="w-3 h-3" /> : up ? <ArrowUpRight className="w-3 h-3" /> : <ArrowDownRight className="w-3 h-3" />}
            %{Math.abs(Math.round(d * 100))} <span className="text-slate-400 font-normal">(önceki {fmtN(prev)})</span>
        </span>
    );
}

function Kpi({ icon, label, value, sub, delta }: { icon: React.ReactNode; label: string; value: string; sub?: React.ReactNode; delta?: React.ReactNode }) {
    return (
        <div className="bg-white rounded-xl border border-slate-200 p-3 sm:p-4 shadow-sm min-w-0">
            <div className="flex items-center gap-2 text-xs font-medium text-slate-500">{icon}<span className="min-w-0">{label}</span></div>
            <div className="text-2xl font-bold text-slate-900 mt-1 font-mono tabular-nums">{value}</div>
            {sub && <div className="text-[11px] text-slate-500 mt-0.5">{sub}</div>}
            {delta && <div className="mt-1">{delta}</div>}
        </div>
    );
}

function Card({ title, sub, children, className = '' }: { title: string; sub?: string; children: React.ReactNode; className?: string }) {
    return (
        <section className={`bg-white rounded-xl border border-slate-200 shadow-sm min-w-0 ${className}`}>
            <div className="px-4 pt-4 pb-2">
                <h2 className="text-sm font-semibold text-slate-800">{title}</h2>
                {sub && <p className="text-[11px] text-slate-500 mt-0.5">{sub}</p>}
            </div>
            <div className="px-4 pb-4">{children}</div>
        </section>
    );
}

/** Zaman serisi: iki çizgi, tek eksen, sabit renkler, üzerine gelince ipucu */
function TrendChart({ points, granularity }: { points: Dash['series']['points']; granularity: 'day' | 'week' }) {
    const [hover, setHover] = useState<number | null>(null);
    const W = 800, H = 220, L = 34, R = 10, T = 10, B = 26;
    const max = Math.max(1, ...points.map(p => Math.max(p.leads, p.contacted)));
    const nice = Math.ceil(max / 5) * 5 || 5;
    const x = (i: number) => L + (points.length <= 1 ? (W - L - R) / 2 : (i * (W - L - R)) / (points.length - 1));
    const y = (v: number) => T + (H - T - B) * (1 - v / nice);
    const path = (k: 'leads' | 'contacted') => points.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(p[k]).toFixed(1)}`).join(' ');
    const ticks = [0, nice / 2, nice];
    const labelEvery = Math.max(1, Math.ceil(points.length / 8));
    const hp = hover !== null ? points[hover] : null;

    return (
        <div className="relative">
            <div className="flex gap-4 text-xs text-slate-600 mb-2">
                <span className="flex items-center gap-1.5"><span className="w-3 h-0.5 rounded" style={{ background: C_SERIES_1 }} /> Gelen lead</span>
                <span className="flex items-center gap-1.5"><span className="w-3 h-0.5 rounded" style={{ background: C_SERIES_2 }} /> Görüşülen kişi</span>
                <span className="text-slate-400">{granularity === 'week' ? 'haftalık' : 'günlük'}</span>
            </div>
            <svg viewBox={`0 0 ${W} ${H}`} className="w-full h-auto" role="img" aria-label="Gelen lead ve görüşülen kişi sayısı zaman içinde"
                onMouseLeave={() => setHover(null)}
                onMouseMove={e => {
                    const rect = (e.currentTarget as SVGSVGElement).getBoundingClientRect();
                    const px = ((e.clientX - rect.left) / rect.width) * W;
                    const i = Math.round(((px - L) / (W - L - R)) * (points.length - 1));
                    setHover(Math.max(0, Math.min(points.length - 1, i)));
                }}>
                {ticks.map(t => (
                    <g key={t}>
                        <line x1={L} x2={W - R} y1={y(t)} y2={y(t)} stroke="#e2e8f0" strokeWidth={1} />
                        <text x={L - 6} y={y(t) + 4} textAnchor="end" fontSize={10} fill="#64748b">{t}</text>
                    </g>
                ))}
                {points.map((p, i) => i % labelEvery === 0 && (
                    <text key={p.date} x={x(i)} y={H - 8} textAnchor="middle" fontSize={10} fill="#64748b">{fmtDay(p.date)}</text>
                ))}
                {hover !== null && <line x1={x(hover)} x2={x(hover)} y1={T} y2={H - B} stroke="#94a3b8" strokeWidth={1} strokeDasharray="3 3" />}
                <path d={path('leads')} fill="none" stroke={C_SERIES_1} strokeWidth={2} strokeLinejoin="round" />
                <path d={path('contacted')} fill="none" stroke={C_SERIES_2} strokeWidth={2} strokeLinejoin="round" />
                {hp && hover !== null && (
                    <>
                        <circle cx={x(hover)} cy={y(hp.leads)} r={4} fill={C_SERIES_1} stroke="#fff" strokeWidth={2} />
                        <circle cx={x(hover)} cy={y(hp.contacted)} r={4} fill={C_SERIES_2} stroke="#fff" strokeWidth={2} />
                    </>
                )}
            </svg>
            {hp && hover !== null && (
                <div className="absolute top-6 pointer-events-none bg-white border border-slate-200 shadow-md rounded-md px-2.5 py-1.5 text-xs"
                    style={{ left: `${Math.min(80, (x(hover) / W) * 100)}%` }}>
                    <div className="font-medium text-slate-800">{granularity === 'week' ? `${fmtDay(hp.date)} haftası` : fmtDay(hp.date)}</div>
                    <div className="text-slate-600">Gelen lead: <b className="text-slate-900">{hp.leads}</b></div>
                    <div className="text-slate-600">Görüşülen kişi: <b className="text-slate-900">{hp.contacted}</b></div>
                    <div className="text-slate-600">Ulaşılan: <b className="text-slate-900">{hp.reached}</b></div>
                </div>
            )}
        </div>
    );
}

/** Tek ölçülü yatay çubuklar */
function HBars({ rows, total, color = C_SERIES_1 }: { rows: { label: string; value: number; hint?: string }[]; total?: number; color?: string }) {
    const max = Math.max(1, ...rows.map(r => r.value));
    if (rows.length === 0) return <p className="text-xs text-slate-400 py-4 text-center">Bu dönemde veri yok.</p>;
    return (
        <div className="space-y-1.5">
            {rows.map(r => (
                <div key={r.label} className="group" title={r.hint}>
                    <div className="flex justify-between text-xs">
                        <span className="text-slate-700 truncate pr-2">{r.label}</span>
                        <span className="font-mono tabular-nums text-slate-800">{fmtN(r.value)}{total ? <span className="text-slate-400"> · {pct(r.value / total)}</span> : null}</span>
                    </div>
                    <div className="h-2 bg-slate-100 rounded-full mt-0.5">
                        <div className="h-2 rounded-full" style={{ width: `${(r.value / max) * 100}%`, background: color }} />
                    </div>
                </div>
            ))}
        </div>
    );
}

const DAYS = ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'];

function Heatmap({ grid }: { grid: number[][] }) {
    const max = Math.max(1, ...grid.flat());
    return (
        <div className="overflow-x-auto">
            <table className="text-[10px] text-slate-500 border-separate" style={{ borderSpacing: 2 }}>
                <thead>
                    <tr><th />{Array.from({ length: 24 }, (_, h) => <th key={h} className="font-normal w-5">{h % 3 === 0 ? h : ''}</th>)}</tr>
                </thead>
                <tbody>
                    {grid.map((row, d) => (
                        <tr key={d}>
                            <td className="pr-1 text-right">{DAYS[d]}</td>
                            {row.map((v, h) => (
                                <td key={h} title={`${DAYS[d]} ${String(h).padStart(2, '0')}:00 — ${v} lead`}
                                    className="w-5 h-4 rounded-sm"
                                    style={{ background: v === 0 ? '#f1f5f9' : `rgba(42,120,214,${0.15 + 0.85 * (v / max)})` }} />
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
            <p className="text-[10px] text-slate-400 mt-1">Koyu hücre = o gün ve saatte daha çok lead geldi (Türkiye saati).</p>
        </div>
    );
}

export default function CrmDashboardPage() {
    const { activeProject } = useProjectStore();
    const [preset, setPreset] = useState<Preset>('30d');
    const [custom, setCustom] = useState<{ from: string; to: string }>({ from: iso(addDays(new Date(), -6)), to: iso(new Date()) });
    const [data, setData] = useState<Dash | null>(null);
    const [loading, setLoading] = useState(false);
    const [breakTab, setBreakTab] = useState<'platform' | 'campaign' | 'ad' | 'purpose'>('platform');

    const params = useMemo(() => (preset === 'custom' ? custom : presetRange(preset)), [preset, custom]);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const res = await api.get('/crm/dashboard', { params });
            setData(res.data.data);
        } finally {
            setLoading(false);
        }
    }, [params]);

    useEffect(() => { if (activeProject) load(); }, [activeProject, load]);

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;

    const k = data?.kpis, p = data?.previous, s = data?.snapshot;
    const funnelTotal = data ? data.funnel.reduce((a, r) => a + r.count, 0) : 0;

    return (
        <div className="max-w-[1600px] mx-auto w-full min-w-0 px-3 sm:px-4 pt-6 pb-10 space-y-5">
            {/* Başlık + tarih aralığı */}
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-slate-900">CRM Özeti</h1>
                    <p className="text-sm text-slate-500 mt-1">
                        {data ? <>{fmtDay(data.range.from)} – {fmtDay(data.range.to)} ({data.range.days} gün) · önceki dönem {fmtDay(data.range.prev_from)} – {fmtDay(data.range.prev_to)}</> : 'Yükleniyor…'}
                        {loading && <Loader2 className="inline w-3.5 h-3.5 animate-spin ml-2" />}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    {PRESETS.map(pr => (
                        <button key={pr.id} onClick={() => setPreset(pr.id)}
                            className={`text-xs px-2.5 py-1.5 rounded-md border ${preset === pr.id ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'}`}>
                            {pr.label}
                        </button>
                    ))}
                    <div className={`flex items-center gap-1 text-xs px-2 py-1 rounded-md border ${preset === 'custom' ? 'border-slate-900' : 'border-slate-200'} bg-white`}>
                        <input type="date" value={custom.from} max={custom.to} onChange={e => { setCustom(c => ({ ...c, from: e.target.value })); setPreset('custom'); }} className="outline-none" />
                        <span className="text-slate-400">–</span>
                        <input type="date" value={custom.to} min={custom.from} onChange={e => { setCustom(c => ({ ...c, to: e.target.value })); setPreset('custom'); }} className="outline-none" />
                    </div>
                </div>
            </div>

            {!data ? (
                <div className="flex justify-center py-24"><Loader2 className="w-8 h-8 animate-spin text-slate-400" /></div>
            ) : (
                <>
                    {/* Şu an yapılacaklar */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        {[
                            { label: 'Aranmayı bekleyen yeni lead', v: s!.uncontacted, icon: <PhoneMissed className="w-4 h-4" />, tone: 'border-blue-200 bg-blue-50 text-blue-800' },
                            { label: 'High Intent, henüz aranmadı', v: s!.high_intent_uncontacted, icon: <Flame className="w-4 h-4" />, tone: 'border-orange-200 bg-orange-50 text-orange-800' },
                            { label: 'Gecikmiş takip', v: s!.follow_up_overdue, icon: <AlertTriangle className="w-4 h-4" />, tone: 'border-red-200 bg-red-50 text-red-800' },
                            { label: 'Bugün aranacak', v: s!.follow_up_today, icon: <CalendarClock className="w-4 h-4" />, tone: 'border-sky-200 bg-sky-50 text-sky-800' },
                        ].map(c => (
                            <Link key={c.label} href="/crm/today" className={`rounded-xl border px-4 py-3 flex items-center justify-between gap-3 hover:shadow-sm ${c.tone}`}>
                                <span className="flex items-center gap-2 text-sm font-medium min-w-0">{c.icon}{c.label}</span>
                                <span className="text-2xl font-bold font-mono">{fmtN(c.v)}</span>
                            </Link>
                        ))}
                    </div>

                    {/* Dönem KPI'ları */}
                    <div className="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-8 gap-3">
                        <Kpi icon={<Inbox className="w-3.5 h-3.5" />} label="Gelen lead" value={fmtN(k!.leads_in)} sub={`${fmtN(k!.high_intent_in)} High Intent`} delta={<Delta cur={k!.leads_in} prev={p!.leads_in} />} />
                        <Kpi icon={<Users className="w-3.5 h-3.5" />} label="Görüşülen kişi" value={fmtN(k!.contacted_leads)} sub="arama / WhatsApp / ziyaret yapılan" delta={<Delta cur={k!.contacted_leads} prev={p!.contacted_leads} />} />
                        <Kpi icon={<PhoneCall className="w-3.5 h-3.5" />} label="Ulaşılan kişi" value={fmtN(k!.reached_leads)} sub="cevap verip konuşulan" delta={<Delta cur={k!.reached_leads} prev={p!.reached_leads} />} />
                        <Kpi icon={<MessageSquare className="w-3.5 h-3.5" />} label="Toplam temas" value={fmtN(k!.contact_actions)} sub="arama + not kaydı" delta={<Delta cur={k!.contact_actions} prev={p!.contact_actions} />} />
                        <Kpi icon={<CalendarCheck className="w-3.5 h-3.5" />} label="Randevu" value={fmtN(k!.appointments)} delta={<Delta cur={k!.appointments} prev={p!.appointments} />} />
                        <Kpi icon={<FileText className="w-3.5 h-3.5" />} label="Teklif" value={fmtN(k!.proposals)} delta={<Delta cur={k!.proposals} prev={p!.proposals} />} />
                        <Kpi icon={<Trophy className="w-3.5 h-3.5" />} label="Satış" value={fmtN(k!.won)} delta={<Delta cur={k!.won} prev={p!.won} />} />
                        <Kpi icon={<XCircle className="w-3.5 h-3.5" />} label="Kayıp / geçersiz" value={fmtN(k!.lost)} delta={<Delta cur={k!.lost} prev={p!.lost} inverse />} />
                    </div>

                    <div className="grid grid-cols-1 xl:grid-cols-3 gap-4">
                        <Card title="Gelen lead ve görüşmeler" sub="Her gün kaç lead geldi, kaç kişiyle görüşüldü" className="xl:col-span-2">
                            <TrendChart points={data.series.points} granularity={data.series.granularity} />
                        </Card>
                        <div className="grid grid-cols-1 gap-4">
                            <Kpi icon={<ActivityIcon className="w-3.5 h-3.5" />} label="Dönemde gelenlerden işlem gören" value={pct(k!.worked_rate)}
                                sub="durumu 'Yeni'den ilerlemiş lead oranı" delta={k!.worked_rate !== null && p!.worked_rate !== null
                                    ? <span className="text-[11px] text-slate-500">önceki dönem {pct(p!.worked_rate)}</span> : undefined} />
                            <Kpi icon={<Timer className="w-3.5 h-3.5" />} label="İlk dönüş süresi (medyan)" value={fmtMinutes(k!.median_response_min)}
                                sub={k!.response_sample ? `CRM'den aranan ${k!.response_sample} lead üzerinden` : "CRM'den henüz arama kaydı yok"}
                                delta={p!.median_response_min !== null ? <span className="text-[11px] text-slate-500">önceki dönem {fmtMinutes(p!.median_response_min)}</span> : undefined} />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <Card title="Pipeline'daki yerleri" sub="Bu dönemde gelen lead'lerin bugünkü durumu">
                            <div className="space-y-1.5">
                                {data.funnel.map(f => {
                                    const d = statusDef(f.status);
                                    return (
                                        <div key={f.status}>
                                            <div className="flex justify-between text-xs">
                                                <span className="flex items-center gap-1.5 text-slate-700"><span className={`w-2 h-2 rounded-full ${d.dot}`} />{d.label}</span>
                                                <span className="font-mono tabular-nums">{fmtN(f.count)} <span className="text-slate-400">· {pct(funnelTotal ? f.count / funnelTotal : 0)}</span></span>
                                            </div>
                                            <div className="h-2 bg-slate-100 rounded-full mt-0.5">
                                                <div className="h-2 rounded-full" style={{ width: `${funnelTotal ? (f.count / funnelTotal) * 100 : 0}%`, background: C_SERIES_1 }} />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </Card>
                        <Card title="Görüşme sonuçları" sub="Bu dönemdeki temasların sonucu">
                            <HBars rows={data.outcomes.map(o => ({ label: o.label, value: o.count }))} total={data.outcomes.reduce((a, o) => a + o.count, 0)} />
                        </Card>
                        <Card title="Kayıp nedenleri" sub="Bu dönemde kaybedilen lead'ler">
                            <HBars rows={data.lost_reasons.map(r => ({ label: r.reason, value: r.count }))} total={data.lost_reasons.reduce((a, r) => a + r.count, 0)} />
                        </Card>
                    </div>

                    <Card title="Lead kaynakları" sub="Bu dönemde gelen lead'ler: nereden geldi, ne kadarı işlendi, ne kadarı randevuya döndü">
                        <div className="flex flex-wrap gap-1 mb-3">
                            {([['platform', 'Platform'], ['campaign', 'Kampanya'], ['ad', 'Reklam'], ['purpose', 'Amaç']] as const).map(([id, l]) => (
                                <button key={id} onClick={() => setBreakTab(id)}
                                    className={`text-xs px-2.5 py-1 rounded-md ${breakTab === id ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-600'}`}>{l}</button>
                            ))}
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[640px] text-sm">
                                <thead className="text-[11px] uppercase tracking-wide text-slate-500">
                                    <tr className="border-b">
                                        <th className="text-left py-2 pr-2 font-semibold">Kaynak</th>
                                        <th className="text-right py-2 px-2 font-semibold">Lead</th>
                                        <th className="text-left py-2 px-2 font-semibold w-1/4" />
                                        <th className="text-right py-2 px-2 font-semibold">İşlem gören</th>
                                        <th className="text-right py-2 px-2 font-semibold">Randevu+</th>
                                        <th className="text-right py-2 px-2 font-semibold">Satış</th>
                                        <th className="text-right py-2 px-2 font-semibold">Kayıp</th>
                                        <th className="text-right py-2 pl-2 font-semibold">High Intent</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {data.breakdowns[breakTab].length === 0 && (
                                        <tr><td colSpan={8} className="py-6 text-center text-xs text-slate-400">Bu dönemde lead yok.</td></tr>
                                    )}
                                    {data.breakdowns[breakTab].map(r => {
                                        const max = Math.max(1, ...data.breakdowns[breakTab].map(x => x.leads));
                                        return (
                                            <tr key={r.key} className="border-b last:border-0">
                                                <td className="py-2 pr-2 text-slate-800 max-w-[280px] truncate" title={r.key}>{r.key}</td>
                                                <td className="py-2 px-2 text-right font-mono tabular-nums">{fmtN(r.leads)}</td>
                                                <td className="py-2 px-2"><div className="h-2 bg-slate-100 rounded-full"><div className="h-2 rounded-full" style={{ width: `${(r.leads / max) * 100}%`, background: C_SERIES_1 }} /></div></td>
                                                <td className="py-2 px-2 text-right font-mono tabular-nums">{fmtN(r.worked)} <span className="text-slate-400">{pct(r.leads ? r.worked / r.leads : 0)}</span></td>
                                                <td className="py-2 px-2 text-right font-mono tabular-nums">{fmtN(r.appointment_plus)} <span className="text-slate-400">{pct(r.appointment_rate)}</span></td>
                                                <td className="py-2 px-2 text-right font-mono tabular-nums">{fmtN(r.won)}</td>
                                                <td className="py-2 px-2 text-right font-mono tabular-nums">{fmtN(r.lost)}</td>
                                                <td className="py-2 pl-2 text-right font-mono tabular-nums">{fmtN(r.high_intent)}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </Card>

                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <Card title="Ekip performansı" sub="Bu dönemde kim kaç temas kurdu">
                            {data.team.length === 0 ? <p className="text-xs text-slate-400 py-4 text-center">Bu dönemde temas kaydı yok.</p> : (
                                <div className="overflow-x-auto">
                                <table className="w-full min-w-[420px] text-sm">
                                    <thead className="text-[11px] uppercase tracking-wide text-slate-500">
                                        <tr className="border-b">
                                            <th className="text-left py-2 font-semibold">Kişi</th>
                                            <th className="text-right py-2 font-semibold">Temas</th>
                                            <th className="text-right py-2 font-semibold">Görüşülen</th>
                                            <th className="text-right py-2 font-semibold">Ulaşılan</th>
                                            <th className="text-right py-2 font-semibold">Randevu</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.team.map(t => (
                                            <tr key={t.user_id} className="border-b last:border-0">
                                                <td className="py-2 text-slate-800">{t.name}</td>
                                                <td className="py-2 text-right font-mono tabular-nums">{fmtN(t.actions)}</td>
                                                <td className="py-2 text-right font-mono tabular-nums">{fmtN(t.leads)}</td>
                                                <td className="py-2 text-right font-mono tabular-nums">{fmtN(t.reached)}</td>
                                                <td className="py-2 text-right font-mono tabular-nums">{fmtN(t.appointments)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                </div>
                            )}
                        </Card>
                        <Card title="Lead'ler ne zaman geliyor?" sub="Bu dönemde gelen lead'lerin gün ve saat dağılımı">
                            <Heatmap grid={data.heatmap} />
                        </Card>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <Card title="Son görüşmeler" sub="CRM'de kaydedilen en son temas ve notlar" className="lg:col-span-2">
                            {data.recent.length === 0 ? <p className="text-xs text-slate-400 py-4 text-center">Henüz kayıt yok.</p> : (
                                <ul className="divide-y">
                                    {data.recent.map(r => (
                                        <li key={r.id} className="py-2 flex items-start gap-3 text-sm">
                                            <span className="text-[11px] text-slate-400 w-20 sm:w-28 shrink-0 pt-0.5">{fmtDateTime(r.at)}</span>
                                            <div className="min-w-0">
                                                <Link href={`/crm?lead=${r.lead_id}`} className="font-medium text-slate-800 hover:text-primary">{r.lead}</Link>
                                                {r.outcome_label && <span className="ml-2 text-xs bg-slate-100 text-slate-600 px-1.5 py-0.5 rounded">{r.outcome_label}</span>}
                                                {r.notes && <p className="text-xs text-slate-600 truncate">{r.notes}</p>}
                                            </div>
                                            {r.user && <span className="ml-auto text-[11px] text-slate-400 shrink-0">{r.user}</span>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                        <Card title="Genel durum" sub="Projedeki tüm lead'ler, şu an">
                            <HBars rows={Object.entries(s!.by_status).filter(([, v]) => v > 0).map(([st, v]) => ({ label: statusDef(st).label, value: v }))} total={s!.total} />
                            <p className="text-[11px] text-slate-500 mt-3">Toplam {fmtN(s!.total)} lead · {fmtN(s!.open)} açık · {fmtN(s!.unassigned_open)} açık lead kimseye atanmamış</p>
                        </Card>
                    </div>
                </>
            )}
        </div>
    );
}
