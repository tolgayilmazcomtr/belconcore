'use client';

import React, { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { Button } from '@/components/ui/button';
import { ArrowLeft, Loader2, Merge, CheckCircle2, Phone, Mail } from 'lucide-react';

interface Cust {
    id: number; type: string; first_name?: string; last_name?: string; company_name?: string;
    phone?: string; email?: string; leads_count?: number; offers_count?: number; created_at?: string;
}
interface Group { match: 'phone' | 'email'; key: string; customers: Cust[] }

const name = (c: Cust) => (c.type === 'corporate' ? c.company_name : `${c.first_name ?? ''} ${c.last_name ?? ''}`.trim()) || `#${c.id}`;

/** Aynı telefon / e-postaya sahip müşterileri gösterir ve birleştirir */
export default function DuplicateCustomersPage() {
    const { activeProject } = useProjectStore();
    const [groups, setGroups] = useState<Group[] | null>(null);
    const [keep, setKeep] = useState<Record<string, number>>({});
    const [busy, setBusy] = useState<string | null>(null);

    const load = useCallback(async () => {
        const res = await api.get('/customers/duplicates');
        const g: Group[] = res.data.data || [];
        setGroups(g);
        // Varsayılan: en çok lead/teklifi olan, eşitse en eski kayıt kalır
        setKeep(Object.fromEntries(g.map(x => {
            const best = [...x.customers].sort((a, b) =>
                ((b.leads_count ?? 0) + (b.offers_count ?? 0) * 10) - ((a.leads_count ?? 0) + (a.offers_count ?? 0) * 10) || a.id - b.id)[0];
            return [`${x.match}:${x.key}`, best.id];
        })));
    }, []);

    useEffect(() => { if (activeProject) load().catch(() => toast.error('Liste yüklenemedi.')); }, [activeProject, load]);

    const merge = async (g: Group) => {
        const k = `${g.match}:${g.key}`;
        const keepId = keep[k];
        const others = g.customers.filter(c => c.id !== keepId).map(c => c.id);
        if (!confirm(`${others.length} kayıt "${name(g.customers.find(c => c.id === keepId)!)}" kaydına birleştirilecek. Lead, teklif ve daire bağlantıları taşınır. Devam edilsin mi?`)) return;
        setBusy(k);
        try {
            await api.post('/customers/merge', { keep_id: keepId, merge_ids: others });
            toast.success('Müşteriler birleştirildi.');
            await load();
        } catch {
            toast.error('Birleştirilemedi.');
        } finally {
            setBusy(null);
        }
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;

    return (
        <div className="max-w-5xl mx-auto w-full px-4 pt-6 pb-10 space-y-4">
            <div>
                <Link href="/customers" className="text-xs text-slate-500 hover:text-primary flex items-center gap-1 mb-1"><ArrowLeft className="w-3 h-3" /> Müşteriler</Link>
                <h1 className="text-2xl font-bold tracking-tight text-slate-900">Mükerrer müşteriler</h1>
                <p className="text-sm text-slate-500 mt-1">Aynı telefon veya e-postaya sahip kayıtlar. Kalacak kaydı seçip birleştirin; diğerlerinin lead, teklif ve daire bağlantıları ona taşınır.</p>
            </div>

            {groups === null ? (
                <div className="flex justify-center py-16"><Loader2 className="w-6 h-6 animate-spin text-slate-400" /></div>
            ) : groups.length === 0 ? (
                <div className="bg-white rounded-xl border p-10 text-center text-slate-500 flex flex-col items-center gap-2">
                    <CheckCircle2 className="w-8 h-8 text-emerald-500" /> Mükerrer müşteri bulunmadı.
                </div>
            ) : groups.map(g => {
                const k = `${g.match}:${g.key}`;
                return (
                    <section key={k} className="bg-white rounded-xl border border-slate-200 shadow-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-b">
                            <p className="text-sm font-medium text-slate-700 flex flex-wrap items-center gap-2 min-w-0 break-all">
                                {g.match === 'phone' ? <Phone className="w-4 h-4" /> : <Mail className="w-4 h-4" />}
                                Aynı {g.match === 'phone' ? 'telefon' : 'e-posta'}: <span className="font-mono">{g.key}</span>
                                <span className="text-xs text-slate-400">({g.customers.length} kayıt)</span>
                            </p>
                            <Button size="sm" className="gap-1.5" onClick={() => merge(g)} disabled={busy === k}>
                                {busy === k ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Merge className="w-3.5 h-3.5" />} Birleştir
                            </Button>
                        </div>
                        <div className="overflow-x-auto">
                        <table className="w-full min-w-[640px] text-sm">
                            <tbody>
                                {g.customers.map(c => (
                                    <tr key={c.id} className={`border-b last:border-0 ${keep[k] === c.id ? 'bg-emerald-50/60' : ''}`}>
                                        <td className="px-4 py-2 w-10">
                                            <input type="radio" name={k} checked={keep[k] === c.id} onChange={() => setKeep(s => ({ ...s, [k]: c.id }))} />
                                        </td>
                                        <td className="py-2 font-medium text-slate-800">{name(c)} {keep[k] === c.id && <span className="text-[10px] text-emerald-700 ml-1">kalacak</span>}</td>
                                        <td className="py-2 text-xs font-mono text-slate-600">{c.phone ?? '—'}</td>
                                        <td className="py-2 text-xs text-slate-600">{c.email ?? '—'}</td>
                                        <td className="py-2 text-xs text-slate-500">{c.leads_count ?? 0} lead · {c.offers_count ?? 0} teklif</td>
                                        <td className="py-2 pr-4 text-xs text-slate-400 text-right">{c.created_at ? new Date(c.created_at).toLocaleDateString('tr-TR') : ''}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
