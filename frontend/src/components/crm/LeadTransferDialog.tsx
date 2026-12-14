'use client';

import React, { useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ArrowRightLeft, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import type { Lead, Project } from '@/types/project.types';
import { leadDisplayName } from '@/lib/crm';

interface LeadTransferDialogProps {
    lead: Lead | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Aktarım tamamlandığında (lead artık bu projede değil) */
    onTransferred?: () => void;
}

/**
 * Lead'i başka projeye aktarır. Aktarım sonrası hedef projenin CRM ekranına geçilir ve lead açılır.
 */
export function LeadTransferDialog({ lead, open, onOpenChange, onTransferred }: LeadTransferDialogProps) {
    const router = useRouter();
    const { activeProject, setActiveProject } = useProjectStore();
    const [projects, setProjects] = useState<Project[]>([]);
    const [target, setTarget] = useState<string>('');
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!open) return;
        setTarget(''); setNote('');
        api.get('/projects').then(r => {
            const list: Project[] = r.data.data || r.data || [];
            setProjects(list.filter(p => p.id !== activeProject?.id));
        }).catch(() => toast.error('Projeler yüklenemedi.'));
    }, [open, activeProject?.id]);

    if (!lead) return null;

    const submit = async () => {
        if (!target) { toast.error('Hedef projeyi seçin.'); return; }
        setSaving(true);
        try {
            const res = await api.post(`/leads/${lead.id}/transfer`, { project_id: Number(target), note: note.trim() || undefined });
            const project = projects.find(p => p.id === Number(target));
            toast.success(res.data.message);
            onOpenChange(false);
            onTransferred?.();
            // Hedef projeye geç ve lead'i orada aç
            if (project) {
                setActiveProject(project);
                router.push(`/crm?lead=${res.data.data.id}`);
            }
        } catch (e: unknown) {
            const err = e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };
            toast.error(err.response?.data?.errors?.project_id?.[0] || err.response?.data?.message || 'Aktarım yapılamadı.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[480px] max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2"><ArrowRightLeft className="w-5 h-5" /> Başka Projeye Aktar</DialogTitle>
                    <DialogDescription>
                        <span className="font-medium text-slate-700">{leadDisplayName(lead)}</span> notları, görüşme geçmişi ve kampanya bilgisiyle
                        seçtiğiniz projenin CRM&apos;ine taşınır. O projede aynı kişi zaten varsa kayıtlar birleştirilir.
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div>
                        <Label className="mb-1.5 block">Hedef proje</Label>
                        <Select value={target} onValueChange={setTarget}>
                            <SelectTrigger><SelectValue placeholder="Proje seçin" /></SelectTrigger>
                            <SelectContent>
                                {projects.map(p => <SelectItem key={p.id} value={String(p.id)}>{p.name}</SelectItem>)}
                            </SelectContent>
                        </Select>
                        {projects.length === 0 && <p className="text-xs text-slate-500 mt-1">Erişebildiğiniz başka proje yok.</p>}
                    </div>
                    <div>
                        <Label className="mb-1.5 block">Aktarım notu (isteğe bağlı)</Label>
                        <Textarea rows={3} value={note} onChange={e => setNote(e.target.value)} placeholder="Ör. 2+1 istiyor, Nest projesindeki bahçe katı ile ilgileniyor" />
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>Vazgeç</Button>
                    <Button onClick={submit} disabled={saving || !target}>
                        {saving && <Loader2 className="w-4 h-4 animate-spin" />} Aktar ve projeye geç
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
