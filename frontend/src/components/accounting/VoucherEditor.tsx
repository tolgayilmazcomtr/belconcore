'use client';

import React, { useEffect, useMemo, useState } from 'react';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { AccountPicker } from '@/components/accounting/AccountPicker';
import { FinanceAccountSelect, useAccountingLists } from '@/components/accounting/AccountingSelects';
import { TagInput } from '@/components/accounting/TagInput';
import { VOUCHER_METHODS, balanceText, dateTR, num, tl, todayISO } from '@/lib/accounting';
import { ArrowLeft, Loader2, Trash2, Save, Banknote, Landmark, CreditCard, FileSignature, ScrollText, Repeat, Home, Info } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

type Method = 'cash' | 'bank' | 'credit_card' | 'check' | 'note' | 'endorse' | 'barter';
interface Line {
    method: Method; amount: string; finance_account_id: number | ''; check_no: string; bank_name: string; due_date: string;
    check_id: number | ''; unit_id: number | ''; create_invoice: boolean; kdv_rate: number; description: string;
}
const newLine = (method: Method, accounts: any[]): Line => ({
    method, amount: '', check_no: '', bank_name: '', due_date: '', check_id: '', unit_id: '', create_invoice: false, kdv_rate: 1, description: '',
    finance_account_id: method === 'cash' ? (accounts.find(a => a.type === 'cash')?.id ?? '') : ['bank', 'credit_card'].includes(method) ? (accounts.find(a => a.type === 'bank')?.id ?? '') : '',
});

const METHOD_ICON: Record<Method, React.ReactNode> = {
    cash: <Banknote className="w-4 h-4" />, bank: <Landmark className="w-4 h-4" />, credit_card: <CreditCard className="w-4 h-4" />,
    check: <FileSignature className="w-4 h-4" />, note: <ScrollText className="w-4 h-4" />, endorse: <Repeat className="w-4 h-4" />, barter: <Home className="w-4 h-4" />,
};

type AllocMode = 'auto' | 'manual' | 'none';

export function VoucherEditor({ voucherId, initialDirection = 'payment', initialAccountId, initialInvoiceId }: {
    voucherId?: number; initialDirection?: 'receipt' | 'payment'; initialAccountId?: number; initialInvoiceId?: number;
}) {
    const router = useRouter();
    const { activeProject } = useProjectStore();
    const { accounts: finAccounts } = useAccountingLists();
    const [direction, setDirection] = useState<'receipt' | 'payment'>(initialDirection);
    const [accountId, setAccountId] = useState<number | null>(initialAccountId ?? null);
    const [account, setAccount] = useState<any>(null);
    const [date, setDate] = useState(todayISO());
    const [description, setDescription] = useState('');
    const [tags, setTags] = useState<string[]>([]);
    const [lines, setLines] = useState<Line[]>([]);
    const [openInvoices, setOpenInvoices] = useState<any[]>([]);
    const [allocMode, setAllocMode] = useState<AllocMode>(initialInvoiceId ? 'manual' : 'auto');
    const [alloc, setAlloc] = useState<Record<number, string>>({});
    const [portfolio, setPortfolio] = useState<any[]>([]);
    const [units, setUnits] = useState<any[]>([]);
    const [saving, setSaving] = useState(false);
    const [loading, setLoading] = useState(!!voucherId);
    const receipt = direction === 'receipt';

    // Düzenlemede fişi yükle
    useEffect(() => {
        if (!voucherId) return;
        let alive = true;
        api.get(`/accounting/vouchers/${voucherId}`).then(r => {
            if (!alive) return;
            const v = r.data.data;
            setDirection(v.direction); setAccountId(v.accounting_account_id); setDate(v.date.slice(0, 10)); setDescription(v.description ?? ''); setTags(v.tags ?? []);
            setLines(v.lines.map((l: any) => ({
                method: l.method, amount: String(l.amount), finance_account_id: l.finance_account_id ?? '', check_no: l.check_no ?? '', bank_name: l.bank_name ?? '',
                due_date: l.due_date?.slice(0, 10) ?? '', check_id: l.method === 'endorse' ? l.check_id : '', unit_id: l.unit_id ?? '',
                create_invoice: !!l.create_invoice, kdv_rate: Number(l.kdv_rate ?? 1), description: l.description ?? '',
            })));
            const settle = v.allocations.filter((a: any) => a.role === 'settle' && a.invoice_id);
            if (settle.length) { setAllocMode('manual'); setAlloc(Object.fromEntries(settle.map((a: any) => [a.invoice_id, String(a.amount)]))); } else setAllocMode('none');
        }).catch(() => toast.error('Fiş yüklenemedi.')).finally(() => setLoading(false));
        return () => { alive = false; };
    }, [voucherId]);

    // Varsayılan ilk satır
    useEffect(() => {
        if (!voucherId && lines.length === 0 && finAccounts.length) setLines([newLine('bank', finAccounts)]);
    }, [finAccounts, voucherId, lines.length]);

    // Carinin açık faturaları
    useEffect(() => {
        if (!accountId) { setOpenInvoices([]); return; }
        let alive = true;
        api.get(`/accounting/accounts/${accountId}/card`).then(r => {
            if (!alive) return;
            setAccount(r.data.data.account ? { ...r.data.data.account, summary: r.data.data.summary } : null);
            const type = receipt ? 'sales' : 'purchase';
            const list = (r.data.data.open_invoices ?? []).filter((i: any) => i.type === type);
            setOpenInvoices(list);
            if (initialInvoiceId && !voucherId) {
                const inv = list.find((i: any) => i.id === initialInvoiceId);
                if (inv) {
                    setAlloc({ [inv.id]: String(inv.remaining) });
                    setLines(ls => ls.length === 1 && !ls[0].amount ? [{ ...ls[0], amount: String(inv.remaining) }] : ls);
                }
            }
        }).catch(() => {});
        return () => { alive = false; };
    }, [accountId, receipt, initialInvoiceId, voucherId]);

    useEffect(() => {
        if (!activeProject || receipt) return;
        api.get('/accounting/vouchers/portfolio-checks').then(r => setPortfolio(r.data.data || [])).catch(() => {});
        api.get('/units').then(r => setUnits((Array.isArray(r.data) ? r.data : r.data.data || []))).catch(() => {});
    }, [activeProject, receipt]);

    const setLine = (i: number, p: Partial<Line>) => setLines(ls => ls.map((l, j) => (j === i ? { ...l, ...p } : l)));
    const total = useMemo(() => lines.reduce((a, l) => a + num(l.amount), 0), [lines]);
    const allocated = useMemo(() => Object.values(alloc).reduce((a, v) => a + num(v), 0), [alloc]);
    const usedChecks = new Set(lines.filter(l => l.method === 'endorse').map(l => l.check_id));

    // Otomatik dağıtım önizlemesi (en eski vadeden)
    const autoPreview = useMemo(() => {
        let left = total;
        return openInvoices.map(i => { const a = Math.min(left, Number(i.remaining)); left -= a; return { id: i.id, amount: Math.max(0, a) }; });
    }, [openInvoices, total]);
    const effectiveAllocated = allocMode === 'auto' ? autoPreview.reduce((a, x) => a + x.amount, 0) : allocMode === 'manual' ? allocated : 0;

    const save = async () => {
        if (!accountId) { toast.error('Cari seçin.'); return; }
        if (!lines.length) { toast.error('En az bir ödeme satırı ekleyin.'); return; }
        if (allocMode === 'manual' && allocated > total + 0.009) { toast.error('Dağıtılan tutar fiş toplamını aşıyor.'); return; }
        setSaving(true);
        const body: any = {
            accounting_account_id: accountId, direction, date, description: description || null, tags,
            lines: lines.map(l => ({
                method: l.method, amount: num(l.amount), finance_account_id: l.finance_account_id || null,
                check_no: l.check_no || null, bank_name: l.bank_name || null, due_date: l.due_date || null,
                check_id: l.check_id || null, unit_id: l.unit_id || null, create_invoice: l.create_invoice, kdv_rate: l.kdv_rate, description: l.description || null,
            })),
            auto_allocate: allocMode === 'auto',
            allocations: allocMode === 'manual' ? Object.entries(alloc).filter(([, v]) => num(v) > 0).map(([id, v]) => ({ invoice_id: Number(id), amount: num(v) })) : undefined,
        };
        try {
            const r = voucherId ? await api.put(`/accounting/vouchers/${voucherId}`, body) : await api.post('/accounting/vouchers', body);
            toast.success(r.data.message);
            if (activeProject) useAccountingLists.getState().load(activeProject.id, true);
            router.push(`/accounting/vouchers/${r.data.data.id}`);
        } catch (e: any) {
            const errs = e?.response?.data?.errors;
            toast.error(errs ? String(Object.values(errs)[0]) : e?.response?.data?.message || 'Kaydedilemedi.');
        } finally { setSaving(false); }
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;
    if (loading) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;

    const inp = 'w-full h-9 text-sm border border-slate-200 rounded-md px-2 bg-white focus:outline-none focus:ring-1 focus:ring-blue-400';
    const L = ({ children }: { children: React.ReactNode }) => <span className="text-[11px] font-medium text-slate-500">{children}</span>;
    const methods: Method[] = receipt ? ['cash', 'bank', 'credit_card', 'check', 'note'] : ['cash', 'bank', 'credit_card', 'check', 'note', 'endorse', 'barter'];
    const bal = account?.summary ? balanceText(account.summary.balance) : null;

    return (
        <div className="max-w-[1300px] mx-auto w-full px-3 sm:px-4 pt-5 space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <button onClick={() => router.back()} className="p-1.5 rounded hover:bg-white"><ArrowLeft className="w-5 h-5" /></button>
                <h1 className="text-xl font-bold text-slate-900">{voucherId ? 'Fişi düzenle' : receipt ? 'Tahsilat fişi' : 'Ödeme fişi'}</h1>
                {!voucherId && (
                    <div className="ml-auto flex flex-wrap rounded-md border border-slate-200 bg-white p-0.5 text-xs">
                        {(['receipt', 'payment'] as const).map(d => (
                            <button key={d} onClick={() => { setDirection(d); setAlloc({}); setLines(ls => ls.filter(l => d === 'payment' || !['endorse', 'barter'].includes(l.method))); }}
                                className={`px-3 py-1.5 rounded ${direction === d ? (d === 'receipt' ? 'bg-emerald-600 text-white' : 'bg-red-600 text-white') : 'text-slate-600'}`}>
                                {d === 'receipt' ? 'Tahsilat (cariden para al)' : 'Ödeme (cariye öde)'}
                            </button>
                        ))}
                    </div>
                )}
            </div>

            <section className="bg-white rounded-xl border border-slate-200 shadow-sm p-4 grid grid-cols-1 md:grid-cols-6 gap-3">
                <label className="space-y-1 md:col-span-2"><L>{receipt ? 'Ödeyen cari' : 'Ödenen cari'} *</L><AccountPicker value={accountId} onChange={id => { setAccountId(id); setAlloc({}); }} /></label>
                <label className="space-y-1"><L>Tarih *</L><input type="date" className={inp} value={date} onChange={e => setDate(e.target.value)} /></label>
                <label className="space-y-1 md:col-span-3"><L>Açıklama</L><input className={inp} value={description} onChange={e => setDescription(e.target.value)} placeholder={receipt ? 'ör. Daire 12 2. taksit' : 'ör. Kaba inşaat 3. hakediş ödemesi'} /></label>
                <label className="space-y-1 md:col-span-3"><L>Etiketler</L><TagInput value={tags} onChange={setTags} /></label>
                {account?.summary && (
                    <div className="md:col-span-3 flex flex-wrap items-center gap-4 text-sm bg-slate-50 rounded-lg px-3 py-2">
                        <span>Bakiye: <b className={bal?.cls}>{bal?.text}</b></span>
                        {account.summary.overdue !== 0 && <span className="text-red-600">Vadesi geçmiş: {tl(Math.abs(account.summary.overdue))}</span>}
                        <span className="text-slate-500">{openInvoices.length} açık {receipt ? 'satış' : 'alış'} faturası</span>
                    </div>
                )}
            </section>

            {/* Ödeme satırları */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
                <div className="flex flex-wrap items-center gap-2 px-4 py-3 border-b">
                    <h2 className="text-sm font-semibold mr-auto">{receipt ? 'Tahsilat şekilleri' : 'Ödeme şekilleri'}</h2>
                    {methods.map(m => (
                        <button key={m} onClick={() => setLines(ls => [...ls, newLine(m, finAccounts)])} className="text-xs px-2.5 py-1.5 rounded-md border bg-white hover:bg-slate-50 flex items-center gap-1.5">
                            {METHOD_ICON[m]} + {VOUCHER_METHODS[m]}
                        </button>
                    ))}
                </div>
                <div className="divide-y">
                    {lines.length === 0 && <p className="p-6 text-center text-sm text-slate-500">Yukarıdan ödeme şekli ekleyin. Bir fişte birden fazla şekil kullanılabilir (ör. daire + çek + nakit).</p>}
                    {lines.map((l, i) => (
                        <div key={i} className="p-4 grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                            <div className="md:col-span-2 flex items-center gap-2 text-sm font-medium text-slate-700 h-9">{METHOD_ICON[l.method]} {VOUCHER_METHODS[l.method]}</div>

                            {['cash', 'bank', 'credit_card'].includes(l.method) && (
                                <label className="space-y-1 md:col-span-4"><L>{l.method === 'cash' ? 'Kasa' : 'Banka hesabı'}</L>
                                    <FinanceAccountSelect value={l.finance_account_id} onChange={v => setLine(i, { finance_account_id: v })} className="w-full h-9 text-sm" emptyLabel="Seçin…" /></label>
                            )}

                            {['check', 'note'].includes(l.method) && (<>
                                <label className="space-y-1 md:col-span-2"><L>{l.method === 'note' ? 'Senet no' : 'Çek no'}</L><input className={inp} value={l.check_no} onChange={e => setLine(i, { check_no: e.target.value })} /></label>
                                <label className="space-y-1 md:col-span-2"><L>Vade *</L><input type="date" className={inp} value={l.due_date} onChange={e => setLine(i, { due_date: e.target.value })} /></label>
                                {l.method === 'check' && <label className="space-y-1 md:col-span-2"><L>Banka</L><input className={inp} value={l.bank_name} onChange={e => setLine(i, { bank_name: e.target.value })} /></label>}
                                {!receipt && (
                                    <label className="space-y-1 md:col-span-2"><L>Ödeneceği hesap</L><FinanceAccountSelect value={l.finance_account_id} onChange={v => setLine(i, { finance_account_id: v })} className="w-full h-9 text-sm" emptyLabel="Vadede seçilir" /></label>
                                )}
                            </>)}

                            {l.method === 'endorse' && (
                                <label className="space-y-1 md:col-span-6"><L>Portföydeki müşteri çeki</L>
                                    <select className={inp} value={l.check_id} onChange={e => {
                                        const c = portfolio.find(x => x.id === Number(e.target.value));
                                        setLine(i, { check_id: c ? c.id : '', amount: c ? String(c.amount) : '' });
                                    }}>
                                        <option value="">Çek seçin…</option>
                                        {portfolio.filter(c => !usedChecks.has(c.id) || c.id === l.check_id).map(c => (
                                            <option key={c.id} value={c.id}>{c.check_no || `#${c.id}`} · {tl(c.amount)} · vade {dateTR(c.due_date)} · {c.counterparty || ''}</option>
                                        ))}
                                    </select>
                                    {portfolio.length === 0 && <span className="text-[11px] text-slate-400">Portföyde bekleyen müşteri çeki yok.</span>}
                                </label>
                            )}

                            {l.method === 'barter' && (<>
                                <label className="space-y-1 md:col-span-3"><L>Verilen daire</L>
                                    <select className={inp} value={l.unit_id} onChange={e => {
                                        const u = units.find(x => x.id === Number(e.target.value));
                                        setLine(i, { unit_id: u ? u.id : '', amount: l.amount || (u?.list_price ? String(u.list_price) : '') });
                                    }}>
                                        <option value="">Daire seçin…</option>
                                        {units.filter(u => u.status !== 'sold' || u.id === l.unit_id).map(u => (
                                            <option key={u.id} value={u.id}>{u.block?.name ? `${u.block.name} / ` : ''}No {u.unit_no} · {u.unit_type}{u.list_price ? ` · liste ${tl(u.list_price, 0)}` : ''} · {({ available: 'müsait', reserved: 'rezerve', not_for_sale: 'satışa kapalı' } as any)[u.status] ?? u.status}</option>
                                        ))}
                                    </select></label>
                                <label className="space-y-1 md:col-span-3 text-xs">
                                    <span className="flex items-center gap-2 h-5"><input type="checkbox" checked={l.create_invoice} onChange={e => setLine(i, { create_invoice: e.target.checked })} /> Satış faturası kes (KDV dahil tutar)</span>
                                    {l.create_invoice && (
                                        <select className={inp} value={l.kdv_rate} onChange={e => setLine(i, { kdv_rate: Number(e.target.value) })}>
                                            {[1, 10, 20, 0].map(r => <option key={r} value={r}>KDV %{r}</option>)}
                                        </select>
                                    )}
                                </label>
                            </>)}

                            <label className="space-y-1 md:col-span-2"><L>Tutar (₺)</L>
                                <input className={`${inp} text-right font-mono`} inputMode="decimal" value={l.amount} disabled={l.method === 'endorse'} onChange={e => setLine(i, { amount: e.target.value })} /></label>
                            <div className="md:col-span-12 flex items-center gap-2">
                                <input className="flex-1 min-w-0 h-8 text-xs border border-slate-200 rounded px-2" placeholder="Satır açıklaması (isteğe bağlı)" value={l.description} onChange={e => setLine(i, { description: e.target.value })} />
                                <button onClick={() => setLines(ls => ls.filter((_, j) => j !== i))} className="p-1.5 text-red-500"><Trash2 className="w-4 h-4" /></button>
                            </div>
                            {l.method === 'barter' && (
                                <p className="md:col-span-12 text-[11px] text-slate-500 flex items-center gap-1"><Info className="w-3.5 h-3.5" />
                                    Daire &quot;satıldı&quot; olur, cari adına bedeli daireyle ödenmiş satış sözleşmesi açılır ve tutar cariye olan borçtan düşer.{l.create_invoice ? ' Kesilen satış faturası bu fişle mahsup edilerek kapanır.' : ''}</p>
                            )}
                        </div>
                    ))}
                </div>
            </section>

            {/* Dağıtım */}
            <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
                <div className="flex flex-wrap items-center gap-2 px-4 py-3 border-b">
                    <h2 className="text-sm font-semibold mr-auto">Hangi faturalar kapansın?</h2>
                    <div className="flex flex-wrap rounded-md border border-slate-200 p-0.5 text-xs">
                        {([['auto', 'Otomatik (en eski vadeden)'], ['manual', 'Elle seç'], ['none', 'Dağıtma (avans)']] as [AllocMode, string][]).map(([m, lbl]) => (
                            <button key={m} onClick={() => setAllocMode(m)} className={`px-2.5 py-1 rounded ${allocMode === m ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>{lbl}</button>
                        ))}
                    </div>
                </div>
                {!accountId ? <p className="p-4 text-sm text-slate-500">Önce cari seçin.</p> : openInvoices.length === 0 ? (
                    <p className="p-4 text-sm text-slate-500">Carinin açık {receipt ? 'satış' : 'alış'} faturası yok. Tutar cariye avans olarak işlenir.</p>
                ) : allocMode === 'none' ? (
                    <p className="p-4 text-sm text-slate-500">Tutar faturalara dağıtılmaz; cari hesabına avans olarak işlenir.</p>
                ) : (
                    <div className="overflow-x-auto"><table className="w-full min-w-[620px] text-sm">
                        <thead className="text-[11px] uppercase text-slate-500"><tr className="border-b">
                            <th className="text-left py-2 pl-4">Fatura</th><th className="text-left">Tarih</th><th className="text-left">Vade</th><th className="text-right">Kalan</th><th className="text-right pr-4 w-44">Kapatılacak</th>
                        </tr></thead>
                        <tbody>{openInvoices.map(inv => {
                            const autoAmt = autoPreview.find(x => x.id === inv.id)?.amount ?? 0;
                            const overdue = inv.due_date && inv.due_date.slice(0, 10) < todayISO();
                            return (
                                <tr key={inv.id} className="border-b last:border-0">
                                    <td className="py-1.5 pl-4">{inv.invoice_no || `#${inv.id}`} <span className="text-xs text-slate-400">{inv.description}</span></td>
                                    <td>{dateTR(inv.date)}</td><td className={overdue ? 'text-red-600' : ''}>{dateTR(inv.due_date)}</td>
                                    <td className="text-right font-mono">{tl(inv.remaining)}</td>
                                    <td className="pr-4 text-right">
                                        {allocMode === 'auto' ? <span className="font-mono">{autoAmt > 0 ? tl(autoAmt) : '—'}</span> : (
                                            <div className="flex items-center justify-end gap-1">
                                                <button onClick={() => setAlloc(a => ({ ...a, [inv.id]: String(Math.min(Number(inv.remaining), Math.max(0, total - (allocated - num(a[inv.id] ?? ''))))) }))} className="text-[10px] px-1.5 py-0.5 border rounded text-slate-500">Tamamı</button>
                                                <input className="w-28 h-8 text-sm border rounded px-2 text-right font-mono" inputMode="decimal" value={alloc[inv.id] ?? ''} onChange={e => setAlloc(a => ({ ...a, [inv.id]: e.target.value }))} />
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}</tbody>
                    </table></div>
                )}
            </section>

            {/* Özet + kaydet: kaydırma alanının altına yapışık (fixed değil; kenar çubuğunun üstüne binmez, içeriği örtmez) */}
            <div className="sticky bottom-0 -mx-3 sm:-mx-4 bg-white/95 backdrop-blur border-t px-3 sm:px-4 py-3 flex flex-wrap items-center justify-end gap-x-4 gap-y-2 z-30 text-sm">
                <span>Fiş toplamı: <b className="font-mono">{tl(total)}</b></span>
                <span className="text-slate-600">Faturalara: <b className="font-mono">{tl(effectiveAllocated)}</b></span>
                {total - effectiveAllocated > 0.009 && <span className="text-amber-700">Avans: <b className="font-mono">{tl(total - effectiveAllocated)}</b></span>}
                {allocMode === 'manual' && allocated > total + 0.009 && <span className="text-red-600">Dağıtım fiş toplamını aşıyor</span>}
                <button onClick={() => router.back()} className="px-4 py-2 border rounded-md">Vazgeç</button>
                <button onClick={save} disabled={saving} className={`px-4 py-2 text-white rounded-md flex items-center gap-1.5 ${receipt ? 'bg-emerald-600' : 'bg-red-600'}`}>
                    {saving ? <Loader2 className="w-4 h-4 animate-spin" /> : <Save className="w-4 h-4" />} {receipt ? 'Tahsilatı kaydet' : 'Ödemeyi kaydet'}
                </button>
            </div>
        </div>
    );
}
