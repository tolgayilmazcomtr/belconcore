'use client';

import React, { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import type { Lead } from '@/types/project.types';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import {
    ChevronLeft, ChevronRight, Flame, Loader2, MessageCircle, PhoneCall, Download, ArrowUpDown, CalendarClock,
} from 'lucide-react';
import {
    LEAD_STATUSES, PLATFORM_LABELS, fmtDateShort, fmtDateTime, leadDisplayName, outcomeLabel, statusDef, whatsappLink,
} from '@/lib/crm';
import { LogCallModal } from '@/components/crm/LogCallModal';
import { useCrmStore } from '@/store/useCrmStore';

type Params = Record<string, string | number | undefined>;

interface LeadListViewProps {
    /** Sayfa üstündeki arama ve hızlı filtreler */
    params: Params;
    onLeadClick: (lead: Lead) => void;
    /** Varsayılan sıralama (Bugün ekranı takip tarihine göre sıralar) */
    defaultSort?: string;
    /** Filtre çubuğunu gizle (Bugün ekranındaki bölümler için) */
    compact?: boolean;
    pageSize?: number;
    emptyText?: string;
}

interface Meta { current_page: number; last_page: number; total: number }

const SORTS: { id: string; label: string }[] = [
    { id: '-submitted_at', label: 'En yeni başvuru' },
    { id: 'submitted_at', label: 'En eski başvuru' },
    { id: 'next_follow_up_at', label: 'En yakın takip' },
    { id: '-last_contact_at', label: 'Son temas (yeni)' },
    { id: 'last_contact_at', label: 'Son temas (eski)' },
    { id: '-priority', label: 'Öncelik' },
    { id: 'contact_attempts', label: 'En az aranan' },
];

export function LeadListView({ params, onLeadClick, defaultSort = '-submitted_at', compact = false, pageSize = 50, emptyText }: LeadListViewProps) {
    const { boardRefreshKey } = useCrmStore();
    const [rows, setRows] = useState<Lead[]>([]);
    const [meta, setMeta] = useState<Meta>({ current_page: 1, last_page: 1, total: 0 });
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [status, setStatus] = useState('all');
    const [priority, setPriority] = useState('all');
    const [followUp, setFollowUp] = useState('all');
    const [sort, setSort] = useState(defaultSort);
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [callLead, setCallLead] = useState<Lead | null>(null);
    const [assignees, setAssignees] = useState<{ id: number; name: string }[]>([]);
    const [bulkBusy, setBulkBusy] = useState(false);

    const query: Params = {
        ...params,
        status: status === 'all' ? params.status : status === 'open' ? 'new,unreachable,contacted,follow_up,qualified,appointment,proposal' : status,
        priority: priority === 'all' ? params.priority : priority,
        follow_up: followUp === 'all' ? params.follow_up : followUp,
        sort,
        per_page: pageSize,
    };
    const queryKey = JSON.stringify(query);

    const load = useCallback(async (p: number) => {
        setLoading(true);
        try {
            const res = await api.get('/leads', { params: { ...JSON.parse(queryKey), page: p } });
            setRows(res.data.data || []);
            setMeta(res.data.meta || { current_page: 1, last_page: 1, total: (res.data.data || []).length });
        } catch {
            toast.error('Liste yüklenemedi.');
        } finally {
            setLoading(false);
        }
    }, [queryKey]);

    // Filtre değişince ilk sayfaya dön
    useEffect(() => { setPage(1); setSelected(new Set()); }, [queryKey]);
    useEffect(() => { load(page); }, [load, page, boardRefreshKey]);

    useEffect(() => {
        if (compact) return;
        api.get('/leads/assignees').then(r => setAssignees(r.data.data || [])).catch(() => {});
    }, [compact]);

    const toggle = (id: number) => setSelected(prev => {
        const next = new Set(prev);
        if (next.has(id)) next.delete(id); else next.add(id);
        return next;
    });
    const allSelected = rows.length > 0 && rows.every(r => selected.has(r.id));
    const toggleAll = () => setSelected(allSelected ? new Set() : new Set(rows.map(r => r.id)));

    const bulk = async (action: string, payload: Record<string, unknown> = {}) => {
        if (selected.size === 0) return;
        setBulkBusy(true);
        try {
            const res = await api.post('/leads/bulk', { ids: [...selected], action, payload });
            toast.success(res.data.message);
            setSelected(new Set());
            load(page);
        } catch (e: unknown) {
            toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message || 'İşlem yapılamadı.');
        } finally {
            setBulkBusy(false);
        }
    };

    const exportCsv = async () => {
        try {
            const p = JSON.parse(queryKey);
            delete p.per_page;
            const res = await api.get('/leads/export', { params: p, responseType: 'blob' });
            const url = URL.createObjectURL(res.data);
            const a = document.createElement('a');
            a.href = url;
            a.download = `leadler-${new Date().toISOString().slice(0, 10)}.csv`;
            a.click();
            URL.revokeObjectURL(url);
        } catch {
            toast.error('Dışa aktarılamadı.');
        }
    };

    const now = Date.now();

    return (
        <div className="flex flex-col h-full min-h-0">
            {!compact && (
                <div className="flex flex-wrap items-center gap-2 px-4 py-3 border-b bg-white">
                    <Select value={status} onValueChange={setStatus}>
                        <SelectTrigger className="w-44 h-8 text-xs"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Tüm durumlar</SelectItem>
                            <SelectItem value="open">Açık (kapanmamış)</SelectItem>
                            {LEAD_STATUSES.map(s => <SelectItem key={s.id} value={s.id}>{s.label}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    <Select value={priority} onValueChange={setPriority}>
                        <SelectTrigger className="w-36 h-8 text-xs"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Tüm öncelikler</SelectItem>
                            <SelectItem value="high">Yüksek (High Intent)</SelectItem>
                            <SelectItem value="normal">Normal</SelectItem>
                        </SelectContent>
                    </Select>
                    <Select value={followUp} onValueChange={setFollowUp}>
                        <SelectTrigger className="w-40 h-8 text-xs"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Takip: hepsi</SelectItem>
                            <SelectItem value="overdue">Gecikmiş</SelectItem>
                            <SelectItem value="today">Bugün</SelectItem>
                            <SelectItem value="week">7 gün içinde</SelectItem>
                            <SelectItem value="none">Takip tarihi yok</SelectItem>
                        </SelectContent>
                    </Select>
                    <Select value={sort} onValueChange={setSort}>
                        <SelectTrigger className="w-44 h-8 text-xs"><ArrowUpDown className="w-3 h-3" /><SelectValue /></SelectTrigger>
                        <SelectContent>
                            {SORTS.map(s => <SelectItem key={s.id} value={s.id}>{s.label}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    <div className="ml-auto flex items-center gap-2">
                        <span className="text-xs text-slate-500">{meta.total} kayıt</span>
                        <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={exportCsv}>
                            <Download className="w-3.5 h-3.5" /> Excel (CSV)
                        </Button>
                    </div>
                </div>
            )}

            {selected.size > 0 && (
                <div className="flex flex-wrap items-center gap-2 px-4 py-2 bg-primary/5 border-b text-xs">
                    <span className="font-medium">{selected.size} seçili</span>
                    {assignees.length > 0 && (
                        <Select onValueChange={v => bulk('assign', { assigned_to: v === 'none' ? null : Number(v) })}>
                            <SelectTrigger className="w-40 h-7 text-xs bg-white"><SelectValue placeholder="Ata…" /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">Atamayı kaldır</SelectItem>
                                {assignees.map(u => <SelectItem key={u.id} value={String(u.id)}>{u.name}</SelectItem>)}
                            </SelectContent>
                        </Select>
                    )}
                    <Select onValueChange={v => {
                        if (v === 'lost') {
                            const reason = window.prompt('Kayıp nedeni?');
                            if (!reason) return;
                            bulk('status', { status: v, lost_reason: reason });
                        } else bulk('status', { status: v });
                    }}>
                        <SelectTrigger className="w-40 h-7 text-xs bg-white"><SelectValue placeholder="Durum değiştir…" /></SelectTrigger>
                        <SelectContent>
                            {LEAD_STATUSES.map(s => <SelectItem key={s.id} value={s.id}>{s.label}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    <Button size="sm" variant="outline" className="h-7 text-xs bg-white" onClick={() => {
                        const tag = window.prompt('Etiket (ör. yatırımcı, nest-ilgili)');
                        if (tag?.trim()) bulk('tag', { tag: tag.trim() });
                    }}>Etiket ekle</Button>
                    {bulkBusy && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                    <button className="ml-auto text-slate-500 hover:underline" onClick={() => setSelected(new Set())}>Seçimi temizle</button>
                </div>
            )}

            <div className="flex-1 min-h-0 overflow-auto">
                <table className="w-full text-sm">
                    <thead className="sticky top-0 bg-slate-50 z-10 text-[11px] uppercase tracking-wide text-slate-500">
                        <tr className="border-b">
                            {!compact && (
                                <th className="w-8 px-3 py-2"><input type="checkbox" checked={allSelected} onChange={toggleAll} /></th>
                            )}
                            <th className="text-left px-3 py-2 font-semibold">Kişi</th>
                            <th className="text-left px-3 py-2 font-semibold">Durum</th>
                            <th className="text-left px-3 py-2 font-semibold">Son sonuç</th>
                            <th className="text-left px-3 py-2 font-semibold">Takip</th>
                            <th className="text-left px-3 py-2 font-semibold">Kaynak</th>
                            <th className="text-left px-3 py-2 font-semibold">Başvuru</th>
                            <th className="text-left px-3 py-2 font-semibold">Atanan</th>
                            <th className="px-3 py-2 w-28" />
                        </tr>
                    </thead>
                    <tbody>
                        {loading && rows.length === 0 ? (
                            <tr><td colSpan={9} className="py-12 text-center"><Loader2 className="w-6 h-6 animate-spin inline text-slate-400" /></td></tr>
                        ) : rows.length === 0 ? (
                            <tr><td colSpan={9} className="py-12 text-center text-slate-500">{emptyText ?? 'Kayıt bulunamadı.'}</td></tr>
                        ) : rows.map(lead => {
                            const def = statusDef(lead.status);
                            const overdue = lead.next_follow_up_at && new Date(lead.next_follow_up_at).getTime() < now;
                            const wa = whatsappLink(lead.phone_normalized || lead.customer?.phone_normalized);
                            return (
                                <tr key={lead.id} onClick={() => onLeadClick(lead)}
                                    className={`border-b hover:bg-slate-50 cursor-pointer ${loading ? 'opacity-60' : ''} ${selected.has(lead.id) ? 'bg-primary/5' : ''}`}>
                                    {!compact && (
                                        <td className="px-3 py-2" onClick={e => e.stopPropagation()}>
                                            <input type="checkbox" checked={selected.has(lead.id)} onChange={() => toggle(lead.id)} />
                                        </td>
                                    )}
                                    <td className="px-3 py-2">
                                        <div className="font-medium text-slate-800 flex items-center gap-1">
                                            {lead.priority === 'high' && <Flame className="w-3.5 h-3.5 text-orange-500 shrink-0" />}
                                            <span className="truncate max-w-[220px]">{leadDisplayName(lead)}</span>
                                        </div>
                                        <div className="text-xs text-slate-500 font-mono">{lead.phone || lead.customer?.phone || lead.email || '—'}</div>
                                    </td>
                                    <td className="px-3 py-2"><span className={`text-xs px-2 py-0.5 rounded ${def.badge}`}>{def.label}</span></td>
                                    <td className="px-3 py-2 text-xs text-slate-600">
                                        {lead.last_outcome ? outcomeLabel(lead.last_outcome) : <span className="text-slate-400">—</span>}
                                        {(lead.contact_attempts ?? 0) > 0 && <span className="text-slate-400"> · {lead.contact_attempts}×</span>}
                                        {lead.last_contact_at && <div className="text-[11px] text-slate-400">{fmtDateShort(lead.last_contact_at)}</div>}
                                    </td>
                                    <td className="px-3 py-2 text-xs">
                                        {lead.next_follow_up_at ? (
                                            <span className={`flex items-center gap-1 ${overdue ? 'text-red-600 font-medium' : 'text-sky-700'}`}>
                                                <CalendarClock className="w-3 h-3" />{fmtDateTime(lead.next_follow_up_at)}
                                            </span>
                                        ) : <span className="text-slate-400">—</span>}
                                    </td>
                                    <td className="px-3 py-2 text-xs text-slate-600">
                                        {lead.platform ? (PLATFORM_LABELS[lead.platform] ?? lead.platform) : (lead.source ?? '—')}
                                        {lead.transferred_from && <div className="text-[11px] text-violet-600">↪ {lead.transferred_from.name}</div>}
                                    </td>
                                    <td className="px-3 py-2 text-xs text-slate-500">{fmtDateShort(lead.submitted_at || lead.created_at)}</td>
                                    <td className="px-3 py-2 text-xs text-slate-600">{lead.assignee?.name ?? <span className="text-slate-400">—</span>}</td>
                                    <td className="px-3 py-2" onClick={e => e.stopPropagation()}>
                                        <div className="flex items-center gap-1 justify-end">
                                            <Button size="icon-sm" variant="outline" title="Görüşme kaydet" onClick={() => setCallLead(lead)}>
                                                <PhoneCall className="w-3.5 h-3.5" />
                                            </Button>
                                            {wa && (
                                                <Button size="icon-sm" variant="outline" title="WhatsApp" asChild>
                                                    <a href={wa} target="_blank" rel="noreferrer"><MessageCircle className="w-3.5 h-3.5 text-emerald-600" /></a>
                                                </Button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            {meta.last_page > 1 && (
                <div className="flex items-center justify-between px-4 py-2 border-t bg-white text-xs text-slate-600">
                    <span>Sayfa {meta.current_page} / {meta.last_page} · {meta.total} kayıt</span>
                    <div className="flex gap-1">
                        <Button size="icon-sm" variant="outline" disabled={page <= 1} onClick={() => setPage(p => p - 1)}><ChevronLeft className="w-4 h-4" /></Button>
                        <Button size="icon-sm" variant="outline" disabled={page >= meta.last_page} onClick={() => setPage(p => p + 1)}><ChevronRight className="w-4 h-4" /></Button>
                    </div>
                </div>
            )}

            <LogCallModal lead={callLead} open={!!callLead} onOpenChange={o => { if (!o) setCallLead(null); }}
                onSaved={() => load(page)} />
        </div>
    );
}
