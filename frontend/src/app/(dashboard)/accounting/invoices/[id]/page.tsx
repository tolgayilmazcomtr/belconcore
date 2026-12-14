'use client';

import React, { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { INVOICE_STATUS, TEVKIFAT, dateTR, money, tl } from '@/lib/accounting';
import { ArrowLeft, Pencil, Download, Wallet, Ban, Trash2, Paperclip, Loader2, FileText } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

const tevLabel = (r: number) => TEVKIFAT.find(([v]) => v === Number(r))?.[1] ?? '';

export default function InvoiceViewPage() {
    const { id } = useParams<{ id: string }>();
    const router = useRouter();
    const [inv, setInv] = useState<any>(null);
    const [key, setKey] = useState(0);
    const reload = useCallback(() => setKey(k => k + 1), []);

    useEffect(() => {
        let alive = true;
        api.get(`/accounting/invoices/${id}`).then(r => { if (alive) setInv(r.data.data); }).catch(() => toast.error('Fatura bulunamadı.'));
        return () => { alive = false; };
    }, [id, key]);

    if (!inv) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;

    const st = INVOICE_STATUS[inv.status] ?? { label: inv.status, cls: '' };
    const cur = inv.currency || 'TRY';
    const isReturn = inv.kind === 'return';
    const pdf = async () => {
        const r = await api.get(`/accounting/invoices/${inv.id}/pdf`, { responseType: 'blob' });
        window.open(URL.createObjectURL(r.data), '_blank');
    };
    const act = async (what: 'cancel' | 'delete') => {
        if (!confirm(what === 'cancel' ? 'Fatura iptal edilsin mi? Cari hareketi kalkar.' : 'Fatura kalıcı olarak silinsin mi?')) return;
        try {
            if (what === 'cancel') { await api.post(`/accounting/invoices/${inv.id}/cancel`); reload(); }
            else { await api.delete(`/accounting/invoices/${inv.id}`); router.push(inv.type === 'sales' ? '/accounting/sales' : '/accounting/purchases'); }
            toast.success(what === 'cancel' ? 'Fatura iptal edildi.' : 'Fatura silindi.');
        } catch (e: any) { toast.error(e?.response?.data?.message || 'İşlem yapılamadı.'); }
    };

    const payments = [
        ...(inv.allocations ?? []).map((a: any) => ({ key: `a${a.id}`, date: a.voucher?.date, label: a.role === 'offset' ? 'Barter mahsubu' : `Fiş ${a.voucher?.no ?? ''}`, amount: a.amount, href: a.voucher ? `/accounting/vouchers/${a.voucher.id}` : null })),
        ...(inv.payments ?? []).map((p: any) => ({ key: `p${p.id}`, date: p.date, label: 'Ödeme kaydı', amount: p.amount, href: null })),
    ];

    return (
        <div className="max-w-[1200px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <button onClick={() => router.back()} className="p-1.5 rounded hover:bg-white"><ArrowLeft className="w-5 h-5" /></button>
                <h1 className="text-xl font-bold text-slate-900 flex items-center gap-2 min-w-0 break-words">
                    <FileText className="w-5 h-5" /> {inv.type === 'sales' ? 'Satış' : 'Alış'}{isReturn ? ' iade' : ''} faturası {inv.invoice_no ? `· ${inv.invoice_no}` : `#${inv.id}`}
                </h1>
                <span className={`text-xs px-2 py-0.5 rounded ${st.cls}`}>{st.label}</span>
                <div className="ml-auto flex flex-wrap gap-2">
                    {inv.status !== 'cancelled' && !isReturn && Number(inv.remaining) > 0 && (
                        <Link href={`/accounting/vouchers/new?direction=${inv.type === 'sales' ? 'receipt' : 'payment'}&account_id=${inv.account_id}&invoice_id=${inv.id}`}
                            className="px-3 py-1.5 text-sm rounded-md bg-emerald-600 text-white flex items-center gap-1.5"><Wallet className="w-4 h-4" /> {inv.type === 'sales' ? 'Tahsilat al' : 'Ödeme yap'}</Link>
                    )}
                    {inv.status !== 'cancelled' && <Link href={`/accounting/invoices/${inv.id}/edit`} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Pencil className="w-4 h-4" /> Düzenle</Link>}
                    <button onClick={pdf} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Download className="w-4 h-4" /> PDF</button>
                    {inv.status !== 'cancelled' && Number(inv.paid_amount) === 0 && <button onClick={() => act('cancel')} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Ban className="w-4 h-4" /> İptal</button>}
                    {Number(inv.paid_amount) === 0 && <button onClick={() => act('delete')} className="px-3 py-1.5 text-sm rounded-md border bg-white text-red-600 flex items-center gap-1.5"><Trash2 className="w-4 h-4" /> Sil</button>}
                </div>
            </div>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 grid grid-cols-2 md:grid-cols-4 gap-4 text-sm break-words">
                <div><p className="text-xs text-slate-500">Cari</p>
                    {inv.account ? <Link href={`/accounting/accounts/${inv.account.id}`} className="font-medium text-blue-700 hover:underline">{inv.account.name}</Link> : '—'}</div>
                <div><p className="text-xs text-slate-500">Fatura / vade tarihi</p><p>{dateTR(inv.date)} · {dateTR(inv.due_date)}</p></div>
                <div><p className="text-xs text-slate-500">Belge</p><p>{{ 'e-invoice': 'e-Fatura', 'e-archive': 'e-Arşiv', paper: 'Kâğıt' }[inv.document_type as string] ?? inv.document_type}{cur !== 'TRY' ? ` · ${cur} (kur ${inv.fx_rate})` : ''}</p></div>
                <div><p className="text-xs text-slate-500">Etiketler</p><p className="flex flex-wrap gap-1">{(inv.tags ?? []).map((t: string) => <span key={t} className="text-xs bg-slate-100 rounded px-1.5">#{t}</span>)}{!(inv.tags ?? []).length && '—'}</p></div>
                {inv.description && <div className="col-span-2 md:col-span-4"><p className="text-xs text-slate-500">Açıklama</p><p>{inv.description}</p></div>}
                {inv.attachment_path && (
                    <a href={`${process.env.NEXT_PUBLIC_API_URL}/storage/${inv.attachment_path}`} target="_blank" rel="noreferrer" className="col-span-2 text-blue-700 text-sm flex items-center gap-1.5 hover:underline">
                        <Paperclip className="w-4 h-4" /> {inv.attachment_name || 'Ek dosya'}
                    </a>
                )}
            </section>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-x-auto">
                <table className="w-full min-w-[820px] text-sm">
                    <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr>
                        <th className="text-left py-2 pl-4">Mal / hizmet</th><th className="text-right">Miktar</th><th className="text-right">Birim fiyat</th><th className="text-right">İsk.</th>
                        <th className="text-right">Matrah</th><th className="text-right">KDV</th><th className="text-right">Tevkifat</th><th className="text-right pr-4">Tutar</th>
                    </tr></thead>
                    <tbody>{(inv.items ?? []).map((it: any) => (
                        <tr key={it.id} className="border-t">
                            <td className="py-2 pl-4">{it.description}{it.cost_item && <div className="text-[11px] text-slate-400">{it.cost_item.category} › {it.cost_item.name}</div>}</td>
                            <td className="text-right">{Number(it.quantity).toLocaleString('tr-TR')} {it.unit}</td>
                            <td className="text-right font-mono">{money(it.unit_price, cur)}</td>
                            <td className="text-right">{Number(it.discount_rate) ? `%${it.discount_rate}` : ''}</td>
                            <td className="text-right font-mono">{money(it.net_amount || it.quantity * it.unit_price, cur)}</td>
                            <td className="text-right font-mono">{money(it.tax_amount, cur)} <span className="text-[10px] text-slate-400">%{Number(it.tax_rate)}</span></td>
                            <td className="text-right font-mono">{Number(it.tevkifat_amount) ? `−${money(it.tevkifat_amount, cur)} (${tevLabel(it.tevkifat_rate)})` : ''}</td>
                            <td className="text-right font-mono pr-4">{money(it.total, cur)}</td>
                        </tr>
                    ))}</tbody>
                </table>
            </section>

            <div className="grid grid-cols-1 lg:grid-cols-[1fr_360px] gap-4">
                <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                    <h2 className="text-sm font-semibold mb-2">Ödemeler / tahsilatlar</h2>
                    {payments.length === 0 ? <p className="text-sm text-slate-500">Henüz ödeme yok.</p> : (
                        <table className="w-full text-sm"><tbody>{payments.map(p => (
                            <tr key={p.key} className="border-b last:border-0"><td className="py-1.5">{dateTR(p.date)}</td>
                                <td>{p.href ? <Link href={p.href} className="text-blue-700 hover:underline">{p.label}</Link> : p.label}</td>
                                <td className="text-right font-mono">{tl(p.amount)}</td></tr>
                        ))}</tbody></table>
                    )}
                    {inv.notes && <p className="text-xs text-slate-500 mt-3 whitespace-pre-wrap">Not: {inv.notes}</p>}
                </section>
                <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 text-sm space-y-1.5">
                    {[['Matrah', inv.subtotal], ['İskonto', inv.discount_total], ['KDV', inv.tax_total], ['KDV tevkifatı', inv.tevkifat_total], ['Stopaj', inv.stopaj_amount]]
                        .filter(([l, v]) => Number(v) > 0 || l === 'Matrah').map(([l, v]) => (
                            <div key={l} className="flex justify-between"><span className="text-slate-600">{l}</span><span className="font-mono">{['İskonto', 'KDV tevkifatı', 'Stopaj'].includes(l) ? '−' : ''}{money(Number(v), cur)}</span></div>
                        ))}
                    <div className="flex justify-between border-t pt-2 text-base font-bold"><span>Toplam</span><span className="font-mono">{money(inv.total, cur)}</span></div>
                    <div className="flex justify-between text-emerald-700"><span>Ödenen</span><span className="font-mono">{money(inv.paid_amount, cur)}</span></div>
                    <div className="flex justify-between font-semibold"><span>Kalan</span><span className="font-mono">{money(inv.remaining, cur)}</span></div>
                </section>
            </div>
        </div>
    );
}
