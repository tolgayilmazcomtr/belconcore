'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import { VOUCHER_METHODS, dateTR, tl } from '@/lib/accounting';
import { Plus, Search, Loader2, ChevronLeft, ChevronRight } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

export default function VouchersPage() {
    const router = useRouter();
    const { activeProject } = useProjectStore();
    const [direction, setDirection] = useState('');
    const [search, setSearch] = useState('');
    const [q, setQ] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [page, setPage] = useState(1);
    const [res, setRes] = useState<any>(null);

    useEffect(() => { const t = setTimeout(() => { setQ(search); setPage(1); }, 300); return () => clearTimeout(t); }, [search]);
    useEffect(() => {
        if (!activeProject) return;
        let alive = true;
        api.get('/accounting/vouchers', { params: { direction: direction || undefined, search: q || undefined, date_from: from || undefined, date_to: to || undefined, page } })
            .then(r => { if (alive) setRes(r.data); }).catch(() => {});
        return () => { alive = false; };
    }, [activeProject, direction, q, from, to, page]);

    return (
        <div className="max-w-[1400px] mx-auto w-full px-4 pt-6 pb-10 space-y-3 overflow-y-auto">
            <div className="flex flex-wrap items-center gap-2">
                <h1 className="text-2xl font-bold tracking-tight text-slate-900 mr-auto">Tahsilat ve ödeme fişleri</h1>
                <Link href="/accounting/vouchers/new?direction=receipt" className="px-3 py-2 text-sm rounded-md bg-emerald-600 text-white flex items-center gap-1.5"><Plus className="w-4 h-4" /> Tahsilat</Link>
                <Link href="/accounting/vouchers/new?direction=payment" className="px-3 py-2 text-sm rounded-md bg-red-600 text-white flex items-center gap-1.5"><Plus className="w-4 h-4" /> Ödeme</Link>
            </div>
            {res?.summary && (
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">Tahsilatlar</p><p className="text-lg font-bold font-mono text-emerald-700">{tl(res.summary.receipts)}</p></div>
                    <div className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">Ödemeler</p><p className="text-lg font-bold font-mono text-red-600">{tl(res.summary.payments)}</p></div>
                    <div className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">Net</p><p className="text-lg font-bold font-mono">{tl(res.summary.receipts - res.summary.payments)}</p></div>
                </div>
            )}
            <div className="flex flex-wrap items-center gap-2 bg-white rounded-xl border px-3 py-2">
                <div className="flex rounded-md border p-0.5 text-xs">
                    {[['', 'Tümü'], ['receipt', 'Tahsilat'], ['payment', 'Ödeme']].map(([k, l]) => <button key={k} onClick={() => { setDirection(k); setPage(1); }} className={`px-2.5 py-1 rounded ${direction === k ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>{l}</button>)}
                </div>
                <div className="relative w-full sm:w-auto"><Search className="w-4 h-4 absolute left-2 top-1/2 -translate-y-1/2 text-slate-400" /><input value={search} onChange={e => setSearch(e.target.value)} placeholder="Fiş no, cari, açıklama…" className="h-8 pl-7 pr-2 text-sm border rounded-md w-full sm:w-60" /></div>
                <input type="date" value={from} onChange={e => { setFrom(e.target.value); setPage(1); }} className="h-8 px-2 text-sm border rounded-md" />
                <span className="text-slate-400">–</span>
                <input type="date" value={to} onChange={e => { setTo(e.target.value); setPage(1); }} className="h-8 px-2 text-sm border rounded-md" />
            </div>
            <div className="bg-white rounded-xl border overflow-x-auto">
                {!res ? <div className="p-10 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div> : res.data.length === 0 ? <p className="p-10 text-center text-sm text-slate-500">Fiş yok.</p> : (
                    <table className="w-full min-w-[720px] text-sm">
                        <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Tarih</th><th className="text-left">Fiş no</th><th className="text-left">Cari</th><th className="text-left">Şekil</th><th className="text-left">Açıklama</th><th className="text-right pr-4">Tutar</th></tr></thead>
                        <tbody>{res.data.map((v: any) => (
                            <tr key={v.id} onClick={() => router.push(`/accounting/vouchers/${v.id}`)} className="border-t hover:bg-slate-50 cursor-pointer">
                                <td className="py-2 pl-4">{dateTR(v.date)}</td>
                                <td className="font-mono text-xs">{v.no}</td>
                                <td>{v.account?.name}</td>
                                <td className="text-xs text-slate-600">{Array.from(new Set(v.lines.map((l: any) => VOUCHER_METHODS[l.method]))).join(' + ')}</td>
                                <td className="max-w-[260px] truncate text-slate-600">{v.description}</td>
                                <td className={`text-right font-mono pr-4 ${v.direction === 'receipt' ? 'text-emerald-700' : 'text-red-600'}`}>{v.direction === 'receipt' ? '+' : '−'}{tl(v.total)}</td>
                            </tr>
                        ))}</tbody>
                    </table>
                )}
                {res && res.last_page > 1 && (
                    <div className="flex items-center justify-between px-4 py-2 border-t text-xs text-slate-600">
                        <span>Sayfa {res.current_page} / {res.last_page}</span>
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
