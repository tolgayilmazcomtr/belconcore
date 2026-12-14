'use client';

import React, { useEffect, useMemo, useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Loader2, Phone, MessageCircle, MapPin } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import type { Lead } from '@/types/project.types';
import { LEAD_STATUSES, OUTCOMES, leadDisplayName, statusDef, suggestStatus } from '@/lib/crm';

interface LogCallModalProps {
    lead: Lead | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSaved?: (lead: Lead) => void;
}

type Channel = 'phone' | 'whatsapp' | 'visit';

const toLocalInput = (d: Date) => {
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
};

const QUICK_FOLLOW_UPS: { label: string; make: () => Date }[] = [
    { label: '1 saat sonra', make: () => new Date(Date.now() + 60 * 60 * 1000) },
    { label: 'Yarın 10:00', make: () => { const d = new Date(); d.setDate(d.getDate() + 1); d.setHours(10, 0, 0, 0); return d; } },
    { label: '3 gün sonra', make: () => { const d = new Date(); d.setDate(d.getDate() + 3); d.setHours(10, 0, 0, 0); return d; } },
    { label: '1 hafta sonra', make: () => { const d = new Date(); d.setDate(d.getDate() + 7); d.setHours(10, 0, 0, 0); return d; } },
];

/**
 * Hızlı görüşme kaydı: sonuç + not + sonraki takip + (önerilen) yeni durum tek adımda.
 */
export function LogCallModal({ lead, open, onOpenChange, onSaved }: LogCallModalProps) {
    const [outcome, setOutcome] = useState<string>('');
    const [channel, setChannel] = useState<Channel>('phone');
    const [note, setNote] = useState('');
    const [followUp, setFollowUp] = useState('');
    const [status, setStatus] = useState<string>('auto');
    const [lostReason, setLostReason] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (open) {
            setOutcome(''); setChannel('phone'); setNote(''); setFollowUp(''); setStatus('auto'); setLostReason('');
        }
    }, [open, lead?.id]);

    const suggested = useMemo(
        () => (lead && outcome ? suggestStatus(outcome, lead.status, !!followUp) : null),
        [lead, outcome, followUp],
    );
    const finalStatus = status === 'auto' ? (suggested ?? lead?.status) : status;
    const needsLostReason = finalStatus === 'lost' && outcome !== 'not_interested';

    if (!lead) return null;

    const save = async () => {
        if (!outcome) { toast.error('Görüşme sonucunu seçin.'); return; }
        if (needsLostReason && !lostReason.trim()) { toast.error('Kayıp nedeni girin.'); return; }
        setSaving(true);
        try {
            const res = await api.post(`/leads/${lead.id}/log-call`, {
                outcome,
                channel,
                note: note.trim() || undefined,
                next_follow_up_at: followUp ? new Date(followUp).toISOString() : undefined,
                clear_follow_up: !followUp,
                new_status: status === 'auto' ? undefined : status,
                lost_reason: lostReason.trim() || undefined,
            });
            toast.success('Görüşme kaydedildi.');
            onSaved?.(res.data.data);
            onOpenChange(false);
        } catch (e: unknown) {
            const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
            toast.error(msg || 'Görüşme kaydedilemedi.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-[560px] max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Görüşme Kaydet — {leadDisplayName(lead)}</DialogTitle>
                    <DialogDescription>
                        Şu anki durum: <span className="font-medium">{statusDef(lead.status).label}</span>
                        {(lead.contact_attempts ?? 0) > 0 && <> · {lead.contact_attempts} deneme</>}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="flex gap-2">
                        {([['phone', 'Telefon', <Phone key="p" className="w-3.5 h-3.5" />], ['whatsapp', 'WhatsApp', <MessageCircle key="w" className="w-3.5 h-3.5" />], ['visit', 'Ofis ziyareti', <MapPin key="v" className="w-3.5 h-3.5" />]] as [Channel, string, React.ReactNode][]).map(([id, label, icon]) => (
                            <button key={id} type="button" onClick={() => setChannel(id)}
                                className={`flex items-center gap-1.5 text-xs px-2.5 py-1.5 rounded-md border ${channel === id ? 'bg-primary text-primary-foreground border-primary' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'}`}>
                                {icon}{label}
                            </button>
                        ))}
                    </div>

                    <div>
                        <Label className="mb-2 block">Sonuç</Label>
                        <div className="grid grid-cols-3 gap-1.5">
                            {OUTCOMES.map(o => (
                                <button key={o.id} type="button" onClick={() => setOutcome(o.id)}
                                    className={`text-xs px-2 py-2 rounded-md border text-left leading-tight transition-colors ${outcome === o.id
                                        ? (o.reached ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-orange-500 text-white border-orange-500')
                                        : 'bg-white text-slate-700 border-slate-200 hover:border-slate-400'}`}>
                                    {o.label}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div>
                        <Label htmlFor="call-note" className="mb-1.5 block">Not</Label>
                        <Textarea id="call-note" rows={3} value={note} onChange={e => setNote(e.target.value)}
                            placeholder="Ne konuşuldu? Bütçe, daire tipi, ne zaman gelecek…" />
                    </div>

                    <div>
                        <Label className="mb-1.5 block">Sonraki takip</Label>
                        <div className="flex flex-wrap gap-1.5 mb-2">
                            {QUICK_FOLLOW_UPS.map(q => (
                                <button key={q.label} type="button" onClick={() => setFollowUp(toLocalInput(q.make()))}
                                    className="text-xs px-2 py-1 rounded border border-slate-200 bg-slate-50 hover:bg-slate-100 text-slate-700">
                                    {q.label}
                                </button>
                            ))}
                            {followUp && (
                                <button type="button" onClick={() => setFollowUp('')} className="text-xs px-2 py-1 text-red-600 hover:underline">Temizle</button>
                            )}
                        </div>
                        <Input type="datetime-local" value={followUp} onChange={e => setFollowUp(e.target.value)} />
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <Label className="mb-1.5 block">Yeni durum</Label>
                            <Select value={status} onValueChange={setStatus}>
                                <SelectTrigger><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="auto">
                                        Otomatik{suggested ? ` → ${statusDef(suggested).label}` : ' (değişmez)'}
                                    </SelectItem>
                                    {LEAD_STATUSES.map(s => <SelectItem key={s.id} value={s.id}>{s.label}</SelectItem>)}
                                </SelectContent>
                            </Select>
                        </div>
                        {(finalStatus === 'lost') && (
                            <div>
                                <Label className="mb-1.5 block">Kayıp nedeni</Label>
                                <Input value={lostReason} onChange={e => setLostReason(e.target.value)}
                                    placeholder={outcome === 'not_interested' ? 'İlgilenmiyor' : 'Bütçe, konum, daire tipi…'} />
                            </div>
                        )}
                    </div>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={() => onOpenChange(false)}>Vazgeç</Button>
                    <Button onClick={save} disabled={saving || !outcome}>
                        {saving && <Loader2 className="w-4 h-4 animate-spin" />} Kaydet
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
