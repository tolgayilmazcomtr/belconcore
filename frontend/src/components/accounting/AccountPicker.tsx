'use client';

import React, { useEffect, useMemo, useRef, useState } from 'react';
import api from '@/lib/api';
import { useProjectStore } from '@/store/useProjectStore';
import { Plus, Search, ChevronDown } from 'lucide-react';
import { AccountFormDialog } from '@/components/accounting/AccountFormDialog';
import { balanceText } from '@/lib/accounting';

/* eslint-disable @typescript-eslint/no-explicit-any */

/** Aranabilir cari seçici; listede yoksa hızlı ekleme */
export function AccountPicker({ value, onChange, type, placeholder = 'Cari seçin…', autoFocus }: {
    value: number | null; onChange: (id: number | null, account?: any) => void; type?: 'customer' | 'supplier'; placeholder?: string; autoFocus?: boolean;
}) {
    const { activeProject } = useProjectStore();
    const [list, setList] = useState<any[]>([]);
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const [createOpen, setCreateOpen] = useState(false);
    const ref = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!activeProject) return;
        let alive = true;
        api.get('/accounting/accounts').then(r => { if (alive) setList(r.data.data || []); }).catch(() => {});
        return () => { alive = false; };
    }, [activeProject]);

    useEffect(() => {
        const h = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false); };
        document.addEventListener('mousedown', h);
        return () => document.removeEventListener('mousedown', h);
    }, []);

    const selected = list.find(a => a.id === value);
    const filtered = useMemo(() => {
        const s = q.toLocaleLowerCase('tr');
        return list
            .filter(a => a.status !== 'passive')
            .filter(a => !type || a.type === type || a.type === 'both')
            .filter(a => !s || a.name.toLocaleLowerCase('tr').includes(s) || (a.tax_number || '').includes(s) || (a.phone || '').includes(s))
            .slice(0, 50);
    }, [list, q, type]);

    return (
        <div ref={ref} className="relative">
            <button type="button" autoFocus={autoFocus} onClick={() => setOpen(o => !o)}
                className="w-full h-9 border border-slate-200 rounded-md px-2 bg-white text-left text-sm flex items-center justify-between gap-2">
                <span className={selected ? 'text-slate-800 truncate' : 'text-slate-400'}>{selected ? selected.name : placeholder}</span>
                <span className="flex items-center gap-2 shrink-0">
                    {selected && <span className={`text-[11px] ${balanceText(selected.balance).cls}`}>{balanceText(selected.balance).short}</span>}
                    <ChevronDown className="w-4 h-4 text-slate-400" />
                </span>
            </button>
            {open && (
                <div className="absolute z-50 mt-1 w-full min-w-[min(320px,calc(100vw-2rem))] bg-white border border-slate-200 rounded-md shadow-lg">
                    <div className="p-2 border-b flex items-center gap-2">
                        <Search className="w-4 h-4 text-slate-400" />
                        <input autoFocus value={q} onChange={e => setQ(e.target.value)} placeholder="Ünvan, VKN veya telefon…" className="flex-1 text-sm outline-none" />
                    </div>
                    <div className="max-h-72 overflow-y-auto">
                        {filtered.map(a => (
                            <button key={a.id} type="button" onClick={() => { onChange(a.id, a); setOpen(false); setQ(''); }}
                                className={`w-full text-left px-3 py-2 hover:bg-slate-50 flex items-center justify-between gap-3 ${a.id === value ? 'bg-blue-50' : ''}`}>
                                <span className="min-w-0"><span className="block text-sm text-slate-800 truncate">{a.name}</span>
                                    <span className="block text-[11px] text-slate-400">{a.category || ''}{a.tax_number ? ` · ${a.tax_number}` : ''}</span></span>
                                <span className={`text-[11px] shrink-0 ${balanceText(a.balance).cls}`}>{balanceText(a.balance).short}</span>
                            </button>
                        ))}
                        {filtered.length === 0 && <p className="px-3 py-3 text-sm text-slate-500">Eşleşen cari yok.</p>}
                    </div>
                    <button type="button" onClick={() => { setCreateOpen(true); setOpen(false); }} className="w-full text-left px-3 py-2 border-t text-sm text-blue-600 hover:bg-blue-50 flex items-center gap-1.5">
                        <Plus className="w-4 h-4" /> {q ? `"${q}" adıyla yeni cari` : 'Yeni cari ekle'}
                    </button>
                </div>
            )}
            <AccountFormDialog open={createOpen} onOpenChange={setCreateOpen} initialName={q} defaultType={type === 'customer' ? 'customer' : 'supplier'}
                onSaved={a => { setList(l => [...l, { ...a, balance: 0 }]); onChange(a.id, a); setQ(''); }} />
        </div>
    );
}
