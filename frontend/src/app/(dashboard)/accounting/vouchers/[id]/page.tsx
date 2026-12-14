'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { useAccountingLists } from '@/components/accounting/AccountingSelects';
import { VOUCHER_METHODS, dateTR, tl } from '@/lib/accounting';
import { ArrowLeft, Download, Pencil, Trash2, Loader2 } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

const CHECK_STATUS: Record<string, string> = { pending: 'Bekliyor', cleared: 'Tahsil / ödendi', bounced: 'Karşılıksız', returned: 'İade', endorsed: 'Ciro edildi' };

export default function VoucherViewPage() {
    const { id } = useParams<{ id: string }>();
    const router = useRouter();
    const { activeProject } = useProjectStore();
    const [v, setV] = useState<any>(null);

    useEffect(() => {
        let alive = true;
        api.get(`/accounting/vouchers/${id}`).then(r => { if (alive) setV(r.data.data); }).catch(() => toast.error('Fiş bulunamadı.'));
        return () => { alive = false; };
    }, [id]);

    if (!v) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;
    const receipt = v.direction === 'receipt';

    const pdf = async () => {
        const r = await api.get(`/accounting/vouchers/${v.id}/pdf`, { responseType: 'blob' });
        window.open(URL.createObjectURL(r.data), '_blank');
    };
    const remove = async () => {
        if (!confirm('Fiş silinsin mi? Kasa/banka hareketleri, çekler, daire devri ve fatura kapatmaları geri alınır.')) return;
        try {
            await api.delete(`/accounting/vouchers/${v.id}`);
            toast.success('Fiş ve etkileri geri alındı.');
            if (activeProject) useAccountingLists.getState().load(activeProject.id, true);
            router.push('/accounting/vouchers');
        } catch (e: any) { toast.error(e?.response?.data?.errors ? String(Object.values(e.response.data.errors)[0]) : e?.response?.data?.message || 'Silinemedi.'); }
    };

    return (
        <div className="max-w-[1100px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <button onClick={() => router.back()} className="p-1.5 rounded hover:bg-white"><ArrowLeft className="w-5 h-5" /></button>
                <h1 className="text-xl font-bold text-slate-900">{receipt ? 'Tahsilat' : 'Ödeme'} fişi · {v.no}</h1>
                <span className={`text-xs px-2 py-0.5 rounded ${receipt ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700'}`}>{receipt ? 'Tahsilat' : 'Ödeme'}</span>
                <div className="ml-auto flex flex-wrap gap-2">
                    <button onClick={pdf} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Download className="w-4 h-4" /> {receipt ? 'Makbuz' : 'Fiş'} PDF</button>
                    <Link href={`/accounting/vouchers/${v.id}/edit`} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Pencil className="w-4 h-4" /> Düzenle</Link>
                    <button onClick={remove} className="px-3 py-1.5 text-sm rounded-md border bg-white text-red-600 flex items-center gap-1.5"><Trash2 className="w-4 h-4" /> Sil</button>
                </div>
            </div>

            <section className="bg-white rounded-xl border p-4 grid grid-cols-2 md:grid-cols-4 gap-4 text-sm break-words">
                <div><p className="text-xs text-slate-500">Cari</p><Link href={`/accounting/accounts/${v.account?.id}`} className="font-medium text-blue-700 hover:underline">{v.account?.name}</Link></div>
                <div><p className="text-xs text-slate-500">Tarih</p><p>{dateTR(v.date)}</p></div>
                <div><p className="text-xs text-slate-500">Toplam</p><p className="font-bold font-mono">{tl(v.total)}</p></div>
                <div><p className="text-xs text-slate-500">Kaydeden</p><p>{v.creator?.name ?? '—'}</p></div>
                {v.description && <div className="col-span-2 md:col-span-4"><p className="text-xs text-slate-500">Açıklama</p><p>{v.description}</p></div>}
                {(v.tags ?? []).length > 0 && <div className="col-span-2 md:col-span-4 flex flex-wrap gap-1">{v.tags.map((t: string) => <span key={t} className="text-xs bg-slate-100 rounded px-1.5">#{t}</span>)}</div>}
            </section>

            <section className="bg-white rounded-xl border overflow-x-auto">
                <table className="w-full min-w-[520px] text-sm">
                    <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Ödeme şekli</th><th className="text-left">Ayrıntı</th><th className="text-right pr-4">Tutar</th></tr></thead>
                    <tbody>{v.lines.map((l: any) => (
                        <tr key={l.id} className="border-t">
                            <td className="py-2 pl-4 font-medium">{VOUCHER_METHODS[l.method]}</td>
                            <td className="text-slate-600">
                                {['cash', 'bank', 'credit_card'].includes(l.method) && l.finance_account?.name}
                                {['check', 'note', 'endorse'].includes(l.method) && l.check && <>
                                    No {l.check.check_no || `#${l.check.id}`} · vade {dateTR(l.check.due_date)} · <span className="text-slate-500">{CHECK_STATUS[l.check.status] ?? l.check.status}</span>
                                </>}
                                {l.method === 'barter' && l.unit && <>Daire {l.unit.block?.name ? `${l.unit.block.name} / ` : ''}No {l.unit.unit_no} ({l.unit.unit_type}){l.barter_invoice_id && <> · <Link href={`/accounting/invoices/${l.barter_invoice_id}`} className="text-blue-700 hover:underline">satış faturası</Link></>}</>}
                                {l.description && <span className="text-slate-400"> · {l.description}</span>}
                            </td>
                            <td className="text-right font-mono pr-4">{tl(l.amount)}</td>
                        </tr>
                    ))}</tbody>
                </table>
            </section>

            <section className="bg-white rounded-xl border p-4">
                <h2 className="text-sm font-semibold mb-2">Kapatılan belgeler</h2>
                {v.allocations.filter((a: any) => a.role === 'settle').length === 0 ? <p className="text-sm text-slate-500">Faturalara dağıtılmadı; tutar cariye avans olarak işlendi.</p> : (
                    <table className="w-full text-sm"><tbody>{v.allocations.filter((a: any) => a.role === 'settle').map((a: any) => (
                        <tr key={a.id} className="border-b last:border-0">
                            <td className="py-1.5">{a.invoice ? <Link href={`/accounting/invoices/${a.invoice.id}`} className="text-blue-700 hover:underline">Fatura {a.invoice.invoice_no || `#${a.invoice.id}`}</Link> : `Taksit #${a.installment_id}`}</td>
                            <td className="text-slate-500">{a.invoice ? `${dateTR(a.invoice.date)} · vade ${dateTR(a.invoice.due_date)}` : ''}</td>
                            <td className="text-right font-mono">{tl(a.amount)}</td>
                        </tr>
                    ))}</tbody></table>
                )}
            </section>
        </div>
    );
}
