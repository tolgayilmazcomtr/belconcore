'use client';

import React, { Suspense, useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { ContractSettingsDialog } from '@/components/contracts/ContractSettingsDialog';
import { CONTRACT_TYPES, apiError } from '@/lib/contracts';
import { ArrowLeft, Copy, FilePlus2, Loader2, Pencil, Plus, RotateCcw, Settings2, ShieldCheck, Trash2 } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

function Templates() {
    const sp = useSearchParams();
    const [rows, setRows] = useState<any[] | null>(null);
    const [settings, setSettings] = useState(sp.get('settings') === '1');
    const load = useCallback(() => { api.get('/contract-templates', { params: { all: 1 } }).then(r => setRows(r.data.data || [])).catch(() => setRows([])); }, []);
    useEffect(() => { load(); }, [load]);

    const act = async (fn: () => Promise<any>) => { try { const r = await fn(); toast.success(r.data.message); load(); } catch (e) { toast.error(apiError(e)); } };

    return (
        <div className="max-w-[1300px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-2 min-w-0">
                    <Link href="/contracts" className="p-1.5 rounded hover:bg-slate-100 shrink-0"><ArrowLeft className="w-5 h-5" /></Link>
                    <div className="min-w-0"><h1 className="text-xl sm:text-2xl font-bold">Sözleşme şablonları</h1>
                        <p className="text-sm text-slate-500">Şablonlar tüm projelerde ortaktır. Sistem şablonlarını düzenleyebilir, kopyalayabilir ya da yeni şablon ekleyebilirsiniz.</p></div>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button onClick={() => setSettings(true)} className="px-3 py-2 text-sm rounded-md border bg-white flex items-center gap-1.5"><Settings2 className="w-4 h-4" /> Sözleşme bilgileri</button>
                    <Link href="/contracts/templates/new" className="px-3 py-2 text-sm rounded-md bg-slate-900 text-white flex items-center gap-1.5"><Plus className="w-4 h-4" /> Yeni şablon</Link>
                </div>
            </div>

            {rows === null ? <div className="p-10 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div> :
                Object.entries(CONTRACT_TYPES).map(([type, label]) => {
                    const list = rows.filter(t => t.type === type);
                    if (!list.length) return null;
                    return (
                        <section key={type}>
                            <h2 className="text-sm font-semibold text-slate-600 mb-2">{label}</h2>
                            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
                                {list.map(t => (
                                    <div key={t.id} className={`bg-white border rounded-xl p-4 flex flex-col ${t.is_active ? '' : 'opacity-60'}`}>
                                        <div className="flex items-start justify-between gap-2">
                                            <p className="font-medium text-sm">{t.name}</p>
                                            {t.is_system && <span className="text-[10px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 flex items-center gap-1 shrink-0"><ShieldCheck className="w-3 h-3" />Sistem</span>}
                                        </div>
                                        {t.description && <p className="text-xs text-slate-500 mt-1 line-clamp-3">{t.description}</p>}
                                        <p className="text-[11px] text-slate-400 mt-2">Sürüm {t.version} · {t.contracts_count} sözleşmede kullanıldı{t.is_system && t.updated_by ? ' · düzenlendi' : ''}{!t.is_active ? ' · pasif' : ''}</p>
                                        <div className="flex flex-wrap gap-1.5 mt-3 pt-3 border-t">
                                            <Link href={`/contracts/new?template_id=${t.id}`} className="text-xs px-2.5 py-1.5 rounded-md bg-slate-900 text-white flex items-center gap-1"><FilePlus2 className="w-3.5 h-3.5" /> Kullan</Link>
                                            <Link href={`/contracts/templates/${t.id}`} className="text-xs px-2.5 py-1.5 rounded-md border flex items-center gap-1"><Pencil className="w-3.5 h-3.5" /> Düzenle</Link>
                                            <button onClick={() => act(() => api.post(`/contract-templates/${t.id}/duplicate`))} className="text-xs px-2.5 py-1.5 rounded-md border flex items-center gap-1"><Copy className="w-3.5 h-3.5" /> Kopyala</button>
                                            {t.is_system && t.updated_by && <button onClick={() => confirm('Şablon sistemle gelen metne döndürülsün mü? Yaptığınız değişiklikler kaybolur.') && act(() => api.post(`/contract-templates/${t.id}/reset`))}
                                                className="text-xs px-2.5 py-1.5 rounded-md border flex items-center gap-1"><RotateCcw className="w-3.5 h-3.5" /> Varsayılan</button>}
                                            <button onClick={() => act(() => api.put(`/contract-templates/${t.id}`, { is_active: !t.is_active }))} className="text-xs px-2.5 py-1.5 rounded-md border">{t.is_active ? 'Pasife al' : 'Aktifleştir'}</button>
                                            {!t.is_system && <button onClick={() => confirm('Şablon silinsin mi? Bu şablonla oluşturulmuş sözleşmeler etkilenmez.') && act(() => api.delete(`/contract-templates/${t.id}`))}
                                                className="text-xs px-2 py-1.5 rounded-md border border-red-200 text-red-600"><Trash2 className="w-3.5 h-3.5" /></button>}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </section>
                    );
                })}
            <ContractSettingsDialog open={settings} onClose={() => setSettings(false)} />
        </div>
    );
}

export default function TemplatesPage() {
    return <Suspense fallback={null}><Templates /></Suspense>;
}
