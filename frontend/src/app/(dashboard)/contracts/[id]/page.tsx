'use client';

import React, { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { ContractPaper } from '@/components/contracts/ContractPaper';
import { RichTextEditor, RichTextEditorHandle } from '@/components/contracts/RichTextEditor';
import { CONTRACT_STATUS, CONTRACT_TYPES, PLAN_METHODS, apiError, customerName, downloadFile, unitLabel } from '@/lib/contracts';
import { dateTR, tl, todayISO } from '@/lib/accounting';
import {
    ArrowLeft, Copy, Download, FileText, History, Loader2, Pencil, Printer, Save, Trash2, Upload, Paperclip, X, Wallet, FilePen, RotateCcw,
} from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

type Tab = 'text' | 'plan' | 'revisions';
const INST_STATUS: Record<string, string> = { pending: 'Bekliyor', paid: 'Ödendi', overdue: 'Gecikmiş', cancelled: 'İptal' };

export default function ContractDetailPage() {
    const { id } = useParams<{ id: string }>();
    const router = useRouter();
    const [c, setC] = useState<any>(null);
    const [tab, setTab] = useState<Tab>('text');
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState('');
    const [busy, setBusy] = useState(false);
    const [revs, setRevs] = useState<any[] | null>(null);
    const [revView, setRevView] = useState<any>(null);
    const ed = useRef<RichTextEditorHandle>(null);
    const fileRef = useRef<HTMLInputElement>(null);

    const load = useCallback(() => {
        api.get(`/contracts/${id}/document`).then(r => setC(r.data.data)).catch(() => toast.error('Sözleşme bulunamadı.'));
    }, [id]);
    useEffect(() => { load(); }, [load]);
    useEffect(() => { if (tab === 'revisions') api.get(`/contracts/${id}/revisions`).then(r => setRevs(r.data.data)).catch(() => setRevs([])); }, [tab, id, c?.revision_count]);

    if (!c) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;
    const st = CONTRACT_STATUS[c.status];
    const party = c.customer ? customerName(c.customer) : c.accountingAccount?.name ?? c.accounting_account?.name;
    const acc = c.accounting_account;
    const docUrl = c.document_path ? `${process.env.NEXT_PUBLIC_API_URL}/storage/${c.document_path}` : null;

    const run = async (fn: () => Promise<any>, ok?: string) => {
        setBusy(true);
        try { const r = await fn(); if (ok || r?.data?.message) toast.success(ok || r.data.message); load(); return r; }
        catch (e) { toast.error(apiError(e)); } finally { setBusy(false); }
    };
    const saveBody = async () => {
        const r = await run(() => api.put(`/contracts/${id}/body`, { body: draft }));
        if (r) setEditing(false);
    };
    const setStatus = (status: string) => {
        if (status === c.status) return;
        let signed_at: string | undefined;
        if (status === 'active') {
            const v = prompt('İmza tarihi (YYYY-AA-GG)', c.signed_at?.slice(0, 10) || todayISO());
            if (v === null) return;
            signed_at = v || undefined;
        }
        if (status === 'cancelled' && !confirm('Sözleşme iptal edilsin mi? Bağlı daire serbest bırakılır.')) return;
        run(() => api.put(`/contracts/${id}/status`, { status, signed_at }));
    };
    const upload = async (f: File) => {
        const fd = new FormData();
        fd.append('document', f);
        await run(() => api.post(`/contracts/${id}/document`, fd), 'İmzalı belge yüklendi.');
    };
    const remove = async () => {
        if (!confirm(`${c.contract_no} silinsin mi? Bu işlem geri alınamaz; taksitler de silinir.`)) return;
        try { await api.delete(`/contracts/${id}`); toast.success('Sözleşme silindi.'); router.push('/contracts'); }
        catch (e) { toast.error(apiError(e)); }
    };
    const fname = `${c.contract_no}`;

    return (
        <div className="max-w-[1500px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4">
            <div className="bg-white border rounded-xl p-3 sm:p-4">
                <div className="flex flex-wrap items-start gap-3">
                    <button onClick={() => router.push('/contracts')} className="p-1.5 rounded hover:bg-slate-100"><ArrowLeft className="w-5 h-5" /></button>
                    <div className="flex-1 min-w-0">
                        <p className="text-xs font-mono text-slate-500 break-words">{c.contract_no} · {CONTRACT_TYPES[c.type] ?? c.type}{c.template ? ` · ${c.template.name}` : ''}</p>
                        <h1 className="text-lg sm:text-xl font-bold text-slate-900 break-words">{c.title}</h1>
                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600 mt-1">
                            {party && <span>Taraf: {c.customer ? <span className="font-medium">{party}</span> : acc ? <Link href={`/accounting/accounts/${acc.id}`} className="font-medium text-blue-700 hover:underline">{acc.name}</Link> : party}</span>}
                            {!party && c.counterparty && <span>Taraf: <span className="font-medium">{c.counterparty}</span></span>}
                            {c.unit && <span>Daire: {unitLabel(c.unit)}</span>}
                            <span>Tarih: {dateTR(c.contract_date)}</span>
                            {c.signed_at && <span>İmza: {dateTR(c.signed_at)}</span>}
                            {Number(c.total_value) > 0 && <span>Bedel: <b className="font-mono">{tl(c.total_value)}</b></span>}
                        </div>
                    </div>
                    <div className="flex items-center gap-2">
                        <select value={c.status} onChange={e => setStatus(e.target.value)} disabled={busy} className={`h-8 px-2 text-sm rounded-md border ${st?.cls ?? ''}`}>
                            {Object.entries(CONTRACT_STATUS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
                        </select>
                    </div>
                </div>
                <div className="flex flex-wrap gap-2 mt-4">
                    <button onClick={() => downloadFile(`/contracts/${id}/pdf`, `${fname}.pdf`).catch(() => toast.error('PDF oluşturulamadı.'))} className="px-3 py-1.5 text-sm rounded-md bg-slate-900 text-white flex items-center gap-1.5"><Download className="w-4 h-4" /> PDF</button>
                    <button onClick={() => downloadFile(`/contracts/${id}/word`, `${fname}.doc`).catch(() => toast.error('Word dosyası oluşturulamadı.'))} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><FileText className="w-4 h-4" /> Word</button>
                    <button onClick={() => downloadFile(`/contracts/${id}/pdf`, `${fname}.pdf`, true).catch(() => {})} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Printer className="w-4 h-4" /> Yazdır</button>
                    <button onClick={() => { setTab('text'); setDraft(c.body || ''); setEditing(true); }} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Pencil className="w-4 h-4" /> Metni düzenle</button>
                    {c.template_id && <Link href={`/contracts/${id}/edit`} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><FilePen className="w-4 h-4" /> Bilgileri düzenle</Link>}
                    <Link href={`/contracts/new?from=${id}`} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Copy className="w-4 h-4" /> Benzerini oluştur</Link>
                    <input ref={fileRef} type="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" hidden onChange={e => { const f = e.target.files?.[0]; if (f) upload(f); e.target.value = ''; }} />
                    {docUrl
                        ? <a href={docUrl} target="_blank" rel="noreferrer" className="px-3 py-1.5 text-sm rounded-md border border-emerald-300 bg-emerald-50 text-emerald-800 flex items-center gap-1.5"><Paperclip className="w-4 h-4" /> İmzalı belge</a>
                        : <button onClick={() => fileRef.current?.click()} className="px-3 py-1.5 text-sm rounded-md border bg-white flex items-center gap-1.5"><Upload className="w-4 h-4" /> İmzalı taramayı yükle</button>}
                    <button onClick={remove} className="px-3 py-1.5 text-sm rounded-md border border-red-200 text-red-600 bg-white flex items-center gap-1.5 ml-auto"><Trash2 className="w-4 h-4" /> Sil</button>
                </div>
            </div>

            <div className="flex flex-wrap gap-1.5">
                {([['text', 'Sözleşme metni'], ['plan', `Ödeme planı (${c.installments?.length ?? 0})`], ['revisions', `Revizyonlar (${c.revision_count ?? 0})`]] as [Tab, string][]).map(([k, l]) => (
                    <button key={k} onClick={() => setTab(k)} className={`text-xs px-3 py-1.5 rounded-md border ${tab === k ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600'}`}>{l}</button>
                ))}
            </div>

            {tab === 'text' && (editing ? (
                <div className="space-y-2">
                    <div className="flex flex-wrap items-center justify-between gap-2 bg-blue-50 border border-blue-200 rounded-lg px-3 py-2 text-sm">
                        <span>Metni doğrudan düzenliyorsunuz. Önceki metin revizyon olarak saklanır.</span>
                        <div className="flex gap-2">
                            <button onClick={() => setEditing(false)} className="px-3 py-1 rounded border bg-white flex items-center gap-1"><X className="w-4 h-4" /> Vazgeç</button>
                            <button disabled={busy} onClick={saveBody} className="px-3 py-1 rounded bg-slate-900 text-white flex items-center gap-1"><Save className="w-4 h-4" /> Kaydet</button>
                        </div>
                    </div>
                    <RichTextEditor ref={ed} value={draft} onChange={setDraft} />
                </div>
            ) : <ContractPaper html={c.body || '<p style="color:#94a3b8">Bu sözleşme şablonsuz oluşturulmuş; metni yok. “Metni düzenle” ile yazabilir veya imzalı belgeyi yükleyebilirsiniz.</p>'} />)}

            {tab === 'plan' && (
                <div className="bg-white border rounded-xl overflow-x-auto">
                    {(c.installments || []).length === 0 ? <p className="p-8 text-center text-sm text-slate-500">Ödeme planı yok.</p> : (
                        <table className="w-full min-w-[720px] text-sm">
                            <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">#</th><th className="text-left">Açıklama</th><th className="text-left">Vade</th><th className="text-left">Şekil</th><th className="text-right">Tutar</th><th className="text-right">Ödenen</th><th className="text-left pl-4">Durum</th></tr></thead>
                            <tbody>{c.installments.map((i: any) => (
                                <tr key={i.id} className="border-t">
                                    <td className="py-2 pl-4">{i.installment_no}</td><td>{i.description}</td><td>{dateTR(i.due_date)}</td>
                                    <td className="text-xs">{PLAN_METHODS[i.notes] ?? ({ cash: 'Nakit', bank: 'Banka', check: 'Çek', apartment: 'Daire', other: 'Diğer' } as any)[i.payment_type]}</td>
                                    <td className="text-right font-mono">{tl(i.amount)}</td><td className="text-right font-mono">{Number(i.paid_amount) ? tl(i.paid_amount) : '—'}</td>
                                    <td className={`pl-4 text-xs ${i.status === 'paid' ? 'text-emerald-700' : i.status !== 'cancelled' && i.due_date < todayISO() ? 'text-red-600' : ''}`}>{i.status !== 'paid' && i.status !== 'cancelled' && i.due_date < todayISO() ? 'Gecikmiş' : INST_STATUS[i.status] ?? i.status}</td>
                                </tr>
                            ))}
                                <tr className="border-t-2 font-semibold"><td className="py-2 pl-4" colSpan={4}>Toplam</td>
                                    <td className="text-right font-mono">{tl(c.installments.reduce((s: number, i: any) => s + Number(i.amount), 0))}</td><td className="text-right font-mono">{tl(c.paid_amount ?? 0)}</td><td /></tr>
                            </tbody>
                        </table>
                    )}
                    <div className="px-4 py-2.5 border-t text-xs flex flex-wrap gap-4">
                        <Link href={`/accounting/contracts?id=${id}`} className="text-blue-700 hover:underline flex items-center gap-1"><Wallet className="w-3.5 h-3.5" /> Tahsil et / öde, faturala, taksit ekle →</Link>
                        {acc && <Link href={`/accounting/accounts/${acc.id}`} className="text-blue-700 hover:underline">Cari kartına git →</Link>}
                    </div>
                </div>
            )}

            {tab === 'revisions' && (
                <div className="bg-white border rounded-xl">
                    {revs === null ? <div className="p-8 flex justify-center"><Loader2 className="w-5 h-5 animate-spin" /></div> : revs.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">Henüz revizyon yok. Metin her düzenlendiğinde önceki hali burada saklanır.</p> : (
                        <ul className="divide-y">{revs.map(r => (
                            <li key={r.id} className="px-3 sm:px-4 py-2.5 flex flex-wrap items-center gap-2 sm:gap-3 text-sm">
                                <History className="w-4 h-4 text-slate-400 shrink-0" />
                                <span className="flex-1 min-w-0">{r.note || 'Önceki metin'}<span className="block text-xs text-slate-500">{new Date(r.created_at).toLocaleString('tr-TR')} · {r.creator?.name ?? '—'}</span></span>
                                <button onClick={() => setRevView(r)} className="text-xs px-2.5 py-1 border rounded-md">Görüntüle</button>
                                <button onClick={() => confirm('Bu revizyon geri yüklensin mi? Mevcut metin de revizyon olarak saklanır.') && run(() => api.post(`/contracts/${id}/revisions/${r.id}/restore`))}
                                    className="text-xs px-2.5 py-1 border rounded-md flex items-center gap-1"><RotateCcw className="w-3 h-3" /> Geri yükle</button>
                            </li>
                        ))}</ul>
                    )}
                </div>
            )}

            {revView && (
                <div className="fixed inset-0 z-[500] bg-black/50 flex items-start justify-center p-2 sm:p-4 overflow-y-auto" onClick={() => setRevView(null)}>
                    <div className="w-full max-w-[900px] my-6" onClick={e => e.stopPropagation()}>
                        <div className="flex justify-between items-center gap-2 bg-white rounded-t-xl px-4 py-2 text-sm"><span className="min-w-0 break-words">{revView.note} · {new Date(revView.created_at).toLocaleString('tr-TR')}</span><button onClick={() => setRevView(null)}><X className="w-5 h-5" /></button></div>
                        <ContractPaper html={revView.body} className="rounded-t-none" />
                    </div>
                </div>
            )}
        </div>
    );
}
