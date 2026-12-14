'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import { INVOICE_STATUS, dateTR, money, tl } from '@/lib/accounting';
import { Plus, Search, Loader2, ChevronLeft, ChevronRight, Wallet, Undo2, Paperclip } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

const FILTERS: [string, string][] = [['all', 'Tümü'], ['open', 'Açık'], ['overdue', 'Vadesi geçmiş'], ['paid', 'Kapandı'], ['draft', 'Taslak'], ['cancelled', 'İptal']];

export function InvoiceList({ type, accountId, compact = false }: { type: 'sales' | 'purchase'; accountId?: number; compact?: boolean }) {
    const router = useRouter();
    const { activeProject } = useProjectStore();
    const [status, setStatus] = useState('all');
    const [search, setSearch] = useState('');
    const [q, setQ] = useState('');
    const [tag, setTag] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [page, setPage] = useState(1);
    const [res, setRes] = useState<any>(null);

    useEffect(() => { const t = setTimeout(() => { setQ(search); setPage(1); }, 300); return () => clearTimeout(t); }, [search]);

    useEffect(() => {
        if (!activeProject) return;
        let alive = true;
        api.get('/accounting/invoices', { params: { type, status, search: q || undefined, tag: tag || undefined, date_from: from || undefined, date_to: to || undefined, account_id: accountId, page, per_page: compact ? 20 : 50 } })
            .then(r => { if (alive) setRes(r.data); }).catch(() => {});
        return () => { alive = false; };
    }, [activeProject, type, status, q, tag, from, to, page, accountId, compact]);

    const today = new Date().toISOString().slice(0, 10);
    const rows: any[] = res?.data ?? [];
    const s = res?.summary;
    const isSales = type === 'sales';

    return (
        <div className="space-y-3">
            {!compact && (
                <div className="flex flex-wrap items-center gap-2">
                    <h1 className="text-2xl font-bold tracking-tight text-slate-900 mr-auto">{isSales ? 'Satış faturaları' : 'Alış faturaları'}</h1>
                    <Link href={`/accounting/invoices/new?type=${type}&kind=return`} className="px-3 py-2 text-sm border rounded-md bg-white flex items-center gap-1.5"><Undo2 className="w-4 h-4" /> İade faturası</Link>
                    <Link href={`/accounting/invoices/new?type=${type}`} className="px-3 py-2 text-sm rounded-md bg-slate-900 text-white flex items-center gap-1.5"><Plus className="w-4 h-4" /> Yeni {isSales ? 'satış' : 'alış'} faturası</Link>
                </div>
            )}

            {s && !compact && (
                <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                    {[['Fatura sayısı', String(s.count)], ['Toplam (KDV dahil)', tl(s.total)], [isSales ? 'Tahsil edilecek' : 'Ödenecek', tl(s.remaining)], ['Vadesi geçmiş', tl(s.overdue)]].map(([l, v], i) => (
                        <div key={l} className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">{l}</p><p className={`text-base sm:text-lg font-bold font-mono break-words ${i === 3 && s.overdue > 0 ? 'text-red-600' : ''}`}>{v}</p></div>
                    ))}
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2 bg-white rounded-xl border px-3 py-2">
                <div className="flex flex-wrap rounded-md border border-slate-200 p-0.5 text-xs">
                    {FILTERS.map(([k, l]) => <button key={k} onClick={() => { setStatus(k); setPage(1); }} className={`px-2.5 py-1 rounded ${status === k ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>{l}</button>)}
                </div>
                <div className="relative w-full sm:w-auto"><Search className="w-4 h-4 absolute left-2 top-1/2 -translate-y-1/2 text-slate-400" />
                    <input value={search} onChange={e => setSearch(e.target.value)} placeholder="No, cari, açıklama…" className="h-8 pl-7 pr-2 text-sm border rounded-md w-full sm:w-56" /></div>
                <input value={tag} onChange={e => { setTag(e.target.value.replace('#', '')); setPage(1); }} placeholder="#etiket" className="h-8 px-2 text-sm border rounded-md w-28" />
                <input type="date" value={from} onChange={e => { setFrom(e.target.value); setPage(1); }} className="h-8 px-2 text-sm border rounded-md" />
                <span className="text-slate-400">–</span>
                <input type="date" value={to} onChange={e => { setTo(e.target.value); setPage(1); }} className="h-8 px-2 text-sm border rounded-md" />
            </div>

            <div className="bg-white rounded-xl border overflow-x-auto">
                {!res ? <div className="p-10 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div> : rows.length === 0 ? (
                    <p className="p-10 text-center text-sm text-slate-500">Fatura bulunamadı.</p>
                ) : (
                    <table className="w-full min-w-[900px] text-sm">
                        <thead className="text-[11px] uppercase tracking-wide text-slate-500 bg-slate-50"><tr>
                            <th className="text-left py-2 pl-4">Tarih</th><th className="text-left">No</th>{!accountId && <th className="text-left">Cari</th>}<th className="text-left">Açıklama</th>
                            <th className="text-left">Vade</th><th className="text-right">Toplam</th><th className="text-right">Kalan</th><th className="text-left pl-3">Durum</th><th className="w-24" />
                        </tr></thead>
                        <tbody>{rows.map(i => {
                            const overdue = i.due_date && i.due_date.slice(0, 10) < today && Number(i.remaining) > 0 && !['paid', 'cancelled'].includes(i.status);
                            const st = INVOICE_STATUS[i.status] ?? { label: i.status, cls: '' };
                            return (
                                <tr key={i.id} onClick={() => router.push(`/accounting/invoices/${i.id}`)} className="border-t hover:bg-slate-50 cursor-pointer">
                                    <td className="py-2 pl-4 whitespace-nowrap">{dateTR(i.date)}</td>
                                    <td className="whitespace-nowrap">{i.invoice_no || `#${i.id}`}{i.kind === 'return' && <span className="ml-1 text-[10px] px-1 rounded bg-violet-50 text-violet-700">İade</span>}{i.attachment_path && <Paperclip className="inline w-3 h-3 ml-1 text-slate-400" />}</td>
                                    {!accountId && <td className="max-w-[200px] truncate">{i.account?.name ?? '—'}</td>}
                                    <td className="max-w-[260px] truncate text-slate-600">{i.description || ''}{(i.tags ?? []).map((t: string) => <span key={t} className="ml-1 text-[10px] text-slate-400">#{t}</span>)}</td>
                                    <td className={`whitespace-nowrap ${overdue ? 'text-red-600 font-medium' : ''}`}>{dateTR(i.due_date)}</td>
                                    <td className="text-right font-mono whitespace-nowrap">{money(i.total, i.currency || 'TRY')}</td>
                                    <td className="text-right font-mono whitespace-nowrap">{Number(i.remaining) > 0 && i.status !== 'cancelled' ? money(i.remaining, i.currency || 'TRY') : '—'}</td>
                                    <td className="pl-3"><span className={`text-xs px-2 py-0.5 rounded ${overdue ? 'bg-red-50 text-red-700' : st.cls}`}>{overdue ? 'Gecikmiş' : st.label}</span></td>
                                    <td className="pr-3 text-right" onClick={e => e.stopPropagation()}>
                                        {Number(i.remaining) > 0 && !['cancelled', 'draft'].includes(i.status) && i.kind !== 'return' && (
                                            <Link href={`/accounting/vouchers/new?direction=${isSales ? 'receipt' : 'payment'}&account_id=${i.account_id}&invoice_id=${i.id}`}
                                                className="text-xs px-2 py-1 rounded border inline-flex items-center gap-1 text-emerald-700 hover:bg-emerald-50"><Wallet className="w-3 h-3" />{isSales ? 'Tahsil et' : 'Öde'}</Link>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}</tbody>
                    </table>
                )}
                {res && res.last_page > 1 && (
                    <div className="sticky left-0 flex items-center justify-between gap-2 px-4 py-2 border-t text-xs text-slate-600">
                        <span>Sayfa {res.current_page} / {res.last_page} · {res.total} fatura</span>
                        <div className="flex gap-1">
                            <button disabled={page <= 1} onClick={() => setPage(p => p - 1)} className="p-1 border rounded disabled:opacity-40"><ChevronLeft className="w-4 h-4" /></button>
                            <button disabled={page >= res.last_page} onClick={() => setPage(p => p + 1)} className="p-1 border rounded disabled:opacity-40"><ChevronRight className="w-4 h-4" /></button>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
