'use client';

import React, { useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Loader2 } from 'lucide-react';
import { TagInput } from '@/components/accounting/TagInput';
import { useProjectStore } from '@/store/useProjectStore';

/* eslint-disable @typescript-eslint/no-explicit-any */

const empty = {
    type: 'supplier', name: '', category: '', tax_number: '', tax_office: '', phone: '', email: '', contact_person: '',
    address: '', city: '', iban: '', payment_term_days: '', credit_limit: '', notes: '', tags: [] as string[],
};

export const ACCOUNT_CATEGORIES = ['Taşeron', 'Malzeme tedarikçisi', 'Hizmet', 'Daire alıcısı', 'Kamu / vergi', 'Banka', 'Personel', 'Diğer'];

/** Cari ekle / düzenle (tüm alanlar) */
export function AccountFormDialog({ open, onOpenChange, editing, defaultType, initialName, onSaved }: {
    open: boolean; onOpenChange: (o: boolean) => void; editing?: any | null; defaultType?: string; initialName?: string; onSaved: (a: any) => void;
}) {
    const { activeProject } = useProjectStore();
    const [f, setF] = useState(empty);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!open) return;
        setF(editing ? {
            ...empty, ...Object.fromEntries(Object.entries(editing).map(([k, v]) => [k, v ?? ''])),
            payment_term_days: editing.payment_term_days?.toString() ?? '', credit_limit: editing.credit_limit?.toString() ?? '', tags: editing.tags ?? [],
        } as any : { ...empty, type: defaultType ?? 'supplier', name: initialName ?? '' });
    }, [open, editing, defaultType, initialName]);

    const set = (k: keyof typeof empty, v: any) => setF(p => ({ ...p, [k]: v }));
    const save = async () => {
        if (!f.name.trim()) { toast.error('Ünvan zorunlu.'); return; }
        setSaving(true);
        const body = {
            ...f, active_project_id: activeProject?.id,
            payment_term_days: f.payment_term_days ? Number(f.payment_term_days) : null,
            credit_limit: f.credit_limit ? Number(f.credit_limit) : null,
            email: f.email || null,
        };
        try {
            const r = editing ? await api.put(`/accounting/accounts/${editing.id}`, body) : await api.post('/accounting/accounts', body);
            toast.success(editing ? 'Cari güncellendi.' : 'Cari eklendi.');
            onSaved(r.data.data);
            onOpenChange(false);
        } catch (e: any) {
            const errs = e?.response?.data?.errors;
            toast.error(errs ? String(Object.values(errs)[0]) : e?.response?.data?.message || 'Kaydedilemedi.');
        } finally { setSaving(false); }
    };

    const inp = 'w-full h-9 text-sm border border-slate-200 rounded-md px-2 bg-white';
    const L = ({ children }: { children: React.ReactNode }) => <span className="text-xs text-slate-500">{children}</span>;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[720px] max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{editing ? 'Cari kartını düzenle' : 'Yeni cari'}</DialogTitle>
                    <DialogDescription>Müşteri, tedarikçi veya taşeron. Bu projenin muhasebesine eklenir.</DialogDescription>
                </DialogHeader>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <label className="md:col-span-2 space-y-1"><L>Ünvan / ad soyad *</L><input className={inp} value={f.name} onChange={e => set('name', e.target.value)} autoFocus /></label>
                    <label className="space-y-1"><L>Tür</L>
                        <select className={inp} value={f.type} onChange={e => set('type', e.target.value)}>
                            <option value="customer">Müşteri</option><option value="supplier">Tedarikçi / taşeron</option><option value="both">Her ikisi</option>
                        </select></label>
                    <label className="space-y-1"><L>Kategori</L>
                        <input className={inp} list="acc-cats" value={f.category} onChange={e => set('category', e.target.value)} />
                        <datalist id="acc-cats">{ACCOUNT_CATEGORIES.map(c => <option key={c} value={c} />)}</datalist></label>
                    <label className="space-y-1"><L>VKN / TCKN</L><input className={inp} value={f.tax_number} onChange={e => set('tax_number', e.target.value)} /></label>
                    <label className="space-y-1"><L>Vergi dairesi</L><input className={inp} value={f.tax_office} onChange={e => set('tax_office', e.target.value)} /></label>
                    <label className="space-y-1"><L>Yetkili kişi</L><input className={inp} value={f.contact_person} onChange={e => set('contact_person', e.target.value)} /></label>
                    <label className="space-y-1"><L>Telefon</L><input className={inp} value={f.phone} onChange={e => set('phone', e.target.value)} /></label>
                    <label className="space-y-1"><L>E-posta</L><input className={inp} type="email" value={f.email} onChange={e => set('email', e.target.value)} /></label>
                    <label className="md:col-span-2 space-y-1"><L>Adres</L><input className={inp} value={f.address} onChange={e => set('address', e.target.value)} /></label>
                    <label className="space-y-1"><L>Şehir</L><input className={inp} value={f.city} onChange={e => set('city', e.target.value)} /></label>
                    <label className="md:col-span-2 space-y-1"><L>IBAN</L><input className={inp} value={f.iban} onChange={e => set('iban', e.target.value.toUpperCase().replace(/\s/g, ''))} placeholder="TR…" /></label>
                    <label className="space-y-1"><L>Vade (gün)</L><input className={inp} inputMode="numeric" value={f.payment_term_days} onChange={e => set('payment_term_days', e.target.value.replace(/\D/g, ''))} placeholder="ör. 30" /></label>
                    <label className="space-y-1"><L>Kredi / risk limiti (₺)</L><input className={inp} inputMode="decimal" value={f.credit_limit} onChange={e => set('credit_limit', e.target.value)} /></label>
                    <label className="md:col-span-2 space-y-1"><L>Etiketler</L><TagInput value={f.tags} onChange={v => set('tags', v)} placeholder="ör. blok A, betonarme" /></label>
                    <label className="md:col-span-3 space-y-1"><L>Notlar</L><textarea className="w-full text-sm border border-slate-200 rounded-md p-2" rows={2} value={f.notes} onChange={e => set('notes', e.target.value)} /></label>
                </div>
                <div className="flex justify-end gap-2 pt-2">
                    <Button variant="outline" onClick={() => onOpenChange(false)}>Vazgeç</Button>
                    <Button onClick={save} disabled={saving}>{saving && <Loader2 className="w-4 h-4 animate-spin" />} Kaydet</Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
