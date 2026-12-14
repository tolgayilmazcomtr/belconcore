'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import { AccountFormDialog } from '@/components/accounting/AccountFormDialog';
import { ACCOUNT_TYPES, balanceText, dateTR, tl } from '@/lib/accounting';
import { Plus, Search, Loader2, Download, Wallet } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

export default function AccountsPage() {
    const router = useRouter();
    const { activeProject } = useProjectStore();
    const [side, setSide] = useState('');
    const [type, setType] = useState('all');
    const [tag, setTag] = useState('');
    const [search, setSearch] = useState('');
    const [q, setQ] = useState('');
    const [includeZero, setIncludeZero] = useState(true);
    const [data, setData] = useState<any>(null);
    const [createOpen, setCreateOpen] = useState(false);
    const [key, setKey] = useState(0);

    useEffect(() => { const t = setTimeout(() => setQ(search), 250); return () => clearTimeout(t); }, [search]);
    useEffect(() => {
        if (!activeProject) return;
        let alive = true;
        api.get('/accounting/accounts/balances', { params: { side: side || undefined, type, tag: tag || undefined, search: q || undefined, include_zero: includeZero ? 1 : 0 } })
            .then(r => { if (alive) setData(r.data.data); }).catch(() => {});
        return () => { alive = false; };
    }, [activeProject, side, type, tag, q, includeZero, key]);

    const csv = () => {
        if (!data) return;
        const head = ['Cari', 'Tür', 'Kategori', 'Borç', 'Alacak', 'Bakiye', 'Gecikmiş', 'Son hareket'];
        const lines = data.rows.map((r: any) => [r.name, ACCOUNT_TYPES[r.type] ?? r.type, r.category ?? '', r.debit, r.credit, r.balance, r.overdue, r.last_movement ?? '']
            .map((v: any) => typeof v === 'number' ? v.toFixed(2).replace('.', ',') : `"${String(v).replace(/"/g, '""')}"`).join(';'));
        const blob = new Blob(['﻿' + [head.join(';'), ...lines].join('\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = `hesap-ozeti-${new Date().toISOString().slice(0, 10)}.csv`; a.click();
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;
    const t = data?.totals;

    return (
        <div className="max-w-[1500px] mx-auto w-full px-4 pt-6 pb-10 space-y-3 overflow-y-auto">
            <div className="flex flex-wrap items-center gap-2">
                <h1 className="text-2xl font-bold tracking-tight text-slate-900 mr-auto">Cariler ve hesap özeti</h1>
                <button onClick={csv} className="px-3 py-2 text-sm border rounded-md bg-white flex items-center gap-1.5"><Download className="w-4 h-4" /> Excel</button>
                <button onClick={() => setCreateOpen(true)} className="px-3 py-2 text-sm rounded-md bg-slate-900 text-white flex items-center gap-1.5"><Plus className="w-4 h-4" /> Yeni cari</button>
            </div>

            {t && (
                <div className="grid grid-cols-2 md:grid-cols-5 gap-3">
                    {[
                        ['Toplam alacağımız', t.receivable, 'text-emerald-700'], ['Toplam borcumuz', t.payable, 'text-red-600'],
                        ['Net', t.net, t.net >= 0 ? 'text-emerald-700' : 'text-red-600'], ['Vadesi geçmiş alacak', t.overdue_receivable, 'text-amber-700'], ['Vadesi geçmiş borç', t.overdue_payable, 'text-red-600'],
                    ].map(([l, v, c]) => (
                        <div key={l as string} className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">{l}</p><p className={`text-base sm:text-lg font-bold font-mono break-words ${c}`}>{tl(Math.abs(v as number))}</p></div>
                    ))}
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2 bg-white rounded-xl border px-3 py-2">
                <div className="flex flex-wrap rounded-md border p-0.5 text-xs">
                    {[['', 'Tümü'], ['receivable', 'Alacaklı olduklarımız'], ['payable', 'Borçlu olduklarımız']].map(([k, l]) => <button key={k} onClick={() => setSide(k)} className={`px-2.5 py-1 rounded ${side === k ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>{l}</button>)}
                </div>
                <select value={type} onChange={e => setType(e.target.value)} className="h-8 text-sm border rounded-md px-2">
                    <option value="all">Tüm türler</option>{Object.entries(ACCOUNT_TYPES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                </select>
                <div className="relative w-full sm:w-auto"><Search className="w-4 h-4 absolute left-2 top-1/2 -translate-y-1/2 text-slate-400" /><input value={search} onChange={e => setSearch(e.target.value)} placeholder="Cari ara…" className="h-8 pl-7 pr-2 text-sm border rounded-md w-full sm:w-56" /></div>
                <input value={tag} onChange={e => setTag(e.target.value.replace('#', ''))} placeholder="#etiket" className="h-8 px-2 text-sm border rounded-md w-28" />
                <label className="text-xs text-slate-600 flex items-center gap-1.5 ml-auto"><input type="checkbox" checked={includeZero} onChange={e => setIncludeZero(e.target.checked)} /> Hareketsiz carileri göster</label>
            </div>

            {/* Telefon: kart listesi */}
            {data && data.rows.length > 0 && (
                <div className="md:hidden space-y-2">
                    {data.rows.map((r: any) => {
                        const b = balanceText(r.balance);
                        return (
                            <div key={r.id} onClick={() => router.push(`/accounting/accounts/${r.id}`)} className="bg-white rounded-xl border p-3 active:bg-slate-50 cursor-pointer">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="font-medium text-slate-800 break-words">{r.name}{r.status === 'passive' && <span className="ml-1 text-[10px] text-slate-400">pasif</span>}</p>
                                        <p className="text-[11px] text-slate-500">{ACCOUNT_TYPES[r.type] ?? r.type}{r.category ? ` · ${r.category}` : ''}{r.phone ? ` · ${r.phone}` : ''}</p>
                                    </div>
                                    <div className="text-right shrink-0">
                                        <p className={`text-base font-semibold tabular-nums whitespace-nowrap ${b.cls}`}>{Math.abs(r.balance) > 0.009 ? tl(Math.abs(r.balance)) : 'Kapalı'}</p>
                                        {Math.abs(r.balance) > 0.009 && <p className={`text-[10px] ${b.cls}`}>{r.balance > 0 ? 'alacağımız' : 'borcumuz'}</p>}
                                    </div>
                                </div>
                                <div className="grid grid-cols-2 gap-2 mt-2 pt-2 border-t text-xs">
                                    <div><p className="text-slate-400">Borç</p><p className="tabular-nums text-slate-700">{r.debit ? tl(r.debit) : '—'}</p></div>
                                    <div className="text-right"><p className="text-slate-400">Alacak</p><p className="tabular-nums text-slate-700">{r.credit ? tl(r.credit) : '—'}</p></div>
                                </div>
                                {(r.overdue || r.last_movement) && <div className="flex justify-between mt-1 text-[11px]">
                                    <span className={r.overdue ? 'text-red-600' : 'text-slate-400'}>{r.overdue ? `Gecikmiş ${tl(Math.abs(r.overdue))}` : ''}</span>
                                    <span className="text-slate-400">{r.last_movement ? `Son hareket ${dateTR(r.last_movement)}` : ''}</span></div>}
                            </div>
                        );
                    })}
                </div>
            )}

            <div className={`bg-white rounded-xl border overflow-x-auto ${data && data.rows.length > 0 ? 'hidden md:block' : ''}`}>
                {!data ? <div className="p-10 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div> : data.rows.length === 0 ? <p className="p-10 text-center text-sm text-slate-500">Cari bulunamadı.</p> : (
                    <table className="w-full min-w-[860px] text-sm [&_td]:px-3 [&_th]:px-3">
                        <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr>
                            <th className="text-left py-2 pl-4">Cari</th><th className="text-left">Tür / kategori</th><th className="text-right">Borç</th><th className="text-right">Alacak</th>
                            <th className="text-right">Bakiye</th><th className="text-right">Gecikmiş</th><th className="text-left pl-3">Son hareket</th><th className="w-36" />
                        </tr></thead>
                        <tbody>{data.rows.map((r: any) => {
                            const b = balanceText(r.balance);
                            return (
                                <tr key={r.id} onClick={() => router.push(`/accounting/accounts/${r.id}`)} className="border-t hover:bg-slate-50 cursor-pointer">
                                    <td className="py-2 pl-4"><span className="font-medium text-slate-800">{r.name}</span>{r.status === 'passive' && <span className="ml-1 text-[10px] text-slate-400">pasif</span>}
                                        <div className="text-[11px] text-slate-400">{r.phone}{(r.tags ?? []).map((t: string) => <span key={t} className="ml-1">#{t}</span>)}</div></td>
                                    <td className="text-xs text-slate-600">{ACCOUNT_TYPES[r.type] ?? r.type}{r.category ? ` · ${r.category}` : ''}</td>
                                    <td className="text-right font-mono">{r.debit ? tl(r.debit) : '—'}</td>
                                    <td className="text-right font-mono">{r.credit ? tl(r.credit) : '—'}</td>
                                    <td className={`text-right font-mono font-semibold ${b.cls}`}>{b.short}</td>
                                    <td className={`text-right font-mono ${r.overdue ? 'text-red-600' : 'text-slate-300'}`}>{r.overdue ? tl(Math.abs(r.overdue)) : '—'}</td>
                                    <td className="pl-3 text-xs text-slate-500">{dateTR(r.last_movement)}</td>
                                    <td className="pr-3 text-right" onClick={e => e.stopPropagation()}>
                                        <Link href={`/accounting/vouchers/new?direction=${r.balance >= 0 ? 'receipt' : 'payment'}&account_id=${r.id}`}
                                            className="text-xs px-2 py-1 rounded border inline-flex items-center gap-1 hover:bg-slate-50"><Wallet className="w-3 h-3" />{r.balance >= 0 ? 'Tahsilat' : 'Ödeme'}</Link>
                                    </td>
                                </tr>
                            );
                        })}</tbody>
                    </table>
                )}
            </div>
            <p className="text-[11px] text-slate-500">(B) = borçlu, cari bize borçlu · (A) = alacaklı, biz cariye borçluyuz.</p>

            <AccountFormDialog open={createOpen} onOpenChange={setCreateOpen} onSaved={a => { setKey(k => k + 1); router.push(`/accounting/accounts/${a.id}`); }} />
        </div>
    );
}
