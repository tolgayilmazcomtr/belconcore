'use client';

import React, { useCallback, useEffect, useState } from 'react';
import api from '@/lib/api';
import { toast } from 'sonner';
import { useProjectStore } from '@/store/useProjectStore';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Loader2, RefreshCw, Sheet as SheetIcon, Users, Clock, KeyRound, Copy, Trash2, CheckCircle2, XCircle } from 'lucide-react';

interface SyncStatus {
    configured: boolean; project_id: number | null; project_name: string | null; is_current_project: boolean;
    last_check: string | null; scheduler_ok: boolean | null; interval_minutes: number;
    last_sync: { at: string; ok: boolean; leads_created?: number; notes_added?: number; error?: string } | null;
}
interface Run { at: string; ok: boolean; leads_created?: number; leads_updated?: number; notes_added?: number; skipped_test_leads?: number; error?: string }
interface CrmSettings {
    sla_enabled: boolean; sla_minutes: number;
    assignment: { strategy: 'auto' | 'none' | 'fixed' | 'round_robin'; default_assignee_id: number | null; assignee_pool: number[] };
    sync_history: Run[];
}
interface Integration { id: number; name: string; key_prefix: string; is_active: boolean; last_used_at: string | null; created_at: string }

const dt = (iso?: string | null) => (iso ? new Date(iso).toLocaleString('tr-TR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—');

function Section({ icon, title, sub, children }: { icon: React.ReactNode; title: string; sub?: string; children: React.ReactNode }) {
    return (
        <section className="bg-white rounded-xl border border-slate-200 shadow-sm">
            <div className="px-4 sm:px-5 pt-4 pb-3 border-b border-slate-100">
                <h2 className="text-sm font-semibold text-slate-800 flex items-center gap-2">{icon}{title}</h2>
                {sub && <p className="text-xs text-slate-500 mt-0.5">{sub}</p>}
            </div>
            <div className="p-4 sm:p-5 min-w-0">{children}</div>
        </section>
    );
}

export default function IntegrationsPage() {
    const { activeProject } = useProjectStore();
    const [sync, setSync] = useState<SyncStatus | null>(null);
    const [settings, setSettings] = useState<CrmSettings | null>(null);
    const [users, setUsers] = useState<{ id: number; name: string }[]>([]);
    const [keys, setKeys] = useState<Integration[] | null>(null);
    const [newKey, setNewKey] = useState<string | null>(null);
    const [keyName, setKeyName] = useState('n8n');
    const [saving, setSaving] = useState(false);
    const [syncing, setSyncing] = useState(false);

    const load = useCallback(async () => {
        const [s, c, u] = await Promise.all([
            api.get('/leads/sheet-sync').catch(() => null),
            api.get('/crm/settings').catch(() => null),
            api.get('/leads/assignees').catch(() => null),
        ]);
        setSync(s?.data.data ?? null);
        setSettings(c?.data.data ?? null);
        setUsers(u?.data.data ?? []);
        api.get('/integrations').then(r => setKeys(r.data.data)).catch(() => setKeys(null)); // yalnızca Admin
    }, []);

    useEffect(() => { if (activeProject) load(); }, [activeProject, load]);

    const save = async (patch: Partial<CrmSettings>) => {
        setSaving(true);
        try {
            const res = await api.put('/crm/settings', patch);
            setSettings(res.data.data);
            toast.success('Ayarlar kaydedildi.');
        } catch (e: unknown) {
            toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message || 'Kaydedilemedi.');
        } finally {
            setSaving(false);
        }
    };

    const syncNow = async () => {
        setSyncing(true);
        try {
            const before = sync?.last_check;
            await api.post('/leads/sheet-sync/run');
            for (let i = 0; i < 20; i++) {
                await new Promise(r => setTimeout(r, 3000));
                const st: SyncStatus = (await api.get('/leads/sheet-sync')).data.data;
                setSync(st);
                if (st.last_check !== before) { await load(); toast.success('Senkron tamamlandı.'); break; }
            }
        } catch (e: unknown) {
            toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message || 'Senkron başlatılamadı.');
        } finally {
            setSyncing(false);
        }
    };

    const createKey = async () => {
        try {
            const res = await api.post('/integrations', { name: keyName || 'Entegrasyon' });
            setNewKey(res.data.api_key);
            load();
        } catch { toast.error('Anahtar oluşturulamadı.'); }
    };
    const revokeKey = async (k: Integration) => {
        if (!confirm(`"${k.name}" anahtarı iptal edilsin mi? Bu anahtarı kullanan entegrasyon çalışmayı bırakır.`)) return;
        await api.delete(`/integrations/${k.id}`);
        load();
    };

    if (!activeProject) return <div className="p-10 text-center text-slate-500">Lütfen bir proje seçin.</div>;

    const a = settings?.assignment;
    const apiBase = (process.env.NEXT_PUBLIC_API_URL || '') + '/api/integrations/leads';

    return (
        <div className="max-w-4xl mx-auto w-full px-3 sm:px-4 pt-6 pb-10 space-y-5">
            <div>
                <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-slate-900">Entegrasyonlar ve CRM Ayarları</h1>
                <p className="text-sm text-slate-500 mt-1">{activeProject.name} projesi için lead akışı, atama ve uyarılar</p>
            </div>

            <Section icon={<SheetIcon className="w-4 h-4 text-emerald-600" />} title="Google Sheet senkronu" sub="Meta reklam lead'leri Sheet üzerinden her 10 dakikada otomatik aktarılır">
                {!sync ? <Loader2 className="w-4 h-4 animate-spin" /> : (
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
                            <div className="rounded-lg border p-3">
                                <p className="text-xs text-slate-500">Durum</p>
                                <p className="font-medium mt-0.5">
                                    {!sync.configured ? 'Kapalı: CRM_SHEET_ID tanımlı değil'
                                        : !sync.project_id ? 'Başlamadı: önce Fırsatlar > Meta / Sheet ile aktarım yapın'
                                        : sync.is_current_project ? 'Açık · bu proje' : `Açık · ${sync.project_name}`}
                                </p>
                            </div>
                            <div className="rounded-lg border p-3">
                                <p className="text-xs text-slate-500">Son kontrol</p>
                                <p className="font-medium mt-0.5">{dt(sync.last_check)}</p>
                                {sync.scheduler_ok === false && <p className="text-xs text-red-600 mt-1">25 dakikadır kontrol yok: zamanlayıcı çalışmıyor olabilir.</p>}
                            </div>
                            <div className="rounded-lg border p-3 flex flex-col justify-between">
                                <p className="text-xs text-slate-500">Elle çalıştır</p>
                                <Button size="sm" variant="outline" className="mt-1 gap-1.5" onClick={syncNow} disabled={syncing || !sync.project_id}>
                                    {syncing ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <RefreshCw className="w-3.5 h-3.5" />} Şimdi senkronla
                                </Button>
                            </div>
                        </div>
                        <div>
                            <p className="text-xs font-semibold text-slate-600 mb-2">Son senkronlar (değişiklik olan turlar)</p>
                            {(settings?.sync_history?.length ?? 0) === 0 ? <p className="text-xs text-slate-400">Henüz kayıt yok.</p> : (
                                <div className="overflow-x-auto"><table className="w-full min-w-[520px] text-xs">
                                    <thead className="text-slate-500"><tr className="border-b"><th className="text-left py-1.5">Zaman</th><th className="text-right">Yeni lead</th><th className="text-right">Güncellenen</th><th className="text-right">Not</th><th className="text-right">Test lead</th><th className="text-left pl-3">Sonuç</th></tr></thead>
                                    <tbody>
                                        {settings!.sync_history.map((r, i) => (
                                            <tr key={i} className="border-b last:border-0">
                                                <td className="py-1.5">{dt(r.at)}</td>
                                                <td className="text-right font-mono">{r.leads_created ?? '—'}</td>
                                                <td className="text-right font-mono">{r.leads_updated ?? '—'}</td>
                                                <td className="text-right font-mono">{r.notes_added ?? '—'}</td>
                                                <td className="text-right font-mono">{r.skipped_test_leads ?? '—'}</td>
                                                <td className="pl-3">{r.ok ? <span className="text-emerald-700 flex items-center gap-1"><CheckCircle2 className="w-3 h-3" />Tamam</span> : <span className="text-red-600 flex items-center gap-1" title={r.error}><XCircle className="w-3 h-3" />{r.error?.slice(0, 60)}</span>}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table></div>
                            )}
                        </div>
                    </div>
                )}
            </Section>

            <Section icon={<Users className="w-4 h-4 text-blue-600" />} title="Yeni lead ataması" sub="Otomatik senkronla gelen yeni lead'ler kime atansın? Atanan kişiye bildirim gider.">
                {!a ? <Loader2 className="w-4 h-4 animate-spin" /> : (
                    <div className="space-y-3">
                        <Select value={a.strategy} onValueChange={v => save({ assignment: { ...a, strategy: v as CrmSettings['assignment']['strategy'] } })}>
                            <SelectTrigger className="w-full sm:w-96"><SelectValue /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="auto">Otomatik (projede tek satışçı varsa ona)</SelectItem>
                                <SelectItem value="fixed">Her zaman aynı kişiye</SelectItem>
                                <SelectItem value="round_robin">Sırayla dağıt (round robin)</SelectItem>
                                <SelectItem value="none">Atama yapma</SelectItem>
                            </SelectContent>
                        </Select>
                        {a.strategy === 'fixed' && (
                            <Select value={a.default_assignee_id ? String(a.default_assignee_id) : ''} onValueChange={v => save({ assignment: { ...a, default_assignee_id: Number(v) } })}>
                                <SelectTrigger className="w-full sm:w-96"><SelectValue placeholder="Kişi seçin" /></SelectTrigger>
                                <SelectContent>{users.map(u => <SelectItem key={u.id} value={String(u.id)}>{u.name}</SelectItem>)}</SelectContent>
                            </Select>
                        )}
                        {a.strategy === 'round_robin' && (
                            <div className="flex flex-wrap gap-2">
                                {users.map(u => {
                                    const on = a.assignee_pool.includes(u.id);
                                    return (
                                        <button key={u.id} onClick={() => save({ assignment: { ...a, assignee_pool: on ? a.assignee_pool.filter(x => x !== u.id) : [...a.assignee_pool, u.id] } })}
                                            className={`text-xs px-2.5 py-1.5 rounded-md border ${on ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200'}`}>
                                            {u.name}
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                        <p className="text-xs text-slate-500">Kimseye atanmayan yeni lead&apos;ler için yöneticilere her senkronda tek bir özet bildirim gider.</p>
                    </div>
                )}
            </Section>

            <Section icon={<Clock className="w-4 h-4 text-red-600" />} title="Aranmayan lead uyarısı" sub="Yeni lead belirlenen sürede aranmazsa yöneticilere ve atanan kişiye bildirim gider (09:00–20:00 arası).">
                {!settings ? <Loader2 className="w-4 h-4 animate-spin" /> : (
                    <div className="flex flex-wrap items-center gap-3 text-sm">
                        <label className="flex items-center gap-2">
                            <input type="checkbox" checked={settings.sla_enabled} onChange={e => save({ sla_enabled: e.target.checked })} /> Uyarı açık
                        </label>
                        <span className="text-slate-500">Süre:</span>
                        {[15, 30, 60, 120].map(m => (
                            <button key={m} onClick={() => save({ sla_minutes: m })} disabled={saving}
                                className={`text-xs px-2.5 py-1.5 rounded-md border ${settings.sla_minutes === m ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600 border-slate-200'}`}>
                                {m < 60 ? `${m} dk` : `${m / 60} saat`}
                            </button>
                        ))}
                    </div>
                )}
            </Section>

            {keys !== null && (
                <Section icon={<KeyRound className="w-4 h-4 text-violet-600" />} title="API anahtarları (n8n, Zapier, Make)" sub="Sheet yerine doğrudan CRM'e lead göndermek için. Anahtar yalnızca oluşturulduğunda bir kez gösterilir.">
                    <div className="space-y-3 text-sm">
                        <div className="rounded-lg bg-slate-50 border p-3 text-xs space-y-1">
                            <p className="break-all"><b>Adres:</b> <code>POST {apiBase}</code></p>
                            <p><b>Başlık:</b> <code>X-Api-Key: bc_…</code></p>
                            <p className="break-words"><b>Gövde (JSON):</b> <code>{'{ "full_name", "phone", "email", "external_id", "platform", "campaign_name", "ad_name", "note" }'}</code></p>
                        </div>
                        {newKey && (
                            <div className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs">
                                <p className="font-medium text-amber-900">Yeni anahtar (şimdi kopyalayın, bir daha gösterilmez):</p>
                                <div className="flex items-center gap-2 mt-1">
                                    <code className="break-all">{newKey}</code>
                                    <Button size="icon-sm" variant="outline" onClick={() => navigator.clipboard?.writeText(newKey).then(() => toast.success('Kopyalandı.'))}><Copy className="w-3.5 h-3.5" /></Button>
                                </div>
                            </div>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <Input value={keyName} onChange={e => setKeyName(e.target.value)} placeholder="Anahtar adı" className="w-full sm:w-60" />
                            <Button onClick={createKey}>Anahtar oluştur</Button>
                        </div>
                        {keys.length > 0 && (
                            <div className="overflow-x-auto"><table className="w-full min-w-[480px] text-xs">
                                <thead className="text-slate-500"><tr className="border-b"><th className="text-left py-1.5">Ad</th><th className="text-left">Anahtar</th><th className="text-left">Son kullanım</th><th className="text-left">Durum</th><th /></tr></thead>
                                <tbody>
                                    {keys.map(k => (
                                        <tr key={k.id} className="border-b last:border-0">
                                            <td className="py-1.5">{k.name}</td>
                                            <td className="font-mono">{k.key_prefix}…</td>
                                            <td>{dt(k.last_used_at)}</td>
                                            <td>{k.is_active ? 'Aktif' : 'İptal edildi'}</td>
                                            <td className="text-right">{k.is_active && <Button size="icon-sm" variant="outline" onClick={() => revokeKey(k)}><Trash2 className="w-3.5 h-3.5 text-red-600" /></Button>}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table></div>
                        )}
                    </div>
                </Section>
            )}
        </div>
    );
}
