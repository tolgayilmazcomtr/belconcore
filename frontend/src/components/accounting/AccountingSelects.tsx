'use client';

import React, { useEffect } from 'react';
import { create } from 'zustand';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';

// ── Proje başına kasa/banka ve iş kalemi listesi önbelleği (tüm formlar paylaşır) ──

export interface FinanceAccountOpt { id: number; name: string; type: 'cash' | 'bank'; balance?: number; status?: string }
export interface CostItemOpt { id: number; name: string; category?: string | null }

interface Cache {
    pid: number | null;
    accounts: FinanceAccountOpt[];
    costItems: CostItemOpt[];
    load: (pid: number, force?: boolean) => Promise<void>;
}

export const useAccountingLists = create<Cache>((set, get) => ({
    pid: null,
    accounts: [],
    costItems: [],
    load: async (pid, force = false) => {
        if (!force && get().pid === pid) return;
        set({ pid });
        const [a, c] = await Promise.all([
            api.get('/finance/accounts', { params: { active_project_id: pid } }).catch(() => null),
            api.get('/costs', { params: { active_project_id: pid } }).catch(() => null),
        ]);
        set({
            accounts: (a?.data?.data ?? []).filter((x: FinanceAccountOpt) => x.status !== 'passive'),
            costItems: c?.data?.data ?? [],
        });
    },
}));

function useLists() {
    const { activeProject } = useProjectStore();
    const lists = useAccountingLists();
    useEffect(() => { if (activeProject) lists.load(activeProject.id); }, [activeProject, lists]);
    return lists;
}

/** Ödeme yöntemine göre önerilen kasa/banka */
export function suggestFinanceAccount(accounts: FinanceAccountOpt[], method?: string): number | '' {
    const want = method === 'cash' ? 'cash' : method === 'bank' || method === 'credit_card' ? 'bank' : null;
    if (!want) return '';
    return accounts.find(a => a.type === want)?.id ?? '';
}

const fmt = (n?: number) => (n === undefined ? '' : ' · ' + new Intl.NumberFormat('tr-TR', { maximumFractionDigits: 0 }).format(n) + ' ₺');

/** Kasa / banka seçimi. Boş = kasaya işlenmez. */
export function FinanceAccountSelect({ value, onChange, className = '', emptyLabel = 'Kasaya işleme' }: {
    value: number | '' | null | undefined; onChange: (v: number | '') => void; className?: string; emptyLabel?: string;
}) {
    const { accounts } = useLists();
    return (
        <select value={value ?? ''} onChange={e => onChange(e.target.value ? Number(e.target.value) : '')}
            className={`h-7 text-xs border border-slate-200 rounded px-2 bg-white ${className}`} title="Bu tutar hangi kasaya/bankaya işlensin?">
            <option value="">{emptyLabel}</option>
            {accounts.map(a => <option key={a.id} value={a.id}>{a.type === 'cash' ? '💵' : '🏦'} {a.name}{fmt(a.balance)}</option>)}
        </select>
    );
}

/** İş kalemi (maliyet) seçimi, kategoriye göre gruplu */
export function CostItemSelect({ value, onChange, className = '' }: {
    value: number | '' | null | undefined; onChange: (v: number | '') => void; className?: string;
}) {
    const { costItems } = useLists();
    const groups = costItems.reduce<Record<string, CostItemOpt[]>>((acc, c) => {
        const k = c.category || 'Kategorisiz';
        (acc[k] ||= []).push(c);
        return acc;
    }, {});
    return (
        <select value={value ?? ''} onChange={e => onChange(e.target.value ? Number(e.target.value) : '')}
            className={`h-7 text-xs border border-slate-200 rounded px-2 bg-white ${className}`} title="Bütçe raporunda hangi iş kalemine yazılsın?">
            <option value="">İş kalemi yok</option>
            {Object.entries(groups).map(([g, items]) => (
                <optgroup key={g} label={g}>{items.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}</optgroup>
            ))}
        </select>
    );
}
