'use client';

import React, { useEffect, useState } from 'react';
import { create } from 'zustand';
import { MessageCircle, Settings2, Plus, Trash2, Loader2, Pencil, Check, X } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useProjectStore } from '@/store/useProjectStore';
import { useAuthStore } from '@/store/useAuthStore';
import { MessageTemplate, TEMPLATE_VARS, fillTemplate, openWhatsApp } from '@/lib/whatsapp';

// ── Proje başına hazır mesaj önbelleği (tüm WhatsApp butonları paylaşır) ──
interface TplState {
    projectId: number | null;
    templates: MessageTemplate[];
    loading: boolean;
    load: (projectId: number, force?: boolean) => Promise<void>;
}
const useTemplates = create<TplState>((set, get) => ({
    projectId: null,
    templates: [],
    loading: false,
    load: async (projectId, force = false) => {
        if (!force && get().projectId === projectId && get().templates.length) return;
        if (get().loading && !force) return;
        set({ loading: true });
        try {
            const res = await api.get('/message-templates');
            set({ templates: res.data.data || [], projectId });
        } catch {
            /* sessiz: menüde "mesaj yok" görünür */
        } finally {
            set({ loading: false });
        }
    },
}));

interface WhatsAppButtonProps {
    phoneNormalized?: string | null;
    fullName?: string | null;
    /** Verilirse gönderilen mesaj lead'in zaman çizelgesine kaydedilir */
    leadId?: number;
    variant?: 'icon' | 'button';
    onSent?: () => void;
}

/**
 * WhatsApp butonu + hazır mesaj menüsü. Mesaja tıklanınca WhatsApp Web, numara ve mesaj yazılmış halde açılır.
 */
export function WhatsAppButton({ phoneNormalized, fullName, leadId, variant = 'button', onSent }: WhatsAppButtonProps) {
    const { activeProject } = useProjectStore();
    const user = useAuthStore(s => s.user);
    const { templates, loading, load } = useTemplates();
    const [manageOpen, setManageOpen] = useState(false);

    if (!phoneNormalized) return null;

    const ctx = {
        fullName,
        project: activeProject?.name,
        user: user?.name,
        company: (activeProject as { company_name?: string } | null)?.company_name,
    };

    const send = async (tpl: MessageTemplate | null) => {
        const text = tpl ? fillTemplate(tpl.body, ctx) : '';
        openWhatsApp(phoneNormalized, text);
        if (leadId && text) {
            try {
                await api.post(`/leads/${leadId}/whatsapp`, { message: text, template_id: tpl?.id, title: tpl?.title });
                onSent?.();
            } catch {
                toast.error('Mesaj zaman çizelgesine kaydedilemedi.');
            }
        }
    };

    const trigger = variant === 'icon' ? (
        <Button size="icon-sm" variant="outline" title="WhatsApp mesajı">
            <MessageCircle className="w-3.5 h-3.5 text-emerald-600" />
        </Button>
    ) : (
        <Button size="sm" variant="outline" className="gap-1.5 text-emerald-700">
            <MessageCircle className="w-3.5 h-3.5" /> WhatsApp
        </Button>
    );

    return (
        <>
            <DropdownMenu onOpenChange={o => { if (o && activeProject) load(activeProject.id); }}>
                <DropdownMenuTrigger asChild onClick={e => e.stopPropagation()}>{trigger}</DropdownMenuTrigger>
                <DropdownMenuContent align="end" collisionPadding={8} className="w-80 max-w-[calc(100vw-1rem)] max-h-[420px] overflow-y-auto" onClick={e => e.stopPropagation()}>
                    <DropdownMenuLabel className="text-xs text-slate-500">Hazır mesaj seçin, WhatsApp Web&apos;de açılır</DropdownMenuLabel>
                    {loading && templates.length === 0 && (
                        <div className="px-2 py-3 text-xs text-slate-500 flex items-center gap-2"><Loader2 className="w-3.5 h-3.5 animate-spin" /> Yükleniyor…</div>
                    )}
                    {templates.filter(t => t.is_active).map(t => (
                        <DropdownMenuItem key={t.id} onClick={() => send(t)} className="flex-col items-start gap-0.5 cursor-pointer">
                            <span className="text-sm font-medium text-slate-800">{t.title}</span>
                            <span className="text-[11px] text-slate-500 line-clamp-2 whitespace-normal">{fillTemplate(t.body, ctx)}</span>
                        </DropdownMenuItem>
                    ))}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onClick={() => send(null)} className="cursor-pointer text-sm">
                        <MessageCircle className="w-3.5 h-3.5" /> Boş mesajla aç
                    </DropdownMenuItem>
                    <DropdownMenuItem onClick={() => setManageOpen(true)} className="cursor-pointer text-sm">
                        <Settings2 className="w-3.5 h-3.5" /> Hazır mesajları düzenle…
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <TemplateManager open={manageOpen} onOpenChange={setManageOpen} />
        </>
    );
}

/** Hazır mesaj ekleme / düzenleme / silme */
function TemplateManager({ open, onOpenChange }: { open: boolean; onOpenChange: (o: boolean) => void }) {
    const { activeProject } = useProjectStore();
    const { templates, load } = useTemplates();
    const [editing, setEditing] = useState<{ id?: number; title: string; body: string } | null>(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => { if (open && activeProject) load(activeProject.id, true); }, [open, activeProject, load]);

    const save = async () => {
        if (!editing || !editing.title.trim() || !editing.body.trim()) { toast.error('Başlık ve mesaj gerekli.'); return; }
        setSaving(true);
        try {
            if (editing.id) await api.put(`/message-templates/${editing.id}`, { title: editing.title, body: editing.body });
            else await api.post('/message-templates', { title: editing.title, body: editing.body });
            setEditing(null);
            if (activeProject) await load(activeProject.id, true);
            toast.success('Mesaj kaydedildi.');
        } catch {
            toast.error('Mesaj kaydedilemedi.');
        } finally {
            setSaving(false);
        }
    };

    const remove = async (t: MessageTemplate) => {
        if (!confirm(`"${t.title}" mesajı silinsin mi?`)) return;
        await api.delete(`/message-templates/${t.id}`);
        if (activeProject) await load(activeProject.id, true);
    };

    const insertVar = (v: string) => setEditing(e => e ? { ...e, body: `${e.body}${e.body && !e.body.endsWith(' ') ? ' ' : ''}${v}` } : e);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[640px] max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Hazır WhatsApp mesajları</DialogTitle>
                    <DialogDescription>
                        Mesajlarda değişken kullanabilirsiniz; gönderirken otomatik doldurulur:{' '}
                        {TEMPLATE_VARS.map(v => <code key={v.key} className="text-[11px] bg-slate-100 px-1 rounded mr-1">{v.key}</code>)}
                    </DialogDescription>
                </DialogHeader>

                {editing ? (
                    <div className="space-y-3">
                        <Input placeholder="Başlık (ör. Fiyat bilgisi)" value={editing.title} onChange={e => setEditing({ ...editing, title: e.target.value })} />
                        <Textarea rows={6} placeholder="Merhaba {ad}, …" value={editing.body} onChange={e => setEditing({ ...editing, body: e.target.value })} />
                        <div className="flex flex-wrap gap-1">
                            {TEMPLATE_VARS.map(v => (
                                <button key={v.key} type="button" onClick={() => insertVar(v.key)}
                                    className="text-[11px] px-2 py-0.5 rounded border border-slate-200 bg-slate-50 hover:bg-slate-100">+ {v.label}</button>
                            ))}
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="outline" size="sm" onClick={() => setEditing(null)}><X className="w-3.5 h-3.5" /> Vazgeç</Button>
                            <Button size="sm" onClick={save} disabled={saving}>{saving ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Check className="w-3.5 h-3.5" />} Kaydet</Button>
                        </div>
                    </div>
                ) : (
                    <div className="space-y-2 max-h-[420px] overflow-y-auto">
                        {templates.length === 0 && <p className="text-sm text-slate-500 py-4 text-center">Henüz hazır mesaj yok.</p>}
                        {templates.map(t => (
                            <div key={t.id} className="border rounded-lg p-3 flex gap-3 items-start">
                                <div className="flex-1 min-w-0">
                                    <p className="text-sm font-medium text-slate-800">{t.title}</p>
                                    <p className="text-xs text-slate-600 whitespace-pre-wrap mt-0.5">{t.body}</p>
                                </div>
                                <div className="flex gap-1 shrink-0">
                                    <Button size="icon-sm" variant="outline" onClick={() => setEditing({ id: t.id, title: t.title, body: t.body })}><Pencil className="w-3.5 h-3.5" /></Button>
                                    <Button size="icon-sm" variant="outline" onClick={() => remove(t)}><Trash2 className="w-3.5 h-3.5 text-red-600" /></Button>
                                </div>
                            </div>
                        ))}
                        <Button variant="outline" className="w-full gap-1.5" onClick={() => setEditing({ title: '', body: '' })}>
                            <Plus className="w-4 h-4" /> Yeni mesaj ekle
                        </Button>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
