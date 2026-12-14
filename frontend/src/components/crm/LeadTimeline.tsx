'use client';

import React, { useState } from 'react';
import { Phone, MessageCircle, StickyNote, ArrowRight, FileText, Settings2, MapPin, Mail, Users, Loader2, Send } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import api from '@/lib/api';
import { toast } from 'sonner';
import { fmtDateTime, outcomeLabel, statusDef } from '@/lib/crm';

export interface TimelineItem {
    kind: 'activity' | 'status' | 'offer';
    id: number;
    at: string | null;
    type?: string;
    subject?: string;
    notes?: string | null;
    outcome?: string | null;
    channel?: string | null;
    source?: string | null;
    from?: string | null;
    to?: string;
    note?: string | null;
    offer_no?: string;
    status?: string;
    final_price?: number;
    user?: { id: number; name: string } | null;
}

const SOURCE_LABEL: Record<string, string> = { sheet: 'Sheet', basak: 'Başak CRM', system: 'Sistem', api: 'Entegrasyon', meta: 'Meta' };

function icon(item: TimelineItem) {
    if (item.kind === 'status') return <ArrowRight className="w-3.5 h-3.5" />;
    if (item.kind === 'offer') return <FileText className="w-3.5 h-3.5" />;
    switch (item.type) {
        case 'call': return <Phone className="w-3.5 h-3.5" />;
        case 'whatsapp': return <MessageCircle className="w-3.5 h-3.5" />;
        case 'visit': return <MapPin className="w-3.5 h-3.5" />;
        case 'meeting': return <Users className="w-3.5 h-3.5" />;
        case 'email': return <Mail className="w-3.5 h-3.5" />;
        case 'system': return <Settings2 className="w-3.5 h-3.5" />;
        default: return <StickyNote className="w-3.5 h-3.5" />;
    }
}

function tone(item: TimelineItem) {
    if (item.kind === 'status') return 'bg-violet-100 text-violet-700';
    if (item.kind === 'offer') return 'bg-purple-100 text-purple-700';
    if (item.type === 'system') return 'bg-slate-100 text-slate-500';
    if (item.type === 'call' || item.type === 'whatsapp' || item.type === 'visit') return 'bg-emerald-100 text-emerald-700';
    return 'bg-amber-100 text-amber-700';
}

interface LeadTimelineProps {
    leadId: number;
    items: TimelineItem[];
    loading: boolean;
    onNoteAdded: () => void;
}

export function LeadTimeline({ leadId, items, loading, onNoteAdded }: LeadTimelineProps) {
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);

    const addNote = async () => {
        if (!note.trim()) return;
        setSaving(true);
        try {
            await api.post('/activities', { lead_id: leadId, type: 'note', subject: 'Not', notes: note.trim(), is_completed: true });
            setNote('');
            onNoteAdded();
        } catch {
            toast.error('Not eklenemedi.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="space-y-4">
            <div className="bg-white rounded-xl border border-slate-200 p-3 shadow-sm">
                <Textarea rows={2} value={note} onChange={e => setNote(e.target.value)} placeholder="Hızlı not ekle…"
                    onKeyDown={e => { if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) addNote(); }} />
                <div className="flex justify-between items-center mt-2">
                    <span className="text-[11px] text-slate-400">Ctrl/⌘ + Enter ile kaydet</span>
                    <Button size="sm" onClick={addNote} disabled={saving || !note.trim()} className="gap-1.5">
                        {saving ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Send className="w-3.5 h-3.5" />} Not ekle
                    </Button>
                </div>
            </div>

            {loading ? (
                <div className="flex justify-center py-10"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div>
            ) : items.length === 0 ? (
                <div className="bg-white rounded-xl border border-slate-100 p-8 text-center text-slate-500 text-sm">Henüz kayıt yok.</div>
            ) : (
                <ol className="relative border-l border-slate-200 ml-3 space-y-4">
                    {items.map(item => (
                        <li key={`${item.kind}-${item.id}`} className="ml-5">
                            <span className={`absolute -left-3 flex items-center justify-center w-6 h-6 rounded-full ring-4 ring-slate-50 ${tone(item)}`}>
                                {icon(item)}
                            </span>
                            <div className="bg-white rounded-lg border border-slate-200 px-3.5 py-2.5 shadow-sm">
                                <div className="flex items-center justify-between gap-2 text-xs">
                                    <div className="flex items-center gap-2 min-w-0">
                                        {item.kind === 'status' ? (
                                            <span className="font-semibold text-slate-700">
                                                {item.from ? `${statusDef(item.from).label} → ` : ''}{statusDef(item.to).label}
                                            </span>
                                        ) : item.kind === 'offer' ? (
                                            <span className="font-semibold text-slate-700">Teklif {item.offer_no}</span>
                                        ) : (
                                            <span className="font-semibold text-slate-700 truncate">{item.subject}</span>
                                        )}
                                        {item.outcome && <span className="bg-slate-100 text-slate-600 px-1.5 py-0.5 rounded">{outcomeLabel(item.outcome)}</span>}
                                        {item.source && SOURCE_LABEL[item.source] && (
                                            <span className="text-[10px] uppercase tracking-wide text-slate-400">{SOURCE_LABEL[item.source]}</span>
                                        )}
                                    </div>
                                    <span className="text-slate-400 shrink-0">{fmtDateTime(item.at)}</span>
                                </div>
                                {(item.notes || item.note) && (
                                    <p className="text-sm text-slate-700 mt-1 whitespace-pre-wrap">{item.notes || item.note}</p>
                                )}
                                {item.kind === 'offer' && item.final_price ? (
                                    <p className="text-sm text-slate-700 mt-1">
                                        {new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', maximumFractionDigits: 0 }).format(item.final_price)}
                                    </p>
                                ) : null}
                                {item.user && <p className="text-[11px] text-slate-400 mt-1">{item.user.name}</p>}
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}
