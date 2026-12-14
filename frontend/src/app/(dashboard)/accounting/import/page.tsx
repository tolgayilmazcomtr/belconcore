'use client';

import React, { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { FinanceAccountSelect } from '@/components/accounting/AccountingSelects';
import { apiError } from '@/lib/contracts';
import { dateTR, tl } from '@/lib/accounting';
import { AlertTriangle, CheckCircle2, FileSpreadsheet, Link2, Loader2, RotateCcw, Upload, XCircle } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

const KIND: Record<string, string> = {
    partner_in: 'Ortak para koydu', partner_out: 'Ortak para çekti', receipt: 'Tahsilat fişi', payment: 'Ödeme fişi (cari borçlanır)',
    service_expense: 'Gider faturası + ödeme', expense: 'Kasa gideri', income: 'Kasa geliri', sale: 'Satış bedeli (cariye borç)', opening_credit: 'Açık borç (cariye alacak)',
};

export default function AccountingImportPage() {
    const { activeProject } = useProjectStore();
    const [sheets, setSheets] = useState<Record<string, any[][]> | null>(null);
    const [url, setUrl] = useState('');
    const [sourceName, setSourceName] = useState('');
    const [roles, setRoles] = useState<Record<string, string>>({});
    const [fa, setFa] = useState<number | ''>('');
    const [plan, setPlan] = useState<any>(null);
    const [busy, setBusy] = useState(false);
    const [batches, setBatches] = useState<any[]>([]);
    const [showOps, setShowOps] = useState(false);

    const loadBatches = useCallback(() => { api.get('/accounting/import/batches').then(r => setBatches(r.data.data || [])).catch(() => {}); }, []);
    useEffect(() => { if (activeProject) loadBatches(); }, [activeProject, loadBatches]);

    const body = (extra: any = {}) => ({ ...(sheets ? { sheets } : { url }), roles, finance_account_id: fa || null, source_name: sourceName || url || null, ...extra });

    const preview = async (r = roles) => {
        if (!sheets && !url.trim()) { toast.error('Excel dosyası seçin veya Sheet bağlantısı girin.'); return; }
        setBusy(true);
        try { const res = await api.post('/accounting/import/preview', { ...body(), roles: r }); setPlan(res.data.data); }
        catch (e) { toast.error(apiError(e, 'Okunamadı.')); setPlan(null); } finally { setBusy(false); }
    };

    const onFile = async (f: File) => {
        setBusy(true);
        try {
            const XLSX = await import('xlsx');
            const wb = XLSX.read(await f.arrayBuffer());
            const out: Record<string, any[][]> = {};
            for (const name of wb.SheetNames) {
                const rows = XLSX.utils.sheet_to_json(wb.Sheets[name], { header: 1, raw: false, defval: '' }) as any[][];
                out[name] = rows.filter(r => r.some(c => String(c ?? '').trim() !== ''));   // boş satırlar gönderilmez
            }
            setSheets(out); setSourceName(f.name); setUrl(''); setPlan(null); setRoles({});
            toast.success(`${wb.SheetNames.length} sekme okundu: ${wb.SheetNames.join(', ')}`);
        } catch { toast.error('Dosya okunamadı. .xlsx biçiminde olmalı.'); } finally { setBusy(false); }
    };

    const run = async () => {
        if (!confirm(`“${activeProject?.name}” projesine aktarılsın mı? Kasa, cari, ortak ve fiş kayıtları oluşturulacak. İstediğinizde geri alabilirsiniz.`)) return;
        setBusy(true);
        try { await api.post('/accounting/import', body()); toast.success('Aktarım tamamlandı.'); setPlan(null); loadBatches(); }
        catch (e) { toast.error(apiError(e, 'Aktarılamadı.')); } finally { setBusy(false); }
    };
    const revert = async (b: any) => {
        if (!confirm('Bu aktarım geri alınsın mı? Aktarımın oluşturduğu tüm kayıtlar silinir.')) return;
        try { const r = await api.post(`/accounting/import/batches/${b.id}/revert`); toast.success(r.data.message); loadBatches(); }
        catch (e) { toast.error(apiError(e)); }
    };

    if (!activeProject) return <div className="p-10 text-center text-sm text-slate-500">Lütfen bir proje seçin.</div>;

    return (
        <div className="max-w-[1300px] mx-auto w-full px-4 pt-5 pb-10 space-y-4">
            <div>
                <h1 className="text-2xl font-bold">Muhasebe aktarımı (Sheet / Excel)</h1>
                <p className="text-sm text-slate-500">GİDER, GELİR, ALACAKLAR, BORÇLAR ve DASHBOARD sekmeli muhasebe dosyasını <b>{activeProject.name}</b> projesine aktarır. Önizleme hiçbir şey kaydetmez; Sheet'teki toplamlarla karşılaştırma tutmazsa aktarım yapılmaz.</p>
            </div>

            <section className="bg-white border rounded-xl p-4 grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div className="space-y-2">
                    <p className="text-sm font-semibold flex items-center gap-1.5"><FileSpreadsheet className="w-4 h-4" /> 1. Dosyayı seçin</p>
                    <label className="flex items-center justify-center gap-2 border-2 border-dashed rounded-lg p-5 text-sm text-slate-600 cursor-pointer hover:bg-slate-50">
                        <Upload className="w-4 h-4" /> {sourceName && sheets ? sourceName : 'Excel (.xlsx) seçin — Google Sheets: Dosya › İndir › Microsoft Excel'}
                        <input type="file" accept=".xlsx,.xls" hidden onChange={e => { const f = e.target.files?.[0]; if (f) onFile(f); e.target.value = ''; }} />
                    </label>
                    <div className="flex items-center gap-2 text-xs text-slate-400"><span className="flex-1 h-px bg-slate-200" />veya<span className="flex-1 h-px bg-slate-200" /></div>
                    <div className="flex gap-2"><div className="relative flex-1"><Link2 className="w-4 h-4 absolute left-2.5 top-2.5 text-slate-400" />
                        <input value={url} onChange={e => { setUrl(e.target.value); setSheets(null); }} placeholder="Google Sheet bağlantısı (bağlantıya sahip herkes görüntüleyebilir)" className="w-full h-9 pl-8 pr-2 border rounded-md text-sm" /></div></div>
                </div>
                <div className="space-y-2">
                    <p className="text-sm font-semibold">2. Kasa</p>
                    <FinanceAccountSelect value={fa} onChange={setFa} emptyLabel="“Merkez Kasa” (yoksa oluşturulur)" className="w-full h-9 border rounded-md px-2 text-sm" />
                    <p className="text-xs text-slate-500">Sheet'teki tüm giriş ve çıkışlar bu kasaya işlenir.</p>
                    <button disabled={busy} onClick={() => preview()} className="w-full h-9 rounded-md bg-slate-900 text-white text-sm flex items-center justify-center gap-2">{busy && <Loader2 className="w-4 h-4 animate-spin" />} Önizle ve kontrol et</button>
                </div>
            </section>

            {plan && <>
                <section className="bg-white border rounded-xl p-4 space-y-3">
                    <p className="text-sm font-semibold">3. Kontroller <span className="font-normal text-slate-500">— {plan.counts.gider} gider, {plan.counts.gelir} gelir, {plan.counts.alacaklar} alacak, {plan.counts.borclar} borç satırı</span></p>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-1.5">
                        {plan.checks.map((c: any) => (
                            <div key={c.label} className={`flex items-center gap-2 text-sm rounded-md px-3 py-1.5 ${c.ok ? 'bg-emerald-50' : 'bg-red-50'}`}>
                                {c.ok ? <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0" /> : <XCircle className="w-4 h-4 text-red-600 shrink-0" />}
                                <span className="flex-1 min-w-0 truncate">{c.label}</span>
                                <span className="font-mono text-xs whitespace-nowrap">{c.expected === null ? '—' : tl(c.expected)}{!c.ok && <> · bulunan {tl(c.actual)}</>}</span>
                            </div>
                        ))}
                    </div>
                    {plan.warnings.map((w: string) => <p key={w} className="text-xs bg-amber-50 border border-amber-200 text-amber-800 rounded-md px-3 py-2 flex gap-1.5"><AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />{w}</p>)}
                </section>

                <section className="bg-white border rounded-xl">
                    <div className="p-4 border-b"><p className="text-sm font-semibold">4. Kişi ve kalemlerin rolü</p>
                        <p className="text-xs text-slate-500">Öneriler Sheet'e göre yapıldı. Yanlışsa değiştirin; kontroller yeniden hesaplanır.</p></div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm min-w-[640px]">
                            <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Ad</th><th className="text-right">Gelir</th><th className="text-right">Gider</th><th className="text-right">Alacak / borç</th><th className="text-left pl-4">Rol</th><th className="text-left pr-4">Kayıt</th></tr></thead>
                            <tbody>{plan.names.map((x: any) => (
                                <tr key={x.key} className="border-t">
                                    <td className="py-1.5 pl-4 font-medium">{x.name}</td>
                                    <td className="text-right font-mono text-xs">{x.gelir ? tl(x.gelir, 0) : ''}</td>
                                    <td className="text-right font-mono text-xs">{x.gider ? tl(x.gider, 0) : ''}</td>
                                    <td className="text-right font-mono text-xs">{x.alacak ? tl(x.alacak, 0) : x.borc ? `-${tl(x.borc, 0)}` : ''}</td>
                                    <td className="pl-4"><select value={x.role} onChange={e => { const r = { ...roles, [x.name]: e.target.value }; setRoles(r); preview(r); }} className="h-8 border rounded-md px-1.5 text-xs">
                                        {Object.entries(plan.roles).map(([k, l]) => <option key={k} value={k}>{l as string}</option>)}</select></td>
                                    <td className="pr-4 text-xs text-slate-500">{x.existing ? 'Mevcut kayıt kullanılır' : ['expense', 'income'].includes(x.role) ? 'Cari açılmaz' : 'Yeni oluşturulur'}</td>
                                </tr>
                            ))}</tbody>
                        </table>
                    </div>
                </section>

                <section className="bg-white border rounded-xl">
                    <button onClick={() => setShowOps(s => !s)} className="w-full text-left p-4 text-sm font-semibold">5. Oluşturulacak kayıtlar ({plan.operations.length}) {showOps ? '▲' : '▼'}</button>
                    {showOps && <div className="overflow-x-auto border-t"><table className="w-full text-sm min-w-[720px]">
                        <thead className="text-[11px] uppercase text-slate-500 bg-slate-50"><tr><th className="text-left py-2 pl-4">Tarih</th><th className="text-left">Sekme</th><th className="text-left">Ad</th><th className="text-left">İşlem</th><th className="text-left">Etiket</th><th className="text-right pr-4">Tutar</th></tr></thead>
                        <tbody>{plan.operations.map((o: any) => (
                            <tr key={o.key + o.kind} className="border-t"><td className="py-1.5 pl-4 whitespace-nowrap">{dateTR(o.date)}</td><td className="text-xs">{o.sheet} #{o.no ?? o.row}</td><td>{o.name}</td>
                                <td className="text-xs">{KIND[o.kind] ?? o.kind}</td><td className="text-xs text-slate-500">{o.etiket}</td>
                                <td className={`text-right font-mono pr-4 ${o.cash > 0 ? 'text-emerald-700' : o.cash < 0 ? 'text-red-600' : ''}`}>{tl(o.amount)}</td></tr>
                        ))}</tbody></table></div>}
                </section>

                <div className="flex justify-end">
                    <button disabled={busy || !plan.ok} onClick={run} className="px-5 py-2.5 rounded-md bg-emerald-600 text-white text-sm disabled:opacity-40">{plan.ok ? `${activeProject.name} projesine aktar` : 'Kontroller tutmadan aktarılamaz'}</button>
                </div>
            </>}

            {batches.length > 0 && (
                <section className="bg-white border rounded-xl">
                    <p className="p-4 text-sm font-semibold border-b">Geçmiş aktarımlar</p>
                    <ul className="divide-y">{batches.map(b => (
                        <li key={b.id} className="px-4 py-2.5 flex flex-wrap items-center gap-3 text-sm">
                            <span className="flex-1 min-w-[200px]">{b.source_name || 'Aktarım'} <span className="block text-xs text-slate-500">{new Date(b.created_at).toLocaleString('tr-TR')} · {b.creator?.name} · {b.records_count} kayıt{b.summary?.kasa_after !== undefined ? ` · kasa ${tl(b.summary.kasa_after)}` : ''}</span></span>
                            {b.reverted_at ? <span className="text-xs text-slate-500">Geri alındı</span> :
                                <button onClick={() => revert(b)} className="text-xs px-2.5 py-1 border rounded-md flex items-center gap-1 text-red-600 border-red-200"><RotateCcw className="w-3 h-3" /> Geri al</button>}
                        </li>
                    ))}</ul>
                </section>
            )}
        </div>
    );
}
