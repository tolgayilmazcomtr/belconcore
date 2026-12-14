'use client';

import React, { useEffect, useRef, useState } from 'react';
import * as XLSX from 'xlsx';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { FileSpreadsheet, Loader2, CheckCircle2, Sheet as SheetIcon, Upload } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { statusDef } from '@/lib/crm';

interface Report {
    dry_run: boolean;
    rows: number;
    unique_leads: number;
    duplicate_rows: number;
    leads_created: number;
    leads_updated: number;
    leads_unchanged: number;
    notes_added: number;
    notes_skipped: number;
    customers_created: number;
    customers_matched: number;
    matched_by: Record<string, number>;
    reapplied: number;
    status_counts: Record<string, number>;
    outcome_unknown_ratio: number;
    unknown_ratio: number;
    unknown_texts: Record<string, number>;
    errors: { lead_id: string; error: string }[];
    replace: boolean;
    deleted_leads: number;
    kept_with_offers: number;
    warnings: string[];
    notes_started_at: string | null;
    assumed_contacted: number;
    manual_rows: number;
    estimated_dates: number;
    skipped_test_leads: number;
}

type Source = { kind: 'sheet' } | { kind: 'csv'; name: string; csv: string };

interface SyncStatus {
    configured: boolean;
    project_id: number | null;
    project_name: string | null;
    is_current_project: boolean;
    last_check: string | null;
    last_sync: { at: string; ok: boolean; leads_created?: number; notes_added?: number; skipped_test_leads?: number; error?: string } | null;
    interval_minutes: number;
    scheduler_ok: boolean | null;
}

/**
 * Meta Lead Ads → Google Sheet aktarımı (Faz 2). Önce deneme raporu, sonra onayla gerçek aktarım.
 * Mükerrer kontrolü sunucuda: başvuru no → telefon → e-posta; mevcut lead'lere yalnızca eksik notlar eklenir.
 */
export function SheetImportModal({ onSuccess }: { onSuccess?: () => void }) {
    const [open, setOpen] = useState(false);
    const [source, setSource] = useState<Source>({ kind: 'sheet' });
    const [busy, setBusy] = useState(false);
    const [preview, setPreview] = useState<Report | null>(null);
    const [done, setDone] = useState<Report | null>(null);
    const [replace, setReplace] = useState(false);
    const [confirmText, setConfirmText] = useState('');
    const [sync, setSync] = useState<SyncStatus | null>(null);

    const [syncing, setSyncing] = useState(false);
    const loadSync = () => api.get('/leads/sheet-sync').then(r => setSync(r.data.data)).catch(() => setSync(null));

    useEffect(() => {
        if (!open) return;
        loadSync();
    }, [open, done]);

    /** Otomatik senkronu beklemeden çalıştırır, birkaç saniye sonra sonucu gösterir */
    const syncNow = async () => {
        setSyncing(true);
        try {
            const before = sync?.last_check;
            await api.post('/leads/sheet-sync/run');
            for (let i = 0; i < 20; i++) {
                await new Promise(r => setTimeout(r, 3000));
                const st: SyncStatus = (await api.get('/leads/sheet-sync')).data.data;
                setSync(st);
                if (st.last_check && st.last_check !== before) {
                    if (st.last_sync && !st.last_sync.ok) toast.error(`Senkron hatası: ${st.last_sync.error}`);
                    else if (st.last_sync && st.last_sync.at === st.last_check) toast.success(`Senkron tamam: ${st.last_sync.leads_created ?? 0} yeni lead, ${st.last_sync.notes_added ?? 0} not.`);
                    else toast.success('Senkron tamam: Sheet\'te yeni değişiklik yok.');
                    onSuccess?.();
                    break;
                }
            }
        } catch (e: unknown) {
            toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message || 'Senkron başlatılamadı.');
        } finally {
            setSyncing(false);
        }
    };
    const fileRef = useRef<HTMLInputElement>(null);

    const reset = () => {
        setPreview(null); setDone(null); setSource({ kind: 'sheet' }); setReplace(false); setConfirmText('');
        if (fileRef.current) fileRef.current.value = '';
    };

    const pickFile = async (file: File) => {
        setPreview(null); setDone(null);
        try {
            let csv: string;
            if (/\.csv$/i.test(file.name)) csv = await file.text();
            else {
                const wb = XLSX.read(await file.arrayBuffer());
                csv = XLSX.utils.sheet_to_csv(wb.Sheets[wb.SheetNames[0]]);
            }
            setSource({ kind: 'csv', name: file.name, csv });
        } catch {
            toast.error('Dosya okunamadı.');
        }
    };

    const [progress, setProgress] = useState<{ processed?: number; total?: number; phase?: string } | null>(null);

    /**
     * Aktarım sunucuda arka planda çalışır (uzun sürdüğü için istek zaman aşımına uğramasın diye).
     * İş başlatılır, ardından birkaç saniyede bir durumu sorulur.
     */
    const run = async (dryRun: boolean) => {
        setBusy(true);
        setProgress({ phase: 'Başlatılıyor' });
        try {
            const base = source.kind === 'sheet' ? { source: 'sheet' } : { source: 'csv', csv: source.csv };
            const body = { ...base, dry_run: dryRun, replace, confirm: replace && !dryRun ? confirmText : undefined };
            const start = await api.post('/leads/import-sheet', body);
            const jobId: string = start.data.job_id;

            const deadline = Date.now() + 30 * 60 * 1000;
            while (true) {
                await new Promise(res => setTimeout(res, 2500));
                let st;
                try {
                    st = (await api.get(`/leads/import-sheet/${jobId}`)).data.data;
                } catch {
                    if (Date.now() > deadline) throw new Error('Aktarım durumu alınamadı.');
                    continue; // geçici ağ hatası: tekrar dene
                }
                if (st.status === 'done') {
                    const report: Report = st.report;
                    if (dryRun) setPreview(report);
                    else {
                        setDone(report);
                        toast.success(`${report.leads_created} yeni lead, ${report.notes_added} not aktarıldı.`);
                        onSuccess?.();
                    }
                    break;
                }
                if (st.status === 'failed') throw new Error(st.error || 'Aktarım başarısız oldu.');
                setProgress({ processed: st.processed, total: st.total, phase: st.status === 'queued' ? 'Sırada' : (st.phase || 'İşleniyor') });
                if (Date.now() > deadline) throw new Error('Aktarım 30 dakikada tamamlanmadı.');
            }
        } catch (e: unknown) {
            const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message || (e as Error)?.message;
            toast.error(msg || 'Aktarım yapılamadı.');
        } finally {
            setBusy(false);
            setProgress(null);
        }
    };

    const r = done ?? preview;
    const pct = (x: number) => `%${(x * 100).toFixed(1)}`;

    return (
        <Dialog open={open} onOpenChange={v => { setOpen(v); if (!v) reset(); }}>
            <DialogTrigger asChild>
                <Button variant="outline" className="h-9 font-medium gap-2">
                    <SheetIcon className="w-4 h-4 text-emerald-600" /> Meta / Sheet
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-[620px] max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Meta reklam lead&apos;lerini aktar</DialogTitle>
                    <DialogDescription>
                        Google Sheet&apos;teki lead&apos;ler notlarıyla aktarılır. CRM&apos;de zaten olan kişiler için yeni kayıt açılmaz,
                        yalnızca eksik notlar eklenir ve ilerletilmiş durumlar korunur. Önce deneme raporu gösterilir.
                    </DialogDescription>
                </DialogHeader>

                {sync && (
                    <div className={`rounded-lg border px-3 py-2 text-xs ${sync.project_id ? (sync.last_sync && !sync.last_sync.ok ? 'border-red-200 bg-red-50 text-red-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800') : 'border-slate-200 bg-slate-50 text-slate-600'}`}>
                        {!sync.configured ? (
                            <>Otomatik senkron kapalı: sunucuda CRM_SHEET_ID tanımlı değil.</>
                        ) : sync.project_id ? (
                            <>
                                <b>Otomatik senkron açık:</b> yeni lead&apos;ler ve notlar her {sync.interval_minutes} dakikada <b>{sync.project_name}</b> projesine aktarılır.
                                {sync.last_check && <> Son kontrol: {new Date(sync.last_check).toLocaleString('tr-TR')}.</>}
                                {sync.last_sync?.ok && <> Son aktarım: {sync.last_sync.leads_created} yeni lead, {sync.last_sync.notes_added} not
                                    {sync.last_sync.skipped_test_leads ? <>, {sync.last_sync.skipped_test_leads} Meta test lead&apos;i atlandı</> : null}.</>}
                                {sync.last_sync && !sync.last_sync.ok && <> Son deneme hatalı: {sync.last_sync.error}</>}
                                {sync.scheduler_ok === false && <div className="mt-1 text-red-700 font-medium">Son 25 dakikadır otomatik kontrol yapılmamış: sunucudaki zamanlayıcı çalışmıyor olabilir.</div>}
                                {sync.scheduler_ok === null && <div className="mt-1 text-amber-700">Henüz otomatik kontrol yapılmadı.</div>}
                                <div className="mt-2">
                                    <Button size="sm" variant="outline" className="h-7 text-xs bg-white gap-1.5" onClick={syncNow} disabled={syncing}>
                                        {syncing && <Loader2 className="w-3 h-3 animate-spin" />} Şimdi senkronla
                                    </Button>
                                    <span className="ml-2 text-[11px] text-slate-500">Meta&apos;nın &quot;test lead&quot; kayıtları bilerek aktarılmaz.</span>
                                </div>
                            </>
                        ) : (
                            <>Otomatik senkron henüz başlamadı. &quot;Kayıtlı Google Sheet&quot; ile gerçek aktarımı yaptığınız proje, her {sync.interval_minutes} dakikada otomatik güncellenecek proje olur.</>
                        )}
                    </div>
                )}

                {!done && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <button type="button" onClick={() => { setSource({ kind: 'sheet' }); setPreview(null); }}
                            className={`text-left p-3 rounded-lg border ${source.kind === 'sheet' ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'}`}>
                            <div className="flex items-center gap-2 font-medium text-sm"><SheetIcon className="w-4 h-4 text-emerald-600" /> Kayıtlı Google Sheet</div>
                            <p className="text-xs text-slate-500 mt-1">Sunucuda tanımlı Sheet doğrudan okunur.</p>
                        </button>
                        <button type="button" onClick={() => fileRef.current?.click()}
                            className={`text-left p-3 rounded-lg border ${source.kind === 'csv' ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'}`}>
                            <div className="flex items-center gap-2 font-medium text-sm"><Upload className="w-4 h-4" /> Dosya yükle</div>
                            <p className="text-xs text-slate-500 mt-1 truncate">{source.kind === 'csv' ? source.name : 'Meta / Sheet export (CSV, XLSX)'}</p>
                        </button>
                        <input ref={fileRef} type="file" accept=".csv,.xlsx,.xls" className="hidden"
                            onChange={e => { const f = e.target.files?.[0]; if (f) pickFile(f); }} />
                        <label className={`col-span-2 flex items-start gap-2 p-3 rounded-lg border text-sm cursor-pointer ${replace ? 'border-red-300 bg-red-50' : 'border-slate-200'}`}>
                            <input type="checkbox" className="mt-0.5" checked={replace}
                                onChange={e => { setReplace(e.target.checked); setPreview(null); setConfirmText(''); }} />
                            <span>
                                <span className="font-medium">Sıfırdan aktar: önce bu projedeki mevcut lead&apos;leri sil</span>
                                <span className="block text-xs text-slate-500 mt-0.5">
                                    Lead&apos;ler, notları ve görüşme geçmişi silinir. Teklifi olan lead&apos;ler korunur ve Sheet&apos;teki kayıtla eşleştirilir.
                                    Müşteri kartları silinmez. Yalnızca yöneticiler kullanabilir.
                                </span>
                            </span>
                        </label>
                    </div>
                )}

                {busy && progress && (
                    <div className="rounded-lg border bg-slate-50 p-3 text-xs text-slate-600 space-y-2">
                        <div className="flex items-center gap-2">
                            <Loader2 className="w-3.5 h-3.5 animate-spin" />
                            {progress.phase}{progress.total ? ` — ${progress.processed ?? 0} / ${progress.total}` : '…'}
                        </div>
                        {progress.total ? (
                            <div className="h-1.5 bg-slate-200 rounded-full overflow-hidden">
                                <div className="h-full bg-primary transition-all" style={{ width: `${Math.round(100 * (progress.processed ?? 0) / progress.total)}%` }} />
                            </div>
                        ) : null}
                        <p className="text-[11px] text-slate-400">Pencereyi kapatsanız da aktarım sunucuda devam eder.</p>
                    </div>
                )}

                {r && (
                    <div className="rounded-lg border bg-slate-50 p-4 text-sm space-y-3">
                        <div className="flex items-center gap-2 font-semibold">
                            {done ? <><CheckCircle2 className="w-4 h-4 text-emerald-600" /> Aktarım tamamlandı</> : <><FileSpreadsheet className="w-4 h-4" /> Deneme raporu (henüz kaydedilmedi)</>}
                        </div>
                        {r.warnings?.length > 0 && (
                            <div className="rounded border border-amber-300 bg-amber-50 p-2 text-xs text-amber-800 space-y-1">
                                {r.warnings.map(w => <p key={w}>⚠ {w}</p>)}
                            </div>
                        )}
                        {r.replace && (
                            <div className="rounded border border-red-200 bg-red-50 p-2 text-xs text-red-800">
                                {done ? 'Silinen' : 'Silinecek'} mevcut lead: <b>{r.deleted_leads}</b>
                                {r.kept_with_offers > 0 && <> · teklifi olduğu için korunan: <b>{r.kept_with_offers}</b></>}
                            </div>
                        )}
                        <div className="grid grid-cols-3 gap-2 text-center">
                            {[
                                ['Yeni lead', r.leads_created],
                                ['Mevcut lead (not eklenecek)', r.leads_updated],
                                ['Değişiklik yok', r.leads_unchanged],
                                ['Eklenecek not', r.notes_added],
                                ['Zaten var olan not', r.notes_skipped],
                                ['Tekrar başvuru', r.reapplied],
                            ].map(([l, v]) => (
                                <div key={l as string} className="bg-white rounded border p-2">
                                    <div className="text-lg font-bold font-mono">{v as number}</div>
                                    <div className="text-[11px] text-slate-500 leading-tight">{l}</div>
                                </div>
                            ))}
                        </div>
                        <p className="text-xs text-slate-600">
                            {r.rows} satır → {r.unique_leads} benzersiz lead ({r.duplicate_rows} mükerrer satır birleştirildi).
                            Eşleşen müşteri {r.customers_matched}, yeni müşteri {r.customers_created}.
                            Tanınmayan arama sonucu {pct(r.outcome_unknown_ratio)}, tüm notlarda {pct(r.unknown_ratio)}.
                        </p>
                        {(r.assumed_contacted > 0 || r.manual_rows > 0 || r.skipped_test_leads > 0) && (
                            <ul className="text-xs text-slate-600 list-disc pl-4 space-y-0.5">
                                {r.assumed_contacted > 0 && r.notes_started_at && (
                                    <li>Not tutulmaya başlanan tarih {new Date(r.notes_started_at).toLocaleDateString('tr-TR')}: öncesinde gelip notu olmayan <b>{r.assumed_contacted}</b> lead &quot;Görüşüldü&quot; olarak işaretlenir.</li>
                                )}
                                {r.manual_rows > 0 && <li>Elle eklenmiş (başvuru no&apos;suz) <b>{r.manual_rows}</b> satır telefonla eşleştirilir; {r.estimated_dates} tanesinin tarihi Sheet sırasından tahmin edilir.</li>}
                                {r.skipped_test_leads > 0 && <li>{r.skipped_test_leads} Meta test lead&apos;i atlanır.</li>}
                            </ul>
                        )}
                        <div className="flex flex-wrap gap-1">
                            {Object.entries(r.status_counts).map(([s, n]) => (
                                <span key={s} className={`text-[11px] px-2 py-0.5 rounded ${statusDef(s).badge}`}>{statusDef(s).label}: {n}</span>
                            ))}
                        </div>
                        {r.errors.length > 0 && <p className="text-xs text-red-600">{r.errors.length} kayıtta hata oluştu (ilk: {r.errors[0].error}).</p>}
                    </div>
                )}

                <DialogFooter>
                    {done ? (
                        <Button onClick={() => setOpen(false)}>Kapat</Button>
                    ) : preview ? (
                        <>
                            {replace && (
                                <input value={confirmText} onChange={e => setConfirmText(e.target.value)} placeholder="Onay için SİL yazın"
                                    className="h-9 px-3 rounded-md border border-red-300 text-sm w-44 mr-auto" />
                            )}
                            <Button variant="outline" onClick={() => setPreview(null)} disabled={busy}>Geri</Button>
                            <Button onClick={() => run(false)} disabled={busy || (replace && confirmText !== 'SİL') || (preview.warnings?.length ?? 0) > 0}
                                variant={replace ? 'destructive' : 'default'} className="gap-2">
                                {busy && <Loader2 className="w-4 h-4 animate-spin" />} Aktarımı başlat
                            </Button>
                        </>
                    ) : (
                        <Button onClick={() => run(true)} disabled={busy} className="gap-2">
                            {busy && <Loader2 className="w-4 h-4 animate-spin" />} Deneme raporu al
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
