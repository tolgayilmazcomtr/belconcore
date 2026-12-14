'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useProjectStore } from '@/store/useProjectStore';
import { useAuthStore } from '@/store/useAuthStore';
import { LeadListView } from '@/components/crm/LeadListView';
import { LeadDetailPanel } from '@/components/crm/LeadDetailPanel';
import { useCrmStore } from '@/store/useCrmStore';
import api from '@/lib/api';
import type { Lead, LeadStats } from '@/types/project.types';
import { CalendarClock, AlertTriangle, PhoneMissed, Sun, ArrowLeft } from 'lucide-react';

/**
 * Bugün ekranı: satışçının günlük iş listesi (yol haritası Faz 4.5).
 */
export default function CrmTodayPage() {
    const { activeProject } = useProjectStore();
    const user = useAuthStore(s => s.user);
    const isAdmin = !!user?.roles?.some(r => r.name === 'Admin' || r.name === 'Project Manager');
    const { boardRefreshKey } = useCrmStore();
    const [onlyMine, setOnlyMine] = useState(!isAdmin);
    const [stats, setStats] = useState<LeadStats | null>(null);
    const [selected, setSelected] = useState<Lead | null>(null);
    const [open, setOpen] = useState(false);

    const mine: Record<string, string> = onlyMine ? { assigned_to: 'me' } : {};

    useEffect(() => {
        if (!activeProject) return;
        api.get('/leads/stats', { params: mine }).then(r => setStats(r.data.data)).catch(() => {});
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeProject, onlyMine, boardRefreshKey]);

    if (!activeProject) {
        return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;
    }

    const openLead = (l: Lead) => { setSelected(l); setOpen(true); };

    const sections: { key: string; title: string; icon: React.ReactNode; tone: string; count?: number; params: Record<string, string | number>; sort: string; empty: string }[] = [
        {
            key: 'overdue', title: 'Gecikmiş takipler', icon: <AlertTriangle className="w-4 h-4" />, tone: 'text-red-700',
            count: stats?.follow_up_overdue, params: { ...mine, follow_up: 'overdue' }, sort: 'next_follow_up_at',
            empty: 'Gecikmiş takip yok. 👏',
        },
        {
            key: 'today', title: 'Bugün aranacaklar', icon: <CalendarClock className="w-4 h-4" />, tone: 'text-sky-700',
            count: stats?.follow_up_today, params: { ...mine, follow_up: 'today', open_only: 1 }, sort: 'next_follow_up_at',
            empty: 'Bugün için planlanmış takip yok.',
        },
        {
            key: 'new', title: 'Yeni ve henüz aranmamış', icon: <PhoneMissed className="w-4 h-4" />, tone: 'text-blue-700',
            count: stats?.uncontacted, params: { ...mine, uncontacted: 1 }, sort: '-priority',
            empty: 'Aranmamış yeni lead yok.',
        },
    ];

    return (
        <div className="max-w-[1600px] mx-auto w-full px-4 pt-6 pb-10 space-y-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <Link href="/crm" className="text-xs text-slate-500 hover:text-primary flex items-center gap-1 mb-1"><ArrowLeft className="w-3 h-3" /> Tüm fırsatlar</Link>
                    <h1 className="text-2xl font-bold tracking-tight text-slate-900 flex items-center gap-2"><Sun className="w-6 h-6 text-amber-500" /> Bugün</h1>
                    <p className="text-sm text-slate-500 mt-1">
                        {new Date().toLocaleDateString('tr-TR', { weekday: 'long', day: 'numeric', month: 'long' })}
                        {stats && <> · {stats.high_intent_uncontacted} High Intent lead aranmayı bekliyor</>}
                    </p>
                </div>
                <div className="flex rounded-md border border-slate-200 bg-white p-0.5 text-xs">
                    <button onClick={() => setOnlyMine(true)} className={`px-3 py-1.5 rounded ${onlyMine ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>Bana atananlar</button>
                    <button onClick={() => setOnlyMine(false)} className={`px-3 py-1.5 rounded ${!onlyMine ? 'bg-slate-900 text-white' : 'text-slate-600'}`}>Tüm ekip</button>
                </div>
            </div>

            {sections.map(s => (
                <section key={s.key} className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className={`flex items-center gap-2 px-4 py-3 border-b bg-slate-50 font-semibold text-sm ${s.tone}`}>
                        {s.icon}{s.title}
                        {s.count !== undefined && <span className="font-mono text-xs bg-white border rounded-full px-2 py-0.5 text-slate-600">{s.count}</span>}
                    </div>
                    <div className="max-h-[420px] flex flex-col">
                        <LeadListView compact params={s.params} defaultSort={s.sort} pageSize={20} onLeadClick={openLead} emptyText={s.empty} />
                    </div>
                </section>
            ))}

            <LeadDetailPanel lead={selected} open={open} onClose={() => setOpen(false)} />
        </div>
    );
}
