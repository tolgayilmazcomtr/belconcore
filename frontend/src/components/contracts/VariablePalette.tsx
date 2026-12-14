'use client';

import React, { useEffect, useMemo, useState } from 'react';
import { loadVariables } from '@/lib/contracts';
import { Search, Braces } from 'lucide-react';

/** Şablona {{değişken}} eklemek için aranabilir liste */
export function VariablePalette({ onInsert, extra = [] }: { onInsert: (key: string) => void; extra?: { key: string; label: string }[] }) {
    const [groups, setGroups] = useState<{ group: string; items: { key: string; label: string; sample: string }[] }[]>([]);
    const [q, setQ] = useState('');
    useEffect(() => { loadVariables().then(v => setGroups(v.groups)).catch(() => {}); }, []);

    const all = useMemo(() => {
        const g = extra.length ? [{ group: 'Şablon alanları', items: extra.filter(e => e.key).map(e => ({ key: `alan.${e.key}`, label: e.label || e.key, sample: '' })) }, ...groups] : groups;
        const s = q.toLocaleLowerCase('tr');
        return g.map(x => ({ ...x, items: x.items.filter(i => !s || i.label.toLocaleLowerCase('tr').includes(s) || i.key.includes(s)) })).filter(x => x.items.length);
    }, [groups, extra, q]);

    return (
        <div className="bg-white border rounded-xl flex flex-col max-h-[60vh] lg:max-h-[calc(100vh-160px)]">
            <div className="p-3 border-b">
                <p className="text-sm font-semibold flex items-center gap-1.5"><Braces className="w-4 h-4" /> Değişkenler</p>
                <p className="text-[11px] text-slate-500 mt-0.5">Tıklayınca imlecin olduğu yere eklenir. Sözleşme oluşturulurken gerçek bilgiyle dolar.</p>
                <div className="relative mt-2">
                    <Search className="w-3.5 h-3.5 absolute left-2 top-2.5 text-slate-400" />
                    <input value={q} onChange={e => setQ(e.target.value)} placeholder="Ara…" className="w-full h-8 pl-7 pr-2 text-sm border rounded-md" />
                </div>
            </div>
            <div className="overflow-y-auto p-2 space-y-3">
                {all.map(g => (
                    <div key={g.group}>
                        <p className="text-[10px] font-semibold uppercase text-slate-400 px-1 mb-1">{g.group}</p>
                        {g.items.map(i => (
                            <button key={i.key} type="button" onMouseDown={e => e.preventDefault()} onClick={() => onInsert(i.key)}
                                className="w-full text-left px-2 py-1 rounded hover:bg-blue-50 group">
                                <span className="text-xs text-slate-800">{i.label}</span>
                                <span className="block text-[10px] font-mono text-slate-400 group-hover:text-blue-600">{`{{${i.key}}}`}</span>
                            </button>
                        ))}
                    </div>
                ))}
            </div>
        </div>
    );
}
