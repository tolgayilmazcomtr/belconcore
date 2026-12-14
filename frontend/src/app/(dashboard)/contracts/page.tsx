'use client';

import React, { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import { CONTRACT_STATUS, CONTRACT_TYPES, unitCode } from '@/lib/contracts';
import { dateTR, tl } from '@/lib/accounting';
import { FilePlus2, FileText, Library, Loader2, Search, Paperclip, AlertTriangle } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

export default function ContractsPage() {
    const { activeProject } = useProjectStore();
    const router = useRouter();
    const [rows, setRows] = useState<any[] | null>(null);
    const [type, setType] = useState('');
    const [status, setStatus] = useState('');
    const [q, setQ] = useState('');

    useEffect(() => {
        if (!activeProject) return;
        let alive = true;
        const t = setTimeout(() => {
            api.get('/contracts', { params: { type: type || undefined, status: status || undefined, search: q || undefined } })
                .then(r => { if (alive) setRows(r.data.data || []); }).catch(() => { if (alive) setRows([]); });
        }, 250);
        return () => { alive = false; clearTimeout(t); };
    }, [activeProject, type, status, q]);

    const k = useMemo(() => {
        const r = rows || [];
        return {
            total: r.length,
            draft: r.filter(c => c.status === 'draft').length,
            active: r.filter(c => c.status === 'active').length,
            value: r.filter(c => c.status !== 'cancelled').reduce((s, c) => s + Number(c.total_value || 0), 0),
            overdue: r.reduce((s, c) => s + (c.overdue_count || 0), 0),
        };
    }, [rows]);

    if (!activeProject) return <div className="p-10 text-center text-sm text-slate-500">Lütfen bir proje seçin.</div>;

    return (
        <div className="max-w-[1500px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl sm:text-2xl font-bold">Sözleşmeler</h1>
                    <p className="text-sm text-slate-500">Daire satış, kat karşılığı, taşeron ve tedarik sözleşmeleri. Şablondan oluşturun, düzenleyin, PDF veya Word alın.</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Link href="/contracts/templates" className="px-3 py-2 text-sm rounded-md border bg-white flex items-center gap-1.5"><Library className="w-4 h-4" /> Şablonlar</Link>
                    <Link href="/contracts/new" className="px-3 py-2 text-sm rounded-md bg-slate-900 text-white flex items-center gap-1.5"><FilePlus2 className="w-4 h-4" /> Yeni sözleşme</Link>
                </div>
            </div>

            <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
                {[['Sözleşme', String(k.total)], ['Taslak', String(k.draft)], ['İmzalı / yürürlükte', String(k.active)], ['Toplam bedel', tl(k.value, 0)], ['Gecikmiş taksit', String(k.overdue)]].map(([l, v], i) => (
                    <div key={l} className="bg-white border rounded-xl p-3 min-w-0"><p className="text-xs text-slate-500">{l}</p><p className={`text-base sm:text-lg font-bold font-mono wrap-anywhere ${i === 4 && k.overdue ? 'text-red-600' : ''}`}>{v}</p></div>
                ))}
            </div>

            <div className="bg-white border rounded-xl">
                <div className="flex flex-wrap items-center gap-2 p-3 border-b">
                    <div className="relative w-full sm:w-auto"><Search className="w-3.5 h-3.5 absolute left-2.5 top-2.5 text-slate-400" />
                        <input value={q} onChange={e => setQ(e.target.value)} placeholder="No, başlık veya taraf ara…" className="h-8 pl-8 pr-2 border rounded-md text-sm w-full sm:w-64" /></div>
                    <div className="flex flex-wrap gap-1">
                        {[['', 'Tümü'], ...Object.entries(CONTRACT_TYPES)].map(([kk, l]) => <button key={kk} onClick={() => setType(kk)} className={`text-xs px-2.5 py-1.5 rounded-md border ${type === kk ? 'bg-slate-900 text-white border-slate-900' : 'text-slate-600'}`}>{l}</button>)}
                    </div>
                    <select value={status} onChange={e => setStatus(e.target.value)} className="h-8 px-2 border rounded-md text-sm ml-auto">
                        <option value="">Tüm durumlar</option>{Object.entries(CONTRACT_STATUS).map(([kk, v]) => <option key={kk} value={kk}>{v.label}</option>)}
                    </select>
                </div>
                {rows === null ? <div className="p-10 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div> : rows.length === 0 ? (
                    <div className="p-12 text-center text-sm text-slate-500"><FileText className="w-8 h-8 mx-auto mb-2 text-slate-300" />Sözleşme yok. <Link href="/contracts/new" className="text-blue-700 underline">İlk sözleşmeyi oluşturun</Link>.</div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[900px] text-sm">
                            <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr>
                                <th className="text-left py-2 pl-4">No</th><th className="text-left">Sözleşme</th><th className="text-left">Tür</th><th className="text-left">Taraf</th><th className="text-left">Daire</th>
                                <th className="text-left">Tarih</th><th className="text-right">Bedel</th><th className="text-right">Ödenen</th><th className="text-left pl-4">Durum</th></tr></thead>
                            <tbody>
                                {rows.map(c => (
                                    <tr key={c.id} onClick={() => router.push(`/contracts/${c.id}`)} className="border-t hover:bg-slate-50 cursor-pointer">
                                        <td className="py-2 pl-4 font-mono text-xs whitespace-nowrap">{c.contract_no}</td>
                                        <td className="max-w-[320px]"><span className="truncate block">{c.title}</span>
                                            <span className="text-[11px] text-slate-400 flex items-center gap-1">{c.template?.name ?? 'Şablonsuz kayıt'}{c.document_path && <><Paperclip className="w-3 h-3" />imzalı belge</>}</span></td>
                                        <td className="text-xs">{CONTRACT_TYPES[c.type] ?? c.type}</td>
                                        <td className="max-w-[200px] truncate">{c.counterparty || '—'}</td>
                                        <td className="text-xs">{c.unit ? unitCode(c.unit) : '—'}</td>
                                        <td className="text-xs whitespace-nowrap">{dateTR(c.contract_date || c.start_date || c.created_at)}</td>
                                        <td className="text-right font-mono">{tl(c.total_value, 0)}</td>
                                        <td className="text-right font-mono text-xs">{c.paid_amount ? tl(c.paid_amount, 0) : '—'}{c.overdue_count ? <span className="text-red-600 ml-1 inline-flex items-center"><AlertTriangle className="w-3 h-3" />{c.overdue_count}</span> : null}</td>
                                        <td className="pl-4 pr-3"><span className={`text-[11px] px-2 py-0.5 rounded-full border ${CONTRACT_STATUS[c.status]?.cls ?? ''}`}>{CONTRACT_STATUS[c.status]?.label ?? c.status}</span></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </div>
    );
}
