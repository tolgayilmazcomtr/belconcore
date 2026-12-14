'use client';

import React, { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { AccountFormDialog } from '@/components/accounting/AccountFormDialog';
import { InvoiceList } from '@/components/accounting/InvoiceList';
import { ACCOUNT_TYPES, MOVEMENT_TYPES, VOUCHER_METHODS, balanceText, dateTR, num, tl, todayISO } from '@/lib/accounting';
import {
    ArrowLeft, Pencil, Phone, Mail, MapPin, Landmark, Loader2, FileText, Wallet, Download, ArrowRightLeft, FilePlus2, Scale, Trash2, AlertTriangle, X,
} from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

const C_DEBIT = '#2a78d6';  // borç
const C_CREDIT = '#eb6834'; // alacak
const CHECK_STATUS: Record<string, string> = { pending: 'Bekliyor', cleared: 'Tahsil / ödendi', bounced: 'Karşılıksız', returned: 'İade', endorsed: 'Ciro edildi' };
type Tab = 'summary' | 'movements' | 'sales' | 'purchases' | 'vouchers' | 'checks' | 'contracts';

export default function AccountCardPage() {
    const { id } = useParams<{ id: string }>();
    const router = useRouter();
    const [card, setCard] = useState<any>(null);
    const [failed, setFailed] = useState(false);
    const [tab, setTab] = useState<Tab>('summary');
    const [editOpen, setEditOpen] = useState(false);
    const [dialog, setDialog] = useState<'opening' | 'transfer' | null>(null);
    const [key, setKey] = useState(0);
    const reload = useCallback(() => setKey(k => k + 1), []);

    useEffect(() => {
        let alive = true;
        api.get(`/accounting/accounts/${id}/card`)
            .then(r => { if (alive) { setCard(r.data.data); setFailed(false); } })
            .catch(e => { if (!alive) return; setFailed(true); toast.error(e?.response?.data?.message || 'Cari kartı yüklenemedi.'); });
        return () => { alive = false; };
    }, [id, key]);

    // Yükleme hatasında sonsuz spinner yerine geri dönüş / yeniden dene göster
    if (!card && failed) return (
        <div className="flex flex-col items-center gap-3 py-24 px-4 text-center">
            <p className="text-sm text-slate-600">Cari kartı yüklenemedi.</p>
            <div className="flex flex-wrap justify-center gap-2">
                <button onClick={() => router.push('/accounting/accounts')} className="px-3 py-1.5 text-sm border rounded-md bg-white">Carilere dön</button>
                <button onClick={reload} className="px-3 py-1.5 text-sm rounded-md bg-slate-900 text-white">Tekrar dene</button>
            </div>
        </div>
    );
    if (!card) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;
    const a = card.account, s = card.summary;
    const b = balanceText(s.balance);

    const openPdf = async (url: string, params: any = {}) => {
        const r = await api.get(url, { params, responseType: 'blob' });
        window.open(URL.createObjectURL(r.data), '_blank');
    };

    const TABS: [Tab, string][] = [['summary', 'Özet'], ['movements', 'Hareketler / ekstre'], ['sales', 'Satış faturaları'], ['purchases', 'Alış faturaları'],
        ['vouchers', `Tahsilat / ödemeler (${card.vouchers.length})`], ['checks', `Çek / senet (${card.checks.length})`], ['contracts', `Sözleşmeler (${card.contracts.length})`]];

    return (
        <div className="max-w-[1500px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4 overflow-y-auto">
            {/* Başlık */}
            <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                <div className="flex flex-wrap items-start gap-3">
                    <button onClick={() => router.push('/accounting/accounts')} className="p-1.5 rounded hover:bg-slate-100 shrink-0"><ArrowLeft className="w-5 h-5" /></button>
                    <div className="min-w-0 flex-1 basis-[calc(100%-3rem)] sm:basis-0">
                        <h1 className="text-xl sm:text-2xl font-bold text-slate-900 break-words">{a.name}</h1>
                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600 mt-1">
                            <span>{ACCOUNT_TYPES[a.type] ?? a.type}{a.category ? ` · ${a.category}` : ''}</span>
                            {a.tax_number && <span>VKN/TCKN {a.tax_number}{a.tax_office ? ` · ${a.tax_office}` : ''}</span>}
                            {a.contact_person && <span>Yetkili: {a.contact_person}</span>}
                            {a.phone && <a href={`tel:${a.phone}`} className="flex items-center gap-1 hover:text-blue-700"><Phone className="w-3.5 h-3.5" />{a.phone}</a>}
                            {a.email && <a href={`mailto:${a.email}`} className="flex items-center gap-1 hover:text-blue-700"><Mail className="w-3.5 h-3.5" />{a.email}</a>}
                            {a.city && <span className="flex items-center gap-1"><MapPin className="w-3.5 h-3.5" />{a.city}</span>}
                            {a.iban && <span className="flex items-center gap-1 font-mono text-xs break-all"><Landmark className="w-3.5 h-3.5" />{a.iban}</span>}
                            {a.payment_term_days ? <span>Vade {a.payment_term_days} gün</span> : null}
                        </div>
                        {(a.tags ?? []).length > 0 && <div className="flex flex-wrap gap-1 mt-1">{a.tags.map((t: string) => <span key={t} className="text-xs bg-slate-100 rounded px-1.5">#{t}</span>)}</div>}
                    </div>
                    {/* Telefonda bakiye ismin altında tam genişlikte; geniş ekranda sağda */}
                    <div className="w-full sm:w-auto sm:ml-auto sm:text-right border-t sm:border-0 pt-3 sm:pt-0">
                        <p className="text-xs text-slate-500">Bakiye</p>
                        <p className={`text-2xl font-bold tabular-nums whitespace-nowrap ${b.cls}`}>{Math.abs(s.balance) > 0.009 ? tl(Math.abs(s.balance)) : 'Kapalı'}</p>
                        {Math.abs(s.balance) > 0.009 && <p className={`text-xs font-medium ${b.cls}`}>{s.balance > 0 ? 'cari bize borçlu (alacağımız)' : 'biz cariye borçluyuz (borcumuz)'}</p>}
                        {s.credit_limit_exceeded && <p className="text-xs text-red-600 flex items-center gap-1 sm:justify-end"><AlertTriangle className="w-3.5 h-3.5" /> Risk limiti ({tl(a.credit_limit, 0)}) aşıldı</p>}
                    </div>
                </div>
                <div className="flex flex-wrap gap-2 mt-4">
                    <Link href={`/accounting/vouchers/new?direction=receipt&account_id=${a.id}`} className="px-3 py-1.5 text-sm rounded-md bg-emerald-600 text-white flex items-center gap-1.5"><Wallet className="w-4 h-4" /> Tahsilat</Link>
                    <Link href={`/accounting/vouchers/new?direction=payment&account_id=${a.id}`} className="px-3 py-1.5 text-sm rounded-md bg-red-600 text-white flex items-center gap-1.5"><Wallet className="w-4 h-4" /> Ödeme (nakit / çek / daire)</Link>
                    <Link href={`/accounting/invoices/new?type=sales&account_id=${a.id}`} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><FilePlus2 className="w-4 h-4" /> Satış faturası</Link>
                    <Link href={`/accounting/invoices/new?type=purchase&account_id=${a.id}`} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><FilePlus2 className="w-4 h-4" /> Alış faturası</Link>
                    <button onClick={() => setDialog('opening')} className="px-3 py-1.5 text-sm rounded-md border bg-white">Açılış bakiyesi</button>
                    <button onClick={() => setDialog('transfer')} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><ArrowRightLeft className="w-4 h-4" /> Virman</button>
                    <button onClick={() => openPdf(`/accounting/reports/statement`, { account_id: a.id, format: 'pdf' })} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><FileText className="w-4 h-4" /> Ekstre PDF</button>
                    <button onClick={() => openPdf(`/accounting/accounts/${a.id}/reconciliation`)} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Scale className="w-4 h-4" /> Mutabakat mektubu</button>
                    <button onClick={() => setEditOpen(true)} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5 ml-auto"><Pencil className="w-4 h-4" /> Kartı düzenle</button>
                </div>
            </div>

            <div className="flex flex-wrap gap-1.5">
                {TABS.map(([k, l]) => <button key={k} onClick={() => setTab(k)} className={`text-xs px-3 py-1.5 rounded-md border ${tab === k ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600'}`}>{l}</button>)}
            </div>

            {tab === 'summary' && <Summary card={card} />}
            {tab === 'movements' && <Movements accountId={a.id} onChanged={reload} />}
            {tab === 'sales' && <InvoiceList type="sales" accountId={a.id} compact />}
            {tab === 'purchases' && <InvoiceList type="purchase" accountId={a.id} compact />}
            {tab === 'vouchers' && (
                <div className="bg-white rounded-xl border overflow-x-auto">
                    {card.vouchers.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">Tahsilat / ödeme yok.</p> : (
                        <table className="w-full min-w-[640px] text-sm"><thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Tarih</th><th className="text-left">Fiş</th><th className="text-left">Şekil</th><th className="text-left">Açıklama</th><th className="text-right pr-4">Tutar</th></tr></thead>
                            <tbody>{card.vouchers.map((v: any) => (
                                <tr key={v.id} onClick={() => router.push(`/accounting/vouchers/${v.id}`)} className="border-t hover:bg-slate-50 cursor-pointer">
                                    <td className="py-2 pl-4">{dateTR(v.date)}</td><td className="font-mono text-xs">{v.no}</td>
                                    <td className="text-xs text-slate-600">{Array.from(new Set(v.lines.map((l: any) => VOUCHER_METHODS[l.method]))).join(' + ')}</td>
                                    <td className="text-slate-600 max-w-[300px] truncate">{v.description}</td>
                                    <td className={`text-right font-mono pr-4 ${v.direction === 'receipt' ? 'text-emerald-700' : 'text-red-600'}`}>{v.direction === 'receipt' ? 'Tahsilat ' : 'Ödeme '}{tl(v.total)}</td>
                                </tr>
                            ))}</tbody></table>
                    )}
                </div>
            )}
            {tab === 'checks' && (
                <div className="bg-white rounded-xl border overflow-x-auto">
                    {card.checks.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">Çek / senet yok.</p> : (
                        <table className="w-full min-w-[680px] text-sm"><thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Vade</th><th className="text-left">No</th><th className="text-left">Tür</th><th className="text-left">Banka</th><th className="text-left">Durum</th><th className="text-right pr-4">Tutar</th></tr></thead>
                            <tbody>{card.checks.map((c: any) => (
                                <tr key={c.id} className="border-t"><td className="py-2 pl-4">{dateTR(c.due_date)}</td><td>{c.check_no || `#${c.id}`}</td>
                                    <td className="text-xs">{c.endorsed_to_account_id === a.id ? 'Bize ciro edilen → ona verdiğimiz' : c.type === 'received' ? 'Aldığımız' : 'Verdiğimiz'} {c.document_type === 'note' ? 'senet' : 'çek'}</td>
                                    <td className="text-xs text-slate-600">{c.bank_name}</td><td className="text-xs">{CHECK_STATUS[c.status] ?? c.status}</td><td className="text-right font-mono pr-4">{tl(c.amount)}</td></tr>
                            ))}</tbody></table>
                    )}
                    <div className="px-4 py-2 border-t text-xs"><Link href="/accounting/checks" className="text-blue-700 hover:underline">Çek & senet ekranında durum güncelle →</Link></div>
                </div>
            )}
            {tab === 'contracts' && (
                <div className="bg-white rounded-xl border overflow-x-auto">
                    <div className="px-4 py-2 border-b flex justify-end"><Link href={`/contracts/new?type=contractor&account_id=${a.id}`} className="text-xs px-2.5 py-1.5 rounded-md bg-slate-900 text-white">Yeni sözleşme</Link></div>
                    {card.contracts.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">Sözleşme yok.</p> : (
                        <table className="w-full min-w-[640px] text-sm"><thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Sözleşme</th><th className="text-left">Tür</th><th className="text-right">Bedel</th><th className="text-right">Taksit planı</th><th className="text-right pr-4">Ödenen</th></tr></thead>
                            <tbody>{card.contracts.map((c: any) => (
                                <tr key={c.id} onClick={() => router.push(`/contracts/${c.id}`)} className="border-t hover:bg-slate-50 cursor-pointer"><td className="py-2 pl-4 text-blue-700">{c.title}</td><td className="text-xs">{({ customer_sale: 'Daire satışı', land_share: 'Kat karşılığı', contractor: 'Taşeron', supplier: 'Tedarikçi', other: 'Diğer' } as any)[c.type] ?? c.type}</td>
                                    <td className="text-right font-mono">{tl(c.total_value)}</td><td className="text-right font-mono">{tl(c.installments_total ?? 0)}</td><td className="text-right font-mono pr-4">{tl(c.installments_paid ?? 0)}</td></tr>
                            ))}</tbody></table>
                    )}
                </div>
            )}

            <AccountFormDialog open={editOpen} onOpenChange={setEditOpen} editing={a} onSaved={reload} />
            {dialog && <EntryDialog kind={dialog} accountId={a.id} onClose={() => setDialog(null)} onSaved={() => { setDialog(null); reload(); }} />}
        </div>
    );
}

function Summary({ card }: { card: any }) {
    const s = card.summary;
    const ag = s.aging;
    const max = Math.max(1, ...card.months.map((m: any) => Math.max(m.debit, m.credit)));
    const [hover, setHover] = useState<number | null>(null);
    return (
        <div className="space-y-4">
            <div className="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-7 gap-3">
                {[
                    ['Toplam borç', s.debit], ['Toplam alacak', s.credit], ['Açık satış faturası', s.open_sales], ['Açık alış faturası', s.open_purchases],
                    ['Vadesi geçmiş', Math.abs(s.overdue)], ['Portföy çek (alınan)', s.pending_checks_in], ['Verilen bekleyen çek', s.pending_checks_out],
                ].map(([l, v], i) => (
                    <div key={l as string} className="bg-white rounded-xl border p-3"><p className="text-xs text-slate-500">{l}</p><p className={`text-base font-bold font-mono break-words ${i === 4 && v ? 'text-red-600' : ''}`}>{tl(v as number)}</p></div>
                ))}
            </div>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <section className="bg-white rounded-xl border p-4">
                    <h2 className="text-sm font-semibold mb-1">Son 12 ay hareketleri</h2>
                    <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600 mb-2">
                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm" style={{ background: C_DEBIT }} />Borç (fatura vb.)</span>
                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm" style={{ background: C_CREDIT }} />Alacak (ödeme vb.)</span>
                    </div>
                    <div className="flex items-end gap-1.5 h-40 border-b">
                        {card.months.map((m: any, i: number) => (
                            <div key={m.month} className="flex-1 flex items-end justify-center gap-[2px] h-full relative" onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)}>
                                <div className="w-1/3 rounded-t" style={{ height: `${(m.debit / max) * 100}%`, background: C_DEBIT }} />
                                <div className="w-1/3 rounded-t" style={{ height: `${(m.credit / max) * 100}%`, background: C_CREDIT }} />
                                {hover === i && <div className={`absolute bottom-full mb-1 z-10 ${i >= card.months.length / 2 ? 'right-0' : 'left-0'} bg-white border shadow rounded px-2 py-1 text-[11px] whitespace-nowrap pointer-events-none`}>
                                    <b>{m.month}</b><div>Borç: {tl(m.debit, 0)}</div><div>Alacak: {tl(m.credit, 0)}</div></div>}
                            </div>
                        ))}
                    </div>
                    <div className="flex gap-1.5 mt-1">{card.months.map((m: any) => <div key={m.month} className="flex-1 text-center text-[9px] text-slate-500">{m.month.slice(5)}</div>)}</div>
                </section>
                <section className="bg-white rounded-xl border p-4">
                    <h2 className="text-sm font-semibold mb-2">Açık faturaların vadesi</h2>
                    <table className="w-full text-sm"><tbody>
                        {[['not_due', 'Vadesi gelmemiş'], ['d1_30', '1–30 gün gecikmiş'], ['d31_60', '31–60 gün'], ['d61_90', '61–90 gün'], ['d90p', '90+ gün']].map(([k, l]) => (
                            <tr key={k} className="border-b last:border-0"><td className="py-1.5">{l}</td>
                                <td className={`text-right font-mono ${k !== 'not_due' && ag[k] ? 'text-red-600' : ''}`}>{ag[k] ? `${tl(Math.abs(ag[k]))} ${ag[k] > 0 ? 'alacak' : 'borç'}` : '—'}</td></tr>
                        ))}
                    </tbody></table>
                    <h3 className="text-xs font-semibold text-slate-500 mt-4 mb-1">Açık faturalar</h3>
                    {card.open_invoices.length === 0 ? <p className="text-sm text-slate-500">Yok.</p> : (
                        <table className="w-full text-sm"><tbody>{card.open_invoices.slice(0, 10).map((i: any) => (
                            <tr key={i.id} className="border-b last:border-0"><td className="py-1"><Link href={`/accounting/invoices/${i.id}`} className="text-blue-700 hover:underline">{i.invoice_no || `#${i.id}`}</Link> <span className="text-[11px] text-slate-400">{i.type === 'sales' ? 'satış' : 'alış'}</span></td>
                                <td className={`text-xs ${i.due_date && i.due_date < todayISO() ? 'text-red-600' : 'text-slate-500'}`}>vade {dateTR(i.due_date)}</td><td className="text-right font-mono">{tl(i.remaining)}</td></tr>
                        ))}</tbody></table>
                    )}
                </section>
            </div>
            {card.account.notes && <section className="bg-white rounded-xl border p-4 text-sm"><p className="text-xs text-slate-500 mb-1">Notlar</p><p className="whitespace-pre-wrap">{card.account.notes}</p></section>}
        </div>
    );
}

function Movements({ accountId, onChanged }: { accountId: number; onChanged: () => void }) {
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [d, setD] = useState<any>(null);
    const [key, setKey] = useState(0);

    useEffect(() => {
        let alive = true;
        api.get(`/accounting/accounts/${accountId}/movements`, { params: { from: from || undefined, to: to || undefined } }).then(r => { if (alive) setD(r.data.data); }).catch(() => {});
        return () => { alive = false; };
    }, [accountId, from, to, key]);

    const del = async (m: any) => {
        if (!confirm('Bu elle girilen hareket silinsin mi?')) return;
        try { await api.delete(`/accounting/accounts/${accountId}/movements/${m.id}`); setKey(k => k + 1); onChanged(); }
        catch (e: any) { toast.error(e?.response?.data?.message || 'Silinemedi.'); }
    };
    const csv = async () => {
        const r = await api.get('/accounting/reports/statement', { params: { account_id: accountId, from: from || undefined, to: to || undefined, format: 'csv' }, responseType: 'blob' });
        const a = document.createElement('a'); a.href = URL.createObjectURL(r.data); a.download = `ekstre-${accountId}.csv`; a.click();
    };
    const link = (m: any) => m.source_type === 'invoice' ? `/accounting/invoices/${m.source_id}` : null;

    return (
        <div className="bg-white rounded-xl border overflow-x-auto">
            <div className="flex flex-wrap items-center gap-2 px-4 py-2 border-b text-sm">
                <span className="text-slate-500">Tarih aralığı</span>
                <input type="date" value={from} onChange={e => setFrom(e.target.value)} className="h-8 px-2 border rounded-md min-w-0" />
                <span className="text-slate-400">–</span>
                <input type="date" value={to} onChange={e => setTo(e.target.value)} className="h-8 px-2 border rounded-md min-w-0" />
                <button onClick={csv} className="ml-auto text-xs px-2.5 py-1.5 border rounded-md flex items-center gap-1"><Download className="w-3.5 h-3.5" /> Excel</button>
            </div>
            {!d ? <div className="p-8 flex justify-center"><Loader2 className="w-5 h-5 animate-spin" /></div> : (
                <table className="w-full min-w-[760px] text-sm">
                    <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Tarih</th><th className="text-left">İşlem</th><th className="text-left">Belge</th><th className="text-left">Açıklama</th><th className="text-right">Borç</th><th className="text-right">Alacak</th><th className="text-right">Bakiye</th><th className="w-8" /></tr></thead>
                    <tbody>
                        {from && <tr className="border-t bg-slate-50"><td className="py-1.5 pl-4" colSpan={6}>Devreden bakiye</td><td className="text-right font-mono font-semibold">{tl(d.opening_balance)}</td><td /></tr>}
                        {d.rows.map((m: any) => (
                            <tr key={m.id} className="border-t">
                                <td className="py-1.5 pl-4 whitespace-nowrap">{dateTR(m.date)}</td>
                                <td className="text-xs whitespace-nowrap">{MOVEMENT_TYPES[m.type] ?? m.type}</td>
                                <td className="text-xs">{link(m) ? <Link href={link(m)!} className="text-blue-700 hover:underline">{m.ref}</Link> : m.ref}</td>
                                <td className="text-slate-600 max-w-[380px] truncate" title={m.description}>{m.description}</td>
                                <td className="text-right font-mono">{m.debit ? tl(m.debit) : ''}</td>
                                <td className="text-right font-mono">{m.credit ? tl(m.credit) : ''}</td>
                                <td className={`text-right font-mono font-semibold ${m.balance < 0 ? 'text-red-600' : ''}`}>{tl(m.balance)}</td>
                                <td>{['opening', 'transfer', 'adjustment'].includes(m.type) && !m.source_type && <button onClick={() => del(m)} className="p-1 text-red-500"><Trash2 className="w-3.5 h-3.5" /></button>}</td>
                            </tr>
                        ))}
                        <tr className="border-t-2 font-semibold"><td className="py-2 pl-4" colSpan={4}>Toplam</td><td className="text-right font-mono">{tl(d.totals.debit)}</td><td className="text-right font-mono">{tl(d.totals.credit)}</td><td className="text-right font-mono">{tl(d.closing_balance)}</td><td /></tr>
                    </tbody>
                </table>
            )}
        </div>
    );
}

function EntryDialog({ kind, accountId, onClose, onSaved }: { kind: 'opening' | 'transfer'; accountId: number; onClose: () => void; onSaved: () => void }) {
    const [date, setDate] = useState(kind === 'opening' ? `${new Date().getFullYear()}-01-01` : todayISO());
    const [amount, setAmount] = useState('');
    const [side, setSide] = useState<'debit' | 'credit'>('debit');
    const [to, setTo] = useState('');
    const [desc, setDesc] = useState('');
    const [accounts, setAccounts] = useState<any[]>([]);
    const [busy, setBusy] = useState(false);

    useEffect(() => { if (kind === 'transfer') api.get('/accounting/accounts').then(r => setAccounts((r.data.data || []).filter((x: any) => x.id !== accountId))).catch(() => {}); }, [kind, accountId]);

    const save = async () => {
        if (num(amount) <= 0) { toast.error('Tutar girin.'); return; }
        setBusy(true);
        try {
            if (kind === 'opening') await api.post(`/accounting/accounts/${accountId}/opening`, { date, amount: num(amount), side, description: desc || undefined });
            else await api.post(`/accounting/accounts/${accountId}/transfer`, { to_account_id: Number(to), date, amount: num(amount), description: desc || undefined });
            toast.success('Kaydedildi.');
            onSaved();
        } catch (e: any) { toast.error(e?.response?.data?.errors ? String(Object.values(e.response.data.errors)[0]) : e?.response?.data?.message || 'Kaydedilemedi.'); }
        finally { setBusy(false); }
    };
    const inp = 'w-full h-9 border rounded-md px-2 text-sm';
    return (
        <div className="fixed inset-0 z-[500] bg-black/40 flex items-center justify-center p-4" onClick={onClose}>
            <div className="bg-white rounded-lg shadow-xl w-full max-w-md max-h-[90vh] overflow-y-auto p-5 space-y-3" onClick={e => e.stopPropagation()}>
                <div className="flex items-start justify-between gap-2"><h3 className="font-semibold">{kind === 'opening' ? 'Açılış bakiyesi (devir)' : 'Virman — bakiyeyi başka cariye aktar'}</h3><button type="button" onClick={onClose} aria-label="Kapat" className="-mt-1 -mr-1 inline-flex size-9 shrink-0 items-center justify-center rounded-full text-slate-600 hover:bg-slate-100"><X className="w-5 h-5" /></button></div>
                {kind === 'opening' ? (
                    <div className="flex flex-wrap rounded-md border p-0.5 text-xs w-fit max-w-full">
                        <button onClick={() => setSide('debit')} className={`px-3 py-1.5 rounded ${side === 'debit' ? 'bg-slate-900 text-white' : ''}`}>Cari bize borçlu</button>
                        <button onClick={() => setSide('credit')} className={`px-3 py-1.5 rounded ${side === 'credit' ? 'bg-slate-900 text-white' : ''}`}>Biz cariye borçluyuz</button>
                    </div>
                ) : (
                    <label className="block space-y-1"><span className="text-xs text-slate-500">Aktarılacak cari</span>
                        <select className={inp} value={to} onChange={e => setTo(e.target.value)}><option value="">Seçin…</option>{accounts.map(x => <option key={x.id} value={x.id}>{x.name}</option>)}</select>
                        <span className="text-[11px] text-slate-500">Bu carinin alacağı azalır, seçilen carinin borcu artar (ör. borcun üçüncü kişiye devri).</span></label>
                )}
                <div className="grid grid-cols-2 gap-2">
                    <label className="space-y-1"><span className="text-xs text-slate-500">Tarih</span><input type="date" className={inp} value={date} onChange={e => setDate(e.target.value)} /></label>
                    <label className="space-y-1"><span className="text-xs text-slate-500">Tutar (₺)</span><input className={`${inp} text-right`} inputMode="decimal" value={amount} onChange={e => setAmount(e.target.value)} /></label>
                </div>
                <label className="block space-y-1"><span className="text-xs text-slate-500">Açıklama</span><input className={inp} value={desc} onChange={e => setDesc(e.target.value)} /></label>
                <div className="flex justify-end gap-2"><button onClick={onClose} className="px-3 py-1.5 border rounded text-sm">Vazgeç</button>
                    <button onClick={save} disabled={busy || (kind === 'transfer' && !to)} className="px-3 py-1.5 bg-slate-900 text-white rounded text-sm">Kaydet</button></div>
            </div>
        </div>
    );
}
