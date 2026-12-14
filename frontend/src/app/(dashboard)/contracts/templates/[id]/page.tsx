'use client';

import React, { useEffect, useRef, useState } from 'react';
import { useParams, useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { RichTextEditor, RichTextEditorHandle } from '@/components/contracts/RichTextEditor';
import { VariablePalette } from '@/components/contracts/VariablePalette';
import { ContractPaper } from '@/components/contracts/ContractPaper';
import { CONTRACT_TYPES, FIELD_TYPES, apiError } from '@/lib/contracts';
import { ArrowLeft, Eye, Loader2, Plus, Save, Trash2, AlertTriangle, ListPlus } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

type Tab = 'edit' | 'fields' | 'preview';
const inp = 'w-full h-9 px-2.5 border rounded-md text-sm bg-white';
const slug = (s: string) => s.toLocaleLowerCase('tr').replace(/ç/g, 'c').replace(/ğ/g, 'g').replace(/ı/g, 'i').replace(/ö/g, 'o').replace(/ş/g, 's').replace(/ü/g, 'u').replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 60);

export default function TemplateEditorPage() {
    const { id } = useParams<{ id: string }>();
    const isNew = id === 'new';
    const router = useRouter();
    const [t, setT] = useState<any>(isNew ? { name: '', type: 'other', category: '', description: '', body: '<h1>SÖZLEŞME BAŞLIĞI</h1><h2>1. TARAFLAR</h2><p>…</p><p>{{imza.alani}}</p>', fields: [], is_active: true, shared: true } : null);
    const [tab, setTab] = useState<Tab>('edit');
    const [preview, setPreview] = useState<{ html: string; missing: string[] } | null>(null);
    const [busy, setBusy] = useState(false);
    const ed = useRef<RichTextEditorHandle>(null);

    useEffect(() => { if (!isNew) api.get(`/contract-templates/${id}`).then(r => setT(r.data.data)).catch(() => toast.error('Şablon bulunamadı.')); }, [id, isNew]);
    useEffect(() => {
        if (tab !== 'preview' || !t) return;
        api.post('/contract-templates/preview', { body: t.body, fields: t.fields }).then(r => setPreview(r.data.data)).catch(() => {});
    }, [tab, t]);

    if (!t) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;
    const set = (p: any) => setT((x: any) => ({ ...x, ...p }));
    const fields: any[] = t.fields || [];
    const setField = (i: number, p: any) => set({ fields: fields.map((f, j) => (j === i ? { ...f, ...p } : f)) });

    const save = async () => {
        if (!t.name?.trim()) { toast.error('Şablon adı girin.'); return; }
        const bad = fields.find(f => !/^[a-z0-9_]+$/.test(f.key || ''));
        if (bad) { toast.error(`Alan anahtarı geçersiz: "${bad.key}". Yalnızca küçük harf, rakam ve alt çizgi.`); return; }
        setBusy(true);
        try {
            const body = { name: t.name, type: t.type, category: t.category || null, description: t.description || null, body: t.body, fields: fields.map(({ _auto, ...f }) => { void _auto; return f; }), is_active: t.is_active, shared: t.shared };
            const r = isNew ? await api.post('/contract-templates', body) : await api.put(`/contract-templates/${id}`, body);
            toast.success(r.data.message);
            if (isNew) router.replace(`/contracts/templates/${r.data.data.id}`); else setT(r.data.data);
        } catch (e) { toast.error(apiError(e)); } finally { setBusy(false); }
    };

    return (
        <div className="max-w-[1600px] mx-auto w-full px-3 sm:px-4 pt-5 pb-10 space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <button onClick={() => router.push('/contracts/templates')} className="p-1.5 rounded hover:bg-slate-100"><ArrowLeft className="w-5 h-5" /></button>
                <h1 className="text-lg sm:text-xl font-bold flex-1 min-w-0 break-words">{isNew ? 'Yeni şablon' : t.name}{t.is_system && <span className="ml-2 text-xs font-normal text-blue-700">sistem şablonu · sürüm {t.version}</span>}</h1>
                <button disabled={busy} onClick={save} className="px-4 py-2 text-sm rounded-md bg-slate-900 text-white flex items-center gap-1.5"><Save className="w-4 h-4" /> {busy ? 'Kaydediliyor…' : 'Kaydet'}</button>
            </div>

            <div className="bg-white border rounded-xl p-4 grid grid-cols-1 md:grid-cols-4 gap-3">
                <label className="space-y-1 md:col-span-2"><span className="text-xs text-slate-500">Şablon adı</span><input className={inp} value={t.name} onChange={e => set({ name: e.target.value })} /></label>
                <label className="space-y-1"><span className="text-xs text-slate-500">Tür</span>
                    <select className={inp} value={t.type} onChange={e => set({ type: e.target.value })}>{Object.entries(CONTRACT_TYPES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
                <label className="space-y-1"><span className="text-xs text-slate-500">Kategori</span><input className={inp} value={t.category ?? ''} placeholder="ör. Taşeron, Mekanik" onChange={e => set({ category: e.target.value })} /></label>
                <label className="space-y-1 md:col-span-4"><span className="text-xs text-slate-500">Açıklama</span><input className={inp} value={t.description ?? ''} onChange={e => set({ description: e.target.value })} /></label>
                {isNew && <label className="flex items-center gap-2 text-xs text-slate-600 md:col-span-4"><input type="checkbox" checked={t.shared} onChange={e => set({ shared: e.target.checked })} /> Tüm projelerde kullanılsın (kapalıysa yalnızca aktif projede görünür)</label>}
            </div>

            <div className="flex flex-wrap gap-1.5">
                {([['edit', 'Metin'], ['fields', `Özel alanlar (${fields.length})`], ['preview', 'Önizleme']] as [Tab, string][]).map(([k, l]) => (
                    <button key={k} onClick={() => setTab(k)} className={`text-xs px-3 py-1.5 rounded-md border flex items-center gap-1 ${tab === k ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600'}`}>{k === 'preview' && <Eye className="w-3.5 h-3.5" />}{l}</button>
                ))}
            </div>

            {tab === 'edit' && (
                <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_280px] gap-4 items-start">
                    <RichTextEditor ref={ed} value={t.body} onChange={body => set({ body })} />
                    <div className="lg:sticky lg:top-4"><VariablePalette extra={fields} onInsert={k => ed.current?.insertText(`{{${k}}}`)} /></div>
                </div>
            )}

            {tab === 'fields' && (
                <div className="bg-white border rounded-xl p-4 space-y-3">
                    <p className="text-xs text-slate-500">Özel alanlar sözleşme oluşturulurken sorulur ve metinde <span className="font-mono">{'{{alan.anahtar}}'}</span> olarak kullanılır. Varsayılan değer sihirbazda hazır gelir. Uzun metin alanında “-” ile başlayan satırlar madde listesi, tamamı büyük harf satırlar başlık olur.</p>
                    {fields.map((f, i) => (
                        <div key={i} className="border rounded-lg p-3 grid grid-cols-1 md:grid-cols-[1fr_1fr_140px_auto] gap-2 items-start">
                            <label className="space-y-1"><span className="text-[11px] text-slate-500">Etiket</span><input className={`${inp} h-8`} value={f.label ?? ''} onChange={e => setField(i, { label: e.target.value, ...(f._auto !== false ? { key: slug(e.target.value) } : {}) })} /></label>
                            <label className="space-y-1"><span className="text-[11px] text-slate-500">Anahtar</span><input className={`${inp} h-8 font-mono`} value={f.key ?? ''} onChange={e => setField(i, { key: e.target.value, _auto: false })} /></label>
                            <label className="space-y-1"><span className="text-[11px] text-slate-500">Tip</span><select className={`${inp} h-8`} value={f.type ?? 'text'} onChange={e => setField(i, { type: e.target.value })}>{Object.entries(FIELD_TYPES).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></label>
                            <button onClick={() => set({ fields: fields.filter((_, j) => j !== i) })} className="p-2 text-red-500 justify-self-start md:mt-5"><Trash2 className="w-4 h-4" /></button>
                            <label className="space-y-1 md:col-span-4"><span className="text-[11px] text-slate-500">Varsayılan değer</span>
                                {f.type === 'textarea' ? <textarea className="w-full border rounded-md text-sm p-2 min-h-[80px] font-mono text-[12px]" value={f.default ?? ''} onChange={e => setField(i, { default: e.target.value })} />
                                    : <input className={`${inp} h-8`} value={f.default ?? ''} onChange={e => setField(i, { default: e.target.value })} />}</label>
                            <label className="space-y-1 md:col-span-3"><span className="text-[11px] text-slate-500">Yardım notu</span><input className={`${inp} h-8`} value={f.help ?? ''} onChange={e => setField(i, { help: e.target.value })} /></label>
                            <button onClick={() => { setTab('edit'); setTimeout(() => ed.current?.insertText(`{{alan.${f.key}}}`), 50); }} className="text-xs text-blue-700 flex items-center gap-1 md:mt-5"><ListPlus className="w-3.5 h-3.5" /> Metne ekle</button>
                        </div>
                    ))}
                    <button onClick={() => set({ fields: [...fields, { key: '', label: '', type: 'text', default: '' }] })} className="text-sm text-blue-700 flex items-center gap-1"><Plus className="w-4 h-4" /> Alan ekle</button>
                </div>
            )}

            {tab === 'preview' && (
                <div className="space-y-2">
                    {preview && preview.missing.length > 0 && <div className="bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 text-xs text-amber-800 flex gap-1.5"><AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                        Tanınmayan veya boş değişkenler: {preview.missing.join(', ')}</div>}
                    <p className="text-xs text-slate-500">Önizleme örnek kişi ve daire bilgileriyle, firma ve proje bilgileri ise aktif projenin ayarlarıyla doldurulur.</p>
                    {preview ? <ContractPaper html={preview.html} /> : <div className="p-10 flex justify-center"><Loader2 className="w-6 h-6 animate-spin" /></div>}
                </div>
            )}
        </div>
    );
}
