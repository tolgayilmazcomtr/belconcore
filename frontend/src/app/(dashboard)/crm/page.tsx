'use client';

import React, { useCallback, useEffect, useState } from 'react';
import { useProjectStore } from '@/store/useProjectStore';
import { useCrmStore } from '@/store/useCrmStore';
import api from '@/lib/api';
import { LeadKanbanBoard } from '@/components/crm/LeadKanbanBoard';
import { LeadCreateModal } from '@/components/crm/LeadCreateModal';
import { LeadImportModal } from '@/components/crm/LeadImportModal';
import { SheetImportModal } from '@/components/crm/SheetImportModal';
import { LeadDetailPanel } from '@/components/crm/LeadDetailPanel';
import { LeadListView } from '@/components/crm/LeadListView';
import { Input } from '@/components/ui/input';
import { Loader2, PieChart, Search, Flame, CalendarClock, PhoneMissed, UserCheck, List, Columns3 } from 'lucide-react';
import { toast } from 'sonner';
import type { LeadStats } from '@/types/project.types';

type QuickFilter = '' | 'uncontacted' | 'high' | 'overdue' | 'mine';

export default function CRMPage() {
    const { activeProject } = useProjectStore();
    const { setBoard, setCustomers, selectedLead, setSelectedLead, boardRefreshKey, refreshBoard } = useCrmStore();
    const [isLoading, setIsLoading] = useState(false);
    const [isDetailOpen, setIsDetailOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [debounced, setDebounced] = useState('');
    const [quick, setQuick] = useState<QuickFilter>('');
    const [stats, setStats] = useState<LeadStats | null>(null);
    const [view, setView] = useState<'list' | 'kanban'>('list');

    // Görünüm tercihi tarayıcıda hatırlanır
    useEffect(() => {
        try { const v = localStorage.getItem('crm-view'); if (v === 'kanban' || v === 'list') setView(v); } catch { /* yoksay */ }
    }, []);
    const changeView = (v: 'list' | 'kanban') => {
        setView(v);
        try { localStorage.setItem('crm-view', v); } catch { /* yoksay */ }
    };

    // /crm?lead=123 → lead'i doğrudan aç (bildirimler ve proje aktarımı sonrası)
    useEffect(() => {
        if (!activeProject) return;
        const id = new URLSearchParams(window.location.search).get('lead');
        if (!id) return;
        api.get(`/leads/${id}`).then(r => {
            setSelectedLead(r.data.data);
            setIsDetailOpen(true);
        }).catch(() => {}).finally(() => window.history.replaceState(null, '', '/crm'));
    }, [activeProject, setSelectedLead]);

    useEffect(() => {
        const t = setTimeout(() => setDebounced(search.trim()), 350);
        return () => clearTimeout(t);
    }, [search]);

    const params: Record<string, string | number | undefined> = {
        search: debounced || undefined,
        ...(quick === 'uncontacted' ? { uncontacted: 1 } : {}),
        ...(quick === 'high' ? { priority: 'high', open_only: 1 } : {}),
        ...(quick === 'overdue' ? { follow_up: 'overdue' } : {}),
        ...(quick === 'mine' ? { assigned_to: 'me' } : {}),
    };
    const paramsKey = JSON.stringify(params);

    const fetchBoard = useCallback(async (showSpinner = true) => {
        if (showSpinner) setIsLoading(true);
        try {
            const p = JSON.parse(paramsKey);
            const [boardRes, statsRes] = await Promise.all([
                api.get('/leads/board', { params: p }),
                api.get('/leads/stats'),
            ]);
            setBoard(boardRes.data.data || []);
            setStats(statsRes.data.data || null);
        } catch (error) {
            console.error('Veriler alınamadı', error);
            toast.error('CRM verileri yüklenirken bir sorun oluştu.');
        } finally {
            if (showSpinner) setIsLoading(false);
        }
    }, [paramsKey, setBoard]);

    // Müşteri listesi (lead oluşturma modalındaki seçim kutusu için) bir kez yüklenir
    useEffect(() => {
        if (!activeProject) return;
        api.get('/customers').then(r => setCustomers(r.data.data || [])).catch(() => {});
    }, [activeProject, setCustomers]);

    useEffect(() => {
        if (!activeProject) return;
        fetchBoard();
    }, [activeProject, fetchBoard]);

    // Lead oluşturma / düzenleme sonrası sessiz yenileme
    useEffect(() => {
        if (boardRefreshKey > 0) fetchBoard(false);
    }, [boardRefreshKey, fetchBoard]);

    if (!activeProject) {
        return (
            <div className="flex items-center justify-center h-[calc(100vh-80px)]">
                <div className="text-center space-y-4">
                    <div className="bg-slate-100 p-4 rounded-full inline-block">
                        <PieChart className="h-8 w-8 text-slate-400" />
                    </div>
                    <h2 className="text-xl font-medium text-slate-700">Aktif Proje Yok</h2>
                    <p className="text-slate-500 max-w-sm">Satış fırsatlarını yönetmek için lütfen yukarıdan bir proje seçin.</p>
                </div>
            </div>
        );
    }

    const chips: { id: QuickFilter; label: string; count?: number; icon: React.ReactNode; tone: string }[] = [
        { id: 'uncontacted', label: 'Aranmamış yeni', count: stats?.uncontacted, icon: <PhoneMissed className="w-3.5 h-3.5" />, tone: 'text-blue-700 bg-blue-50 border-blue-200' },
        { id: 'high', label: 'High Intent', count: stats?.high_intent_uncontacted, icon: <Flame className="w-3.5 h-3.5" />, tone: 'text-orange-700 bg-orange-50 border-orange-200' },
        { id: 'overdue', label: 'Gecikmiş takip', count: stats?.follow_up_overdue, icon: <CalendarClock className="w-3.5 h-3.5" />, tone: 'text-red-700 bg-red-50 border-red-200' },
        { id: 'mine', label: 'Bana atananlar', count: stats?.mine_open, icon: <UserCheck className="w-3.5 h-3.5" />, tone: 'text-emerald-700 bg-emerald-50 border-emerald-200' },
    ];

    return (
        <div className="md:h-[calc(100vh-80px)] flex flex-col pt-4 sm:pt-6 px-2 sm:px-4 max-w-[1800px] mx-auto w-full min-w-0 pb-4">
            <div className="flex flex-wrap items-center justify-between gap-3 mb-3 shrink-0 px-2">
                <div>
                    <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-slate-900 border-b-2 border-primary inline-block pb-1">Satış Fırsatları (Pipeline)</h1>
                    <p className="text-sm text-slate-500 mt-1">
                        {stats ? `${stats.total} kayıt · ${stats.open} açık · bu hafta ${stats.new_this_week} yeni` : 'Müşteri potansiyellerini aşamalara göre yönetin.'}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2 sm:gap-3 w-full sm:w-auto">
                    <div className="flex rounded-md border border-slate-200 bg-white p-0.5">
                        <button onClick={() => changeView('list')} className={`flex items-center gap-1 text-xs px-2.5 py-1.5 rounded ${view === 'list' ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>
                            <List className="w-3.5 h-3.5" /> Liste
                        </button>
                        <button onClick={() => changeView('kanban')} className={`flex items-center gap-1 text-xs px-2.5 py-1.5 rounded ${view === 'kanban' ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>
                            <Columns3 className="w-3.5 h-3.5" /> Kanban
                        </button>
                    </div>
                    <div className="relative w-full sm:w-auto order-last sm:order-none">
                        <Search className="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-400" />
                        <Input
                            value={search}
                            onChange={e => setSearch(e.target.value)}
                            placeholder="Ad, telefon, e-posta veya not ara…"
                            className="pl-8 w-full sm:w-72 bg-white"
                        />
                    </div>
                    <SheetImportModal onSuccess={() => { fetchBoard(false); refreshBoard(); }} />
                    <LeadImportModal onSuccess={() => fetchBoard(false)} />
                    <LeadCreateModal />
                </div>
            </div>

            <div className="flex flex-wrap gap-2 mb-3 px-2 shrink-0">
                {chips.map(c => (
                    <button
                        key={c.id}
                        onClick={() => setQuick(q => q === c.id ? '' : c.id)}
                        className={`flex items-center gap-1.5 text-xs font-medium px-2.5 py-1 rounded-full border transition-all ${quick === c.id ? `${c.tone} ring-2 ring-offset-1 ring-current` : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'}`}
                    >
                        {c.icon}{c.label}
                        {c.count !== undefined && <span className="font-mono">{c.count}</span>}
                    </button>
                ))}
            </div>

            <div className="flex-grow flex flex-col h-[75vh] md:h-auto min-h-0 min-w-0 bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                {view === 'list' ? (
                    <LeadListView
                        params={params}
                        onLeadClick={(lead) => { setSelectedLead(lead); setIsDetailOpen(true); }}
                    />
                ) : isLoading ? (
                    <div className="flex-auto flex items-center justify-center">
                        <Loader2 className="h-8 w-8 animate-spin text-primary/60" />
                    </div>
                ) : (
                    <LeadKanbanBoard
                        params={params}
                        onLeadClick={(lead) => {
                            setSelectedLead(lead);
                            setIsDetailOpen(true);
                        }}
                    />
                )}
            </div>

            <LeadDetailPanel
                lead={selectedLead}
                open={isDetailOpen}
                onClose={() => setIsDetailOpen(false)}
                onChanged={() => fetchBoard(false)}
            />
        </div>
    );
}
