'use client';

import React, { useState } from 'react';
import { Lead, LeadBoardColumn } from '@/types/project.types';
import { DragDropContext, Droppable, Draggable, DropResult } from '@hello-pangea/dnd';
import { useCrmStore } from '@/store/useCrmStore';
import api from '@/lib/api';
import { toast } from 'sonner';
import { MoreHorizontal, Pencil, Trash2, Phone, Flame, CalendarClock, Loader2, MessageSquare } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { LeadCreateModal } from '@/components/crm/LeadCreateModal';
import { LEAD_STATUSES, leadDisplayName, outcomeLabel, statusDef } from '@/lib/crm';

const PAGE_SIZE = 30;

interface LeadKanbanBoardProps {
    onLeadClick: (lead: Lead) => void;
    /** Kanban'a uygulanan filtreler (arama vb.) — "daha fazla yükle" isteklerine de eklenir */
    params?: Record<string, string | number | undefined>;
}

const fmtMoney = (amount?: number) => {
    if (!amount) return null;
    return new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(amount);
};

const fmtDate = (iso?: string | null, withTime = false) => {
    if (!iso) return '';
    const d = new Date(iso);
    return d.toLocaleDateString('tr-TR', { day: 'numeric', month: 'short', ...(withTime ? { hour: '2-digit', minute: '2-digit' } : {}) });
};

export function LeadKanbanBoard({ onLeadClick, params = {} }: LeadKanbanBoardProps) {
    const { board, setBoard } = useCrmStore();
    const [editingLead, setEditingLead] = useState<Lead | null>(null);
    const [loadingMore, setLoadingMore] = useState<string | null>(null);

    const columns: LeadBoardColumn[] = LEAD_STATUSES.map(s =>
        board.find(c => c.status === s.id) ?? { status: s.id, count: 0, total_value: 0, leads: [] }
    );

    const moveLocally = (leadId: number, from: string, to: string, toIndex: number) => {
        setBoard(prev => {
            const lead = prev.find(c => c.status === from)?.leads.find(l => l.id === leadId);
            if (!lead) return prev;
            return prev.map(c => {
                if (c.status === from && c.status === to) {
                    const rest = c.leads.filter(l => l.id !== leadId);
                    rest.splice(toIndex, 0, lead);
                    return { ...c, leads: rest };
                }
                if (c.status === from) return { ...c, count: c.count - 1, leads: c.leads.filter(l => l.id !== leadId) };
                if (c.status === to) {
                    const next = [...c.leads];
                    next.splice(toIndex, 0, { ...lead, status: to as Lead['status'] });
                    return { ...c, count: c.count + 1, leads: next };
                }
                return c;
            });
        });
    };

    const onDragEnd = async (result: DropResult) => {
        const { source, destination, draggableId } = result;
        if (!destination) return;
        if (source.droppableId === destination.droppableId) return; // sütun içi sıralama sunucu tarafında
        const leadId = parseInt(draggableId);
        const to = destination.droppableId;

        let lostReason: string | null = null;
        if (to === 'lost') {
            lostReason = window.prompt('Kayıp nedeni nedir? (ör. Bütçe uygun değil, Konum, Başka projeden aldı)');
            if (!lostReason || !lostReason.trim()) {
                toast.error('Kayıp olarak işaretlemek için neden girmelisiniz.');
                return;
            }
        }

        const snapshot = board;
        moveLocally(leadId, source.droppableId, to, destination.index);
        try {
            await api.put(`/leads/${leadId}/status`, { status: to, lost_reason: lostReason ?? undefined });
        } catch {
            toast.error('Durum güncellenemedi.');
            setBoard(snapshot);
        }
    };

    const loadMore = async (col: LeadBoardColumn) => {
        setLoadingMore(col.status);
        try {
            const page = Math.floor(col.leads.length / PAGE_SIZE) + 1;
            const res = await api.get(`/leads/board/${col.status}`, { params: { ...params, page, per_page: PAGE_SIZE } });
            const more: Lead[] = res.data.data || [];
            setBoard(prev => prev.map(c => {
                if (c.status !== col.status) return c;
                const seen = new Set(c.leads.map(l => l.id));
                return { ...c, leads: [...c.leads, ...more.filter(l => !seen.has(l.id))] };
            }));
        } catch {
            toast.error('Kayıtlar yüklenemedi.');
        } finally {
            setLoadingMore(null);
        }
    };

    const handleDelete = async (e: React.MouseEvent, lead: Lead) => {
        e.stopPropagation();
        if (!confirm(`"${leadDisplayName(lead)}" kaydını silmek istediğinize emin misiniz?`)) return;
        try {
            await api.delete(`/leads/${lead.id}`);
            setBoard(prev => prev.map(c => c.status === lead.status
                ? { ...c, count: c.count - 1, leads: c.leads.filter(l => l.id !== lead.id) } : c));
            toast.success('Kayıt silindi.');
        } catch {
            toast.error('Kayıt silinemedi.');
        }
    };

    const now = Date.now();

    return (
        <>
            {editingLead && (
                <LeadCreateModal
                    editLead={editingLead}
                    trigger={<span className="hidden" />}
                    forceOpen
                    onClose={() => setEditingLead(null)}
                    onSuccess={() => setEditingLead(null)}
                />
            )}

            <DragDropContext onDragEnd={onDragEnd}>
                <div className="flex h-full w-full min-w-0 overflow-x-auto overflow-y-hidden gap-3 p-3 sm:p-4 pb-2 items-start bg-slate-50/50">
                    {columns.map(col => {
                        const def = statusDef(col.status);
                        return (
                            <div key={col.status} className="flex flex-col min-w-[280px] max-w-[280px] h-full shrink-0">
                                <div className={`flex items-center justify-between px-3 py-2 mb-3 bg-white rounded-lg border shadow-sm ${def.border}`}>
                                    <div className="flex items-center gap-2 min-w-0">
                                        <div className={`w-2 h-2 rounded-full shrink-0 ${def.dot}`} />
                                        <h3 className="font-semibold text-slate-800 tracking-tight truncate">{def.label}</h3>
                                    </div>
                                    <div className="flex items-center gap-1.5 shrink-0">
                                        {col.total_value > 0 && (
                                            <span className="text-[10px] font-medium text-emerald-600">{fmtMoney(col.total_value)}</span>
                                        )}
                                        <span className="text-xs font-mono font-medium text-slate-500 bg-slate-100 px-2 py-0.5 rounded-full">
                                            {col.count}
                                        </span>
                                    </div>
                                </div>

                                <Droppable droppableId={col.status}>
                                    {(provided, snapshot) => (
                                        <div
                                            ref={provided.innerRef}
                                            {...provided.droppableProps}
                                            className={`flex-1 overflow-y-auto rounded-lg p-2 transition-colors duration-200 border-2 border-transparent ${snapshot.isDraggingOver ? 'bg-slate-100 border-dashed border-slate-300' : def.column}`}
                                            style={{ minHeight: '150px' }}
                                        >
                                            <div className="space-y-2.5">
                                                {col.leads.map((lead, index) => {
                                                    const overdue = lead.next_follow_up_at && new Date(lead.next_follow_up_at).getTime() < now;
                                                    return (
                                                        <Draggable key={lead.id} draggableId={lead.id.toString()} index={index}>
                                                            {(provided, snapshot) => (
                                                                <div
                                                                    ref={provided.innerRef}
                                                                    {...provided.draggableProps}
                                                                    {...provided.dragHandleProps}
                                                                    onClick={() => onLeadClick(lead)}
                                                                    className={`bg-white p-3 rounded-lg border hover:border-primary/50 transition-all cursor-pointer group select-none ${lead.priority === 'high' ? 'border-orange-300' : 'border-slate-200'} ${snapshot.isDragging ? 'shadow-lg ring-1 ring-primary rotate-2 scale-105' : 'shadow-sm hover:shadow-md'}`}
                                                                    style={{ ...provided.draggableProps.style }}
                                                                >
                                                                    <div className="flex justify-between items-start gap-2">
                                                                        <h4 className="font-semibold text-slate-800 text-sm leading-tight group-hover:text-primary transition-colors flex items-center gap-1 min-w-0">
                                                                            {lead.priority === 'high' && <Flame className="w-3.5 h-3.5 text-orange-500 shrink-0" />}
                                                                            <span className="truncate">{leadDisplayName(lead)}</span>
                                                                        </h4>
                                                                        <DropdownMenu>
                                                                            <DropdownMenuTrigger asChild>
                                                                                <button onClick={e => e.stopPropagation()} className="p-0.5 rounded hover:bg-slate-100 transition-colors shrink-0">
                                                                                    <MoreHorizontal className="w-4 h-4 text-slate-400 hover:text-slate-600" />
                                                                                </button>
                                                                            </DropdownMenuTrigger>
                                                                            <DropdownMenuContent align="end" collisionPadding={8} className="w-40 z-50">
                                                                                <DropdownMenuItem onClick={e => { e.stopPropagation(); setEditingLead(lead); }} className="gap-2 cursor-pointer">
                                                                                    <Pencil className="w-3.5 h-3.5" /> Düzenle
                                                                                </DropdownMenuItem>
                                                                                <DropdownMenuSeparator />
                                                                                <DropdownMenuItem onClick={e => handleDelete(e, lead)} className="gap-2 cursor-pointer text-red-600 focus:text-red-600 focus:bg-red-50">
                                                                                    <Trash2 className="w-3.5 h-3.5" /> Sil
                                                                                </DropdownMenuItem>
                                                                            </DropdownMenuContent>
                                                                        </DropdownMenu>
                                                                    </div>

                                                                    {(lead.phone || lead.customer?.phone) && (
                                                                        <div className="flex items-center gap-1.5 mt-1.5 text-xs text-slate-500">
                                                                            <Phone className="w-3 h-3" />
                                                                            <span className="font-mono">{lead.phone || lead.customer?.phone}</span>
                                                                        </div>
                                                                    )}

                                                                    {(lead.last_outcome || (lead.contact_attempts ?? 0) > 0) && (
                                                                        <div className="mt-1.5 text-[11px] text-slate-500 flex items-center gap-1.5">
                                                                            {lead.last_outcome && <span className="bg-slate-100 px-1.5 py-0.5 rounded">{outcomeLabel(lead.last_outcome)}</span>}
                                                                            {(lead.contact_attempts ?? 0) > 0 && <span>{lead.contact_attempts} deneme</span>}
                                                                        </div>
                                                                    )}

                                                                    {lead.next_follow_up_at && (
                                                                        <div className={`mt-1.5 flex items-center gap-1 text-[11px] font-medium ${overdue ? 'text-red-600' : 'text-sky-700'}`}>
                                                                            <CalendarClock className="w-3 h-3" />
                                                                            {overdue ? 'Gecikti: ' : 'Takip: '}{fmtDate(lead.next_follow_up_at, true)}
                                                                        </div>
                                                                    )}

                                                                    <div className="flex items-center justify-between mt-2 pt-2 border-t border-slate-100">
                                                                        <span className="text-[11px] font-medium text-slate-400 flex items-center gap-2">
                                                                            {fmtDate(lead.submitted_at || lead.created_at)}
                                                                            {(lead.activities_count ?? 0) > 0 && (
                                                                                <span className="flex items-center gap-0.5"><MessageSquare className="w-3 h-3" />{lead.activities_count}</span>
                                                                            )}
                                                                        </span>
                                                                        {lead.expected_value ? (
                                                                            <span className="text-xs font-semibold text-green-600 bg-green-50 px-1.5 py-0.5 rounded">{fmtMoney(lead.expected_value)}</span>
                                                                        ) : lead.assignee?.name ? (
                                                                            <span className="text-[11px] text-slate-500 truncate max-w-[110px]">{lead.assignee.name}</span>
                                                                        ) : null}
                                                                    </div>
                                                                </div>
                                                            )}
                                                        </Draggable>
                                                    );
                                                })}
                                                {provided.placeholder}
                                                {col.leads.length < col.count && (
                                                    <button
                                                        onClick={() => loadMore(col)}
                                                        disabled={loadingMore === col.status}
                                                        className="w-full text-xs font-medium text-slate-500 hover:text-primary bg-white/70 hover:bg-white border border-dashed border-slate-300 rounded-lg py-2 flex items-center justify-center gap-1.5"
                                                    >
                                                        {loadingMore === col.status && <Loader2 className="w-3 h-3 animate-spin" />}
                                                        Daha fazla yükle ({col.count - col.leads.length})
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                </Droppable>
                            </div>
                        );
                    })}
                </div>
            </DragDropContext>
        </>
    );
}
