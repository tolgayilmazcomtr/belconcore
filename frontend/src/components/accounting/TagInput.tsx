'use client';

import React, { useState } from 'react';
import { X } from 'lucide-react';

/** Etiket girişi: Enter / virgül ile ekle, çarpıyla sil */
export function TagInput({ value, onChange, placeholder = 'Etiket ekle…', suggestions = [] }: {
    value: string[]; onChange: (v: string[]) => void; placeholder?: string; suggestions?: string[];
}) {
    const [text, setText] = useState('');
    const add = (t: string) => {
        const tag = t.trim().replace(/,$/, '');
        if (tag && !value.includes(tag)) onChange([...value, tag]);
        setText('');
    };
    const open = suggestions.filter(s => !value.includes(s) && (!text || s.toLocaleLowerCase('tr').includes(text.toLocaleLowerCase('tr')))).slice(0, 6);
    return (
        <div>
            <div className="flex flex-wrap items-center gap-1 min-h-9 border border-slate-200 rounded-md px-2 py-1 bg-white focus-within:ring-1 focus-within:ring-blue-400">
                {value.map(t => (
                    <span key={t} className="inline-flex items-center gap-1 text-xs bg-slate-100 text-slate-700 rounded px-1.5 py-0.5">
                        #{t}<button type="button" onClick={() => onChange(value.filter(x => x !== t))}><X className="w-3 h-3" /></button>
                    </span>
                ))}
                <input value={text} onChange={e => setText(e.target.value)} placeholder={value.length ? '' : placeholder}
                    onKeyDown={e => {
                        if ((e.key === 'Enter' || e.key === ',') && text.trim()) { e.preventDefault(); add(text); }
                        if (e.key === 'Backspace' && !text && value.length) onChange(value.slice(0, -1));
                    }}
                    onBlur={() => text.trim() && add(text)}
                    className="flex-1 min-w-[80px] text-sm outline-none bg-transparent" />
            </div>
            {open.length > 0 && text && (
                <div className="flex flex-wrap gap-1 mt-1">{open.map(s => <button key={s} type="button" onClick={() => add(s)} className="text-[11px] text-slate-500 hover:text-slate-800">#{s}</button>)}</div>
            )}
        </div>
    );
}
