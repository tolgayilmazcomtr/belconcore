'use client';

import React, { useRef, useState } from 'react';
import * as XLSX from 'xlsx';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { FileSpreadsheet, Loader2, CheckCircle2, Sheet as SheetIcon, Upload } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { statusDef } from '@/lib/crm';
import { useAuthStore } from '@/store/useAuthStore';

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
}

type Source = { kind: 'sheet' } | { kind: 'csv'; name: string; csv: string };

/**
 * Meta Lead Ads → Google Sheet aktarımı (Faz 2). Önce deneme raporu, sonra onayla gerçek aktarım.
 * Mükerrer kontrolü sunucuda: başvuru no → telefon → e-posta; mevcut lead'lere yalnızca eksik notlar eklenir.
 */
export function SheetImportModal({ onSuccess }: { onSuccess?: () => void }) {
    const user = useAuthStore(s => s.user);
    const canImport = !!user?.roles?.some(r => r.name === 'Admin' || r.name === 'Project Manager');
    const [open, setOpen] = useState(false);
    const [source, setSource] = useState<Source>({ kind: 'sheet' });
    const [busy, setBusy] = useState(false);
    const [preview, setPreview] = useState<Report | null>(null);
    const [done, setDone] = useState<Report | null>(null);
    const fileRef = useRef<HTMLInputElement>(null);

    if (!canImport) return null;

    const reset = () => { setPreview(null); setDone(null); setSource({ kind: 'sheet' }); if (fileRef.current) fileRef.current.value = ''; };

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

    const run = async (dryRun: boolean) => {
        setBusy(true);
        try {
            const body = source.kind === 'sheet' ? { source: 'sheet', dry_run: dryRun } : { source: 'csv', csv: source.csv, dry_run: dryRun };
            const res = await api.post('/leads/import-sheet', body, { timeout: 600000 });
            if (dryRun) setPreview(res.data.data);
            else {
                setDone(res.data.data);
                toast.success(`${res.data.data.leads_created} yeni lead, ${res.data.data.notes_added} not aktarıldı.`);
                onSuccess?.();
            }
        } catch (e: unknown) {
            toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message || 'Aktarım yapılamadı.');
        } finally {
            setBusy(false);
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
            <DialogContent className="sm:max-w-[620px]">
                <DialogHeader>
                    <DialogTitle>Meta reklam lead&apos;lerini aktar</DialogTitle>
                    <DialogDescription>
                        Google Sheet&apos;teki lead&apos;ler notlarıyla aktarılır. CRM&apos;de zaten olan kişiler için yeni kayıt açılmaz,
                        yalnızca eksik notlar eklenir ve ilerletilmiş durumlar korunur. Önce deneme raporu gösterilir.
                    </DialogDescription>
                </DialogHeader>

                {!done && (
                    <div className="grid grid-cols-2 gap-3">
                        <button type="button" onClick={() => { setSource({ kind: 'sheet' }); setPreview(null); }}
                            className={`text-left p-3 rounded-lg border ${source.kind === 'sheet' ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'}`}>
                            <div className="flex items-center gap-2 font-medium text-sm"><SheetIcon className="w-4 h-4 text-emerald-600" /> Kayıtlı Google Sheet</div>
                            <p className="text-xs text-slate-500 mt-1">Zenith-Leads 2026 sayfası doğrudan okunur.</p>
                        </button>
                        <button type="button" onClick={() => fileRef.current?.click()}
                            className={`text-left p-3 rounded-lg border ${source.kind === 'csv' ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'}`}>
                            <div className="flex items-center gap-2 font-medium text-sm"><Upload className="w-4 h-4" /> Dosya yükle</div>
                            <p className="text-xs text-slate-500 mt-1 truncate">{source.kind === 'csv' ? source.name : 'Meta / Sheet export (CSV, XLSX)'}</p>
                        </button>
                        <input ref={fileRef} type="file" accept=".csv,.xlsx,.xls" className="hidden"
                            onChange={e => { const f = e.target.files?.[0]; if (f) pickFile(f); }} />
                    </div>
                )}

                {r && (
                    <div className="rounded-lg border bg-slate-50 p-4 text-sm space-y-3">
                        <div className="flex items-center gap-2 font-semibold">
                            {done ? <><CheckCircle2 className="w-4 h-4 text-emerald-600" /> Aktarım tamamlandı</> : <><FileSpreadsheet className="w-4 h-4" /> Deneme raporu (henüz kaydedilmedi)</>}
                        </div>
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
                            <Button variant="outline" onClick={() => setPreview(null)} disabled={busy}>Geri</Button>
                            <Button onClick={() => run(false)} disabled={busy} className="gap-2">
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
