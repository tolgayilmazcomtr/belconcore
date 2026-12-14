'use client';

import React, { useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { apiError } from '@/lib/contracts';
import { X } from 'lucide-react';

const GROUPS: [string, [string, string, string?][]][] = [
    ['Firma (sözleşmelerde biz)', [['firma_unvan', 'Ticaret unvanı'], ['yetkili', 'Yetkili kişi'], ['yetki_belge_no', 'Müteahhitlik yetki belge no'], ['firma_vergi_dairesi', 'Vergi dairesi'],
        ['firma_vergi_no', 'Vergi no'], ['firma_telefon', 'Telefon'], ['firma_eposta', 'E-posta'], ['firma_iban', 'Tahsilat IBAN'], ['firma_adres', 'Adres', 'wide']]],
    ['Proje', [['proje_konum', 'Konum (il, ilçe, mahalle)', 'wide'], ['ada_parsel', 'Ada / parsel'], ['proje_tanim', 'Proje tanımı (blok, kat, daire sayısı)', 'wide'],
        ['ruhsat_no', 'Yapı ruhsatı no'], ['ruhsat_tarihi', 'Yapı ruhsatı tarihi', 'date'], ['teslim_tarihi', 'Planlanan teslim tarihi', 'date'], ['mahkeme', 'Yetkili mahkeme yeri'], ['tapu_mudurlugu', 'Tapu müdürlüğü']]],
];

/** Tüm sözleşmelerde kullanılan firma ve proje bilgileri (aktif proje için) */
export function ContractSettingsDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
    const [v, setV] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    useEffect(() => { if (open) api.get('/contract-settings').then(r => setV(r.data.data || {})).catch(() => {}); }, [open]);
    if (!open) return null;
    const save = async () => {
        setBusy(true);
        try { await api.put('/contract-settings', v); toast.success('Sözleşme bilgileri kaydedildi.'); onClose(); }
        catch (e) { toast.error(apiError(e)); } finally { setBusy(false); }
    };
    return (
        <div className="fixed inset-0 z-[500] bg-black/40 flex items-center justify-center p-4" onClick={onClose}>
            <div className="bg-white rounded-xl shadow-xl w-full max-w-2xl max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
                <div className="flex items-center justify-between gap-3 px-4 sm:px-5 py-3 border-b sticky top-0 bg-white"><div className="min-w-0"><h3 className="font-semibold">Sözleşme bilgileri</h3>
                    <p className="text-xs text-slate-500">Bir kez girin; aktif projenin tüm sözleşmelerine otomatik yazılır.</p></div><button onClick={onClose}><X className="w-5 h-5" /></button></div>
                <div className="p-4 sm:p-5 space-y-5">
                    {GROUPS.map(([g, items]) => (
                        <div key={g}><p className="text-xs font-semibold uppercase text-slate-500 mb-2">{g}</p>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">{items.map(([k, l, kind]) => (
                                <label key={k} className={`space-y-1 ${kind === 'wide' ? 'sm:col-span-2' : ''}`}><span className="text-xs text-slate-500">{l}</span>
                                    <input type={kind === 'date' ? 'date' : 'text'} className="w-full h-9 border rounded-md px-2 text-sm" value={v[k] ?? ''} onChange={e => setV(x => ({ ...x, [k]: e.target.value }))} /></label>
                            ))}</div></div>
                    ))}
                </div>
                <div className="flex justify-end gap-2 px-4 sm:px-5 py-3 border-t sticky bottom-0 bg-white"><button onClick={onClose} className="px-3 py-1.5 border rounded text-sm">Vazgeç</button>
                    <button disabled={busy} onClick={save} className="px-3 py-1.5 bg-slate-900 text-white rounded text-sm">Kaydet</button></div>
            </div>
        </div>
    );
}
