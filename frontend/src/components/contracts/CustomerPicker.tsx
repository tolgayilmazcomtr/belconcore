'use client';

import React, { useEffect, useMemo, useRef, useState } from 'react';
import api from '@/lib/api';
import { customerName } from '@/lib/contracts';
import { ChevronDown, Search } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

/** Aranabilir müşteri seçici (CRM müşterileri) */
export function CustomerPicker({ value, onChange }: { value: number | null; onChange: (id: number | null, c?: any) => void }) {
    const [list, setList] = useState<any[]>([]);
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const ref = useRef<HTMLDivElement>(null);

    useEffect(() => { api.get('/customers').then(r => setList(r.data.data || [])).catch(() => {}); }, []);
    useEffect(() => {
        const h = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false); };
        document.addEventListener('mousedown', h);
        return () => document.removeEventListener('mousedown', h);
    }, []);

    const sel = list.find(c => c.id === value);
    const filtered = useMemo(() => {
        const s = q.toLocaleLowerCase('tr');
        const d = q.replace(/\D/g, '');
        return list.filter(c => !s || customerName(c).toLocaleLowerCase('tr').includes(s) || (d.length > 2 && (c.phone || '').replace(/\D/g, '').includes(d))).slice(0, 80);
    }, [list, q]);

    return (
        <div ref={ref} className="relative">
            <button type="button" onClick={() => setOpen(o => !o)} className="w-full h-9 px-3 border rounded-md bg-white text-sm flex items-center justify-between gap-2">
                <span className={`min-w-0 truncate ${sel ? 'text-slate-900' : 'text-slate-400'}`}>{sel ? `${customerName(sel)}${sel.phone ? ' · ' + sel.phone : ''}` : 'Müşteri seçin…'}</span>
                <ChevronDown className="w-4 h-4 text-slate-400 shrink-0" />
            </button>
            {open && (
                <div className="absolute z-30 mt-1 w-full bg-white border rounded-md shadow-lg">
                    <div className="p-2 border-b relative">
                        <Search className="w-3.5 h-3.5 absolute left-4 top-4 text-slate-400" />
                        <input autoFocus value={q} onChange={e => setQ(e.target.value)} placeholder="Ad veya telefon…" className="w-full h-8 pl-7 pr-2 border rounded text-sm" />
                    </div>
                    <div className="max-h-64 overflow-y-auto">
                        {value && <button type="button" onClick={() => { onChange(null); setOpen(false); }} className="w-full text-left px-3 py-1.5 text-xs text-slate-500 hover:bg-slate-50">Seçimi kaldır</button>}
                        {filtered.map(c => (
                            <button type="button" key={c.id} onClick={() => { onChange(c.id, c); setOpen(false); setQ(''); }}
                                className={`w-full text-left px-3 py-1.5 text-sm hover:bg-blue-50 ${c.id === value ? 'bg-blue-50' : ''}`}>
                                {customerName(c)} <span className="text-xs text-slate-400">{c.phone}</span>
                            </button>
                        ))}
                        {filtered.length === 0 && <p className="px-3 py-3 text-xs text-slate-500">Bulunamadı. Müşteriyi CRM › Müşteriler ekranından ekleyin.</p>}
                    </div>
                </div>
            )}
        </div>
    );
}
