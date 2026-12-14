'use client';

import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import api from '@/lib/api';
import { toast } from 'sonner';
import { AccountPicker } from '@/components/accounting/AccountPicker';
import { CustomerPicker } from '@/components/contracts/CustomerPicker';
import { ContractPaper } from '@/components/contracts/ContractPaper';
import { CONTRACT_TYPES, PLAN_METHODS, UNIT_STATUS, apiError, customerName, unitLabel } from '@/lib/contracts';
import { num, tl, todayISO } from '@/lib/accounting';
import { AlertTriangle, ArrowLeft, Check, Loader2, Plus, Trash2, Wand2, FileText } from 'lucide-react';

/* eslint-disable @typescript-eslint/no-explicit-any */

type Row = Record<string, any>;
const inp = 'w-full h-9 px-2.5 border rounded-md text-sm bg-white';
const lbl = 'text-xs text-slate-500';

function Section({ n, title, children, hint }: { n: number; title: string; children: React.ReactNode; hint?: string }) {
    return (
        <section className="bg-white rounded-xl border p-4 space-y-3">
            <div><h2 className="text-sm font-semibold flex items-center gap-2"><span className="w-5 h-5 rounded-full bg-slate-900 text-white text-[11px] flex items-center justify-center">{n}</span>{title}</h2>
                {hint && <p className="text-xs text-slate-500 mt-0.5 ml-7">{hint}</p>}</div>
            {children}
        </section>
    );
}

function addMonths(iso: string, m: number) { const d = new Date(iso + 'T12:00:00'); d.setMonth(d.getMonth() + m); return d.toISOString().slice(0, 10); }

export function ContractWizard({ contractId, initial }: { contractId?: number; initial?: Record<string, string | null> }) {
    const router = useRouter();
    const [templates, setTemplates] = useState<any[]>([]);
    const [tpl, setTpl] = useState<any>(null);
    const [units, setUnits] = useState<any[]>([]);
    const [d, setD] = useState<Row>({ contract_date: todayISO(), status: 'draft', mark_unit: true, party: {}, parties: [], payment_plan: [], barter_units: [], distribution: [], fields: {}, unit_overrides: {} });
    const [typeFilter, setTypeFilter] = useState<string>(initial?.type || '');
    const [preview, setPreview] = useState<{ html: string; missing: Record<string, string> }>({ html: '', missing: {} });
    const [busy, setBusy] = useState(false);
    const [loading, setLoading] = useState(!!contractId);
    const [customer, setCustomer] = useState<any>(null);
    const [account, setAccount] = useState<any>(null);
    const [gen, setGen] = useState({ down: '', count: '12', first: addMonths(todayISO(), 1), every: '1' });
    const [contractNo, setContractNo] = useState('');
    const set = (patch: Row) => setD(x => ({ ...x, ...patch }));
    const setIn = (k: string, patch: Row) => setD(x => ({ ...x, [k]: { ...(x[k] || {}), ...patch } }));

    // Şablonlar ve daireler
    useEffect(() => {
        api.get('/contract-templates').then(r => setTemplates(r.data.data || [])).catch(() => toast.error('Şablonlar yüklenemedi.'));
        api.get('/units').then(r => setUnits(Array.isArray(r.data) ? r.data : r.data.data || [])).catch(() => {});
    }, []);

    const pickTemplate = useCallback(async (id: number, keepFields = false) => {
        const r = await api.get(`/contract-templates/${id}`);
        const t = r.data.data;
        setTpl(t);
        setTypeFilter(t.type);
        setD(x => {
            const f: Row = keepFields ? { ...(x.fields || {}) } : {};
            for (const def of t.fields || []) if (f[def.key] === undefined || f[def.key] === null) f[def.key] = def.default ?? '';
            return { ...x, template_id: t.id, fields: f };
        });
    }, []);

    // Başlangıç: düzenleme, kopyalama veya hazır parametreler
    useEffect(() => {
        (async () => {
            try {
                if (contractId) {
                    const r = await api.get(`/contracts/${contractId}/document`);
                    const c = r.data.data;
                    setContractNo(c.contract_no);
                    const v = c.variables || {};
                    setD(x => ({ ...x, ...v, status: c.status, title: c.title, template_id: c.template_id, customer_id: c.customer_id, accounting_account_id: c.accounting_account_id, unit_id: c.unit_id, total_value: c.total_value }));
                    if (c.template_id) await pickTemplate(c.template_id, true);
                    return;
                }
                if (initial?.from) {
                    const r = await api.get(`/contracts/${initial.from}/duplicate`);
                    const v = r.data.data || {};
                    setD(x => ({ ...x, ...v, contract_date: todayISO(), status: 'draft' }));
                    if (v.template_id) await pickTemplate(v.template_id, true);
                    return;
                }
                const patch: Row = {};
                if (initial?.customer_id) patch.customer_id = Number(initial.customer_id);
                if (initial?.account_id) patch.accounting_account_id = Number(initial.account_id);
                if (initial?.unit_id) patch.unit_id = Number(initial.unit_id);
                if (Object.keys(patch).length) set(patch);
                if (initial?.template_id) await pickTemplate(Number(initial.template_id));
            } catch { toast.error('Sözleşme bilgileri yüklenemedi.'); } finally { setLoading(false); }
        })();
    }, [contractId, initial, pickTemplate]);

    // Türe göre ilk uygun şablonu öner
    useEffect(() => {
        if (tpl || !typeFilter || !templates.length || contractId || initial?.from || initial?.template_id) return;
        const first = templates.find(t => t.type === typeFilter);
        if (first) pickTemplate(first.id);
    }, [typeFilter, templates, tpl, contractId, initial, pickTemplate]);

    const type: string = tpl?.type || typeFilter || 'other';
    const unit = units.find(u => u.id === d.unit_id);
    const planTotal = (d.payment_plan || []).reduce((s: number, r: Row) => s + num(r.amount), 0);
    const barterTotal = (d.barter_units || []).reduce((s: number, r: Row) => s + num(r.value), 0);

    // Canlı önizleme (gecikmeli)
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    useEffect(() => {
        if (!d.template_id) return;
        if (timer.current) clearTimeout(timer.current);
        timer.current = setTimeout(() => {
            api.post('/contracts/compose/preview', { ...payload(d), contract_id: contractId }).then(r => setPreview(r.data.data)).catch(() => {});
        }, 600);
        return () => { if (timer.current) clearTimeout(timer.current); };
    }, [d, contractId]);

    const save = async (status?: string) => {
        if (!d.template_id) { toast.error('Şablon seçin.'); return; }
        if (type === 'customer_sale' && !d.unit_id) { toast.error('Satılacak daireyi seçin.'); return; }
        if (type === 'customer_sale' && !d.customer_id && !d.party?.ad_soyad) { toast.error('Müşteri seçin veya alıcı adını yazın.'); return; }
        if (['contractor', 'supplier'].includes(type) && !d.accounting_account_id && !d.party?.unvan) { toast.error('Cari (taşeron / tedarikçi) seçin.'); return; }
        if (type === 'land_share' && !(d.parties || []).some((p: Row) => p.ad_soyad)) { toast.error('En az bir arsa sahibi girin.'); return; }
        setBusy(true);
        try {
            const body = payload({ ...d, status: status ?? d.status });
            const r = contractId ? await api.put(`/contracts/${contractId}/compose`, body) : await api.post('/contracts/compose', body);
            toast.success(r.data.message || 'Kaydedildi.');
            router.push(`/contracts/${r.data.data.id}`);
        } catch (e) { toast.error(apiError(e, 'Kaydedilemedi.')); } finally { setBusy(false); }
    };

    // Ödeme planı üretici: peşinat + eşit taksit
    const generate = () => {
        const total = num(d.total_value);
        if (!total) { toast.error('Önce toplam bedeli girin.'); return; }
        const paidRows = (d.payment_plan || []).filter((r: Row) => r.status === 'paid');
        const paid = paidRows.reduce((s: number, r: Row) => s + num(r.amount), 0);
        const down = num(gen.down);
        const n = Math.max(0, Math.floor(num(gen.count)));
        const rest = total - paid - down;
        if (rest < 0) { toast.error('Peşinat ve ödenenler bedeli aşıyor.'); return; }
        const rows: Row[] = [...paidRows];
        if (down > 0) rows.push({ label: 'Peşinat', date: d.contract_date || todayISO(), amount: down, method: 'bank', status: 'pending' });
        if (n > 0 && rest > 0) {
            const each = Math.floor((rest / n) * 100) / 100;
            for (let i = 0; i < n; i++) rows.push({ label: `${i + 1}. taksit`, date: addMonths(gen.first, i * Math.max(1, num(gen.every))), amount: i === n - 1 ? Math.round((rest - each * (n - 1)) * 100) / 100 : each, method: 'bank', status: 'pending' });
        } else if (rest > 0) rows.push({ label: 'Kalan ödeme', date: gen.first, amount: rest, method: 'bank', status: 'pending' });
        set({ payment_plan: rows });
    };

    const listTemplates = templates.filter(t => !typeFilter || t.type === typeFilter);
    const ownerNames = useMemo(() => (d.parties || []).map((p: Row) => p.ad_soyad).filter(Boolean), [d.parties]);
    const missing = Object.entries(preview.missing || {});

    if (loading) return <div className="flex justify-center py-24"><Loader2 className="w-7 h-7 animate-spin text-slate-400" /></div>;

    return (
        <div className="max-w-[1700px] mx-auto w-full px-3 sm:px-4 pt-5 pb-0">
            <div className="flex items-center gap-3 mb-4">
                <button onClick={() => router.back()} className="p-1.5 rounded hover:bg-slate-100 shrink-0"><ArrowLeft className="w-5 h-5" /></button>
                <div className="min-w-0">
                    <h1 className="text-lg sm:text-xl font-bold break-words">{contractId ? `Sözleşmeyi düzenle · ${contractNo}` : 'Yeni sözleşme'}</h1>
                    <p className="text-xs text-slate-500">Bilgileri doldurun; metin sağda canlı oluşur. Kaydettikten sonra metni serbestçe düzenleyebilir, PDF veya Word alabilirsiniz.</p>
                </div>
            </div>

            <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,560px)_minmax(0,1fr)] gap-5 items-start">
                <div className="space-y-4 min-w-0">
                    <Section n={1} title="Sözleşme türü ve şablon">
                        <div className="flex flex-wrap gap-1.5">
                            {Object.entries(CONTRACT_TYPES).map(([k, l]) => (
                                <button key={k} type="button" disabled={!!contractId} onClick={() => { setTypeFilter(k); setTpl(null); set({ template_id: null }); }}
                                    className={`text-xs px-3 py-1.5 rounded-md border ${type === k ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-600'} disabled:opacity-60`}>{l}</button>
                            ))}
                        </div>
                        <div className="space-y-1.5">
                            {listTemplates.map(t => (
                                <button key={t.id} type="button" onClick={() => pickTemplate(t.id, true)}
                                    className={`w-full text-left border rounded-lg px-3 py-2 ${d.template_id === t.id ? 'border-blue-500 bg-blue-50' : 'hover:bg-slate-50'}`}>
                                    <p className="text-sm font-medium flex items-center gap-1.5">{d.template_id === t.id && <Check className="w-4 h-4 text-blue-600" />}{t.name}</p>
                                    {t.description && <p className="text-xs text-slate-500 line-clamp-2">{t.description}</p>}
                                </button>
                            ))}
                            {listTemplates.length === 0 && <p className="text-xs text-slate-500">Bu türde şablon yok. Şablonlar ekranından ekleyebilirsiniz.</p>}
                        </div>
                    </Section>

                    {tpl && <>
                        <Section n={2} title={type === 'customer_sale' ? 'Alıcı' : type === 'land_share' ? 'Arsa sahipleri' : 'Karşı taraf (cari)'}
                            hint={type === 'land_share' ? 'Tüm hissedarları ekleyin; tablo ve imza alanı buradan oluşur.' : 'Kayıttaki bilgiler otomatik gelir; sözleşmeye özel değiştirmek isterseniz alanlara yazın.'}>
                            {type === 'customer_sale' && <>
                                <CustomerPicker value={d.customer_id ?? null} onChange={(id, c) => { set({ customer_id: id }); setCustomer(c ?? null); }} />
                                <PartyFields d={d} setIn={setIn} keys={[['ad_soyad', 'Ad soyad', customer ? customerName(customer) : ''], ['tc_no', 'T.C. kimlik no', customer?.type === 'individual' ? customer?.tax_number : ''],
                                    ['telefon', 'Telefon', customer?.phone], ['eposta', 'E-posta', customer?.email], ['adres', 'Adres (tebligat)', customer?.address]]} />
                            </>}
                            {['contractor', 'supplier', 'other'].includes(type) && <>
                                <AccountPicker value={d.accounting_account_id ?? null} type="supplier" onChange={(id, a) => { set({ accounting_account_id: id }); setAccount(a ?? null); }} placeholder="Taşeron / tedarikçi seçin…" />
                                <PartyFields d={d} setIn={setIn} keys={[['unvan', 'Unvan', account?.name], ['yetkili', 'Yetkili', account?.contact_person], ['vergi_no', 'Vergi no / TCKN', account?.tax_number],
                                    ['vergi_dairesi', 'Vergi dairesi', account?.tax_office], ['telefon', 'Telefon', account?.phone], ['iban', 'IBAN', account?.iban], ['adres', 'Adres', account?.address]]} />
                            </>}
                            {type === 'land_share' && <Repeater rows={d.parties || []} onChange={rows => set({ parties: rows })} empty={{ ad_soyad: '', tc_no: '', adres: '', telefon: '', pay: '' }} addLabel="Arsa sahibi ekle"
                                cols={[['ad_soyad', 'Ad soyad', 'flex-[2]'], ['tc_no', 'T.C. no', 'flex-[1.3]'], ['pay', 'Hisse', 'w-20'], ['adres', 'Adres', 'basis-full'], ['telefon', 'Telefon', 'flex-1']]} />}
                        </Section>

                        {type === 'customer_sale' && (
                            <Section n={3} title="Satılan daire" hint="Satıştaki daireler önce listelenir. Rezerve veya satılmış daireler de seçilebilir.">
                                <UnitSelect units={units} value={d.unit_id} onChange={u => set({ unit_id: u?.id ?? null, ...(u?.list_price && !num(d.total_value) ? { total_value: Number(u.list_price) } : {}) })} />
                                {unit && <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                    <label className="space-y-1"><span className={lbl}>Satış kodu</span><input className={inp} value={d.unit_overrides?.kod ?? ''} placeholder={unitLabel(unit).split(' · ')[0]} onChange={e => setIn('unit_overrides', { kod: e.target.value })} /></label>
                                    <label className="space-y-1"><span className={lbl}>Cephe</span><input className={inp} value={d.unit_overrides?.cephe ?? ''} placeholder="ör. Güney / Göl" onChange={e => setIn('unit_overrides', { cephe: e.target.value })} /></label>
                                    <label className="space-y-1"><span className={lbl}>Net m²</span><input className={inp} value={d.unit_overrides?.net_m2 ?? ''} placeholder={unit.net_area ? String(Number(unit.net_area)) : ''} onChange={e => setIn('unit_overrides', { net_m2: e.target.value })} /></label>
                                </div>}
                            </Section>
                        )}
                        {['contractor', 'supplier'].includes(type) && (
                            <Section n={3} title="Daire karşılığı ödeme (barter)" hint="Taşerona verilecek daireler. Bedelleri hakedişlerden mahsup edilir. Sözleşme imzalanınca daireler rezerve edilir.">
                                <UnitRows units={units} rows={d.barter_units || []} onChange={rows => set({ barter_units: rows })} valueKey="value" valueLabel="Mahsup bedeli" />
                                {barterTotal > 0 && <p className="text-xs text-slate-600 text-right">Daire toplamı: <b>{tl(barterTotal)}</b></p>}
                            </Section>
                        )}
                        {type === 'land_share' && (
                            <Section n={3} title="Bağımsız bölüm dağıtım listesi" hint="Arsa sahiplerine düşen daireleri seçin. Sözleşme imzalanınca bu daireler satışa kapatılır.">
                                <DistributionRows units={units} rows={d.distribution || []} owners={ownerNames} onChange={rows => set({ distribution: rows })} />
                            </Section>
                        )}

                        <Section n={4} title="Bedel ve tarihler">
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                {type !== 'land_share' && <label className="space-y-1 sm:col-span-2"><span className={lbl}>{type === 'customer_sale' ? 'Satış bedeli (KDV dahil, ₺)' : 'Sözleşme bedeli (₺)'}</span>
                                    <input className={`${inp} text-right font-mono`} inputMode="decimal" value={d.total_value ?? ''} onChange={e => set({ total_value: e.target.value })} />
                                    {num(d.total_value) > 0 && <span className="text-[11px] text-slate-500">{tl(num(d.total_value))}{unit?.list_price ? ` · liste fiyatı ${tl(Number(unit.list_price), 0)}` : ''}</span>}</label>}
                                <label className="space-y-1"><span className={lbl}>Sözleşme tarihi</span><input type="date" className={inp} value={d.contract_date ?? ''} onChange={e => set({ contract_date: e.target.value })} /></label>
                                {type !== 'customer_sale' && <label className="space-y-1"><span className={lbl}>İşe başlama</span><input type="date" className={inp} value={d.start_date ?? ''} onChange={e => set({ start_date: e.target.value })} /></label>}
                                <label className="space-y-1"><span className={lbl}>{type === 'customer_sale' ? 'Teslim tarihi (boşsa proje ayarı)' : 'İş bitim / teslim'}</span><input type="date" className={inp} value={d.end_date ?? ''} onChange={e => set({ end_date: e.target.value })} /></label>
                            </div>
                            {type === 'customer_sale' && <label className="flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" checked={d.mark_unit !== false} onChange={e => set({ mark_unit: e.target.checked })} />
                                Daire durumunu güncelle (taslakta rezerve, imzalanınca satıldı ve müşteriye bağlı)</label>}
                        </Section>

                        {type !== 'land_share' && (
                            <Section n={5} title="Ödeme planı" hint="Plan, sözleşmede tablo olarak yer alır ve ödeme takibine taksit olarak aktarılır. Ödendi işaretli satırlar geçmiş tahsilatlardır.">
                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 items-end bg-slate-50 rounded-lg p-2">
                                    <label className="space-y-1"><span className={lbl}>Peşinat ₺</span><input className={`${inp} h-8 text-right`} value={gen.down} onChange={e => setGen(g => ({ ...g, down: e.target.value }))} /></label>
                                    <label className="space-y-1"><span className={lbl}>Taksit sayısı</span><input className={`${inp} h-8 text-right`} value={gen.count} onChange={e => setGen(g => ({ ...g, count: e.target.value }))} /></label>
                                    <label className="space-y-1"><span className={lbl}>İlk vade</span><input type="date" className={`${inp} h-8`} value={gen.first} onChange={e => setGen(g => ({ ...g, first: e.target.value }))} /></label>
                                    <button type="button" onClick={generate} className="h-8 text-xs rounded-md bg-slate-900 text-white flex items-center justify-center gap-1"><Wand2 className="w-3.5 h-3.5" /> Plan oluştur</button>
                                </div>
                                <div className="space-y-1.5">
                                    {(d.payment_plan || []).map((r: Row, i: number) => {
                                        const up = (p: Row) => set({ payment_plan: d.payment_plan.map((x: Row, j: number) => j === i ? { ...x, ...p } : x) });
                                        return (
                                            <div key={i} className="grid grid-cols-6 gap-1.5 items-center border-b border-slate-100 pb-1.5 sm:border-0 sm:pb-0 sm:flex sm:flex-wrap">
                                                <input className={`${inp} h-8 col-span-6 min-w-0 sm:flex-[1.4] sm:min-w-[110px]`} placeholder="Açıklama" value={r.label ?? ''} onChange={e => up({ label: e.target.value })} />
                                                <input type="date" className={`${inp} h-8 col-span-3 min-w-0 sm:w-[135px]`} value={r.date ?? ''} onChange={e => up({ date: e.target.value })} />
                                                <input className={`${inp} h-8 col-span-3 min-w-0 sm:w-[115px] text-right font-mono`} inputMode="decimal" placeholder="Tutar" value={r.amount ?? ''} onChange={e => up({ amount: e.target.value })} />
                                                <select className={`${inp} h-8 col-span-3 min-w-0 sm:w-[118px]`} value={r.method ?? 'bank'} onChange={e => up({ method: e.target.value })}>{Object.entries(PLAN_METHODS).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
                                                <button type="button" onClick={() => up({ status: r.status === 'paid' ? 'pending' : 'paid' })} className={`h-8 px-2 col-span-2 text-[11px] rounded-md border ${r.status === 'paid' ? 'bg-emerald-600 text-white border-emerald-600' : 'text-slate-500'}`}>{r.status === 'paid' ? 'Ödendi' : 'Ödenecek'}</button>
                                                <button type="button" onClick={() => set({ payment_plan: d.payment_plan.filter((_: Row, j: number) => j !== i) })} className="p-1.5 text-red-500 justify-self-end"><Trash2 className="w-4 h-4" /></button>
                                            </div>
                                        );
                                    })}
                                    <button type="button" onClick={() => set({ payment_plan: [...(d.payment_plan || []), { label: (d.payment_plan?.length ? `${d.payment_plan.length + 1}. ödeme` : 'Kapora'), date: todayISO(), amount: '', method: 'cash', status: 'pending' }] })}
                                        className="text-xs text-blue-700 flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> Satır ekle</button>
                                </div>
                                {(d.payment_plan || []).length > 0 && (
                                    <p className={`text-xs text-right ${num(d.total_value) && Math.abs(planTotal + (type === 'customer_sale' ? 0 : barterTotal) - num(d.total_value)) > 0.01 ? 'text-amber-700' : 'text-slate-600'}`}>
                                        Plan toplamı <b>{tl(planTotal)}</b>{type !== 'customer_sale' && barterTotal ? ` + daireler ${tl(barterTotal)}` : ''} · bedel {tl(num(d.total_value))}
                                    </p>
                                )}
                            </Section>
                        )}

                        {(tpl.fields || []).length > 0 && (
                            <Section n={6} title="Sözleşmeye özel şartlar" hint="Şablonun varsayılan değerleriyle dolu gelir. Değiştirdiğinizde metin anında güncellenir.">
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    {tpl.fields.map((f: Row) => (
                                        <label key={f.key} className={`space-y-1 ${f.type === 'textarea' ? 'sm:col-span-2' : ''}`}>
                                            <span className={lbl}>{f.label}</span>
                                            {f.type === 'textarea'
                                                ? <textarea className="w-full border rounded-md text-sm p-2 min-h-[90px] font-mono text-[12px]" value={d.fields?.[f.key] ?? ''} onChange={e => setIn('fields', { [f.key]: e.target.value })} />
                                                : <input type={f.type === 'date' ? 'date' : 'text'} className={inp} value={d.fields?.[f.key] ?? ''} onChange={e => setIn('fields', { [f.key]: e.target.value })} />}
                                            {f.help && <span className="text-[11px] text-slate-500">{f.help}</span>}
                                        </label>
                                    ))}
                                </div>
                            </Section>
                        )}

                        <Section n={7} title="Kayıt bilgileri">
                            <label className="space-y-1 block"><span className={lbl}>Başlık (boşsa otomatik)</span><input className={inp} value={d.title ?? ''} onChange={e => set({ title: e.target.value })} /></label>
                            <label className="space-y-1 block"><span className={lbl}>İç not</span><textarea className="w-full border rounded-md text-sm p-2 min-h-[60px]" value={d.description ?? ''} onChange={e => set({ description: e.target.value })} /></label>
                        </Section>
                    </>}
                </div>

                <div className="xl:sticky xl:top-4 space-y-2 min-w-0">
                    {missing.length > 0 && (
                        <div className="bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 text-xs text-amber-800">
                            <p className="font-semibold flex items-center gap-1"><AlertTriangle className="w-3.5 h-3.5" /> Eksik bilgiler ({missing.length}) — boş kalırsa metinde noktalı boşluk olur</p>
                            <p className="mt-0.5">{missing.map(([, l]) => l).join(' · ')}</p>
                            {missing.some(([k]) => k.startsWith('firma.') || k.startsWith('proje.')) && <p className="mt-1">Firma ve proje bilgileri <a href="/contracts/templates?settings=1" target="_blank" className="underline font-medium">Sözleşme bilgileri</a> ekranından bir kez girilir.</p>}
                        </div>
                    )}
                    {d.template_id ? <div className="xl:max-h-[calc(100vh-140px)] xl:overflow-y-auto rounded-xl"><ContractPaper html={preview.html} /></div>
                        : <div className="bg-white border rounded-xl p-8 sm:p-16 text-center text-sm text-slate-500"><FileText className="w-8 h-8 mx-auto mb-2 text-slate-300" />Şablon seçince sözleşme metni burada oluşur.</div>}
                </div>
            </div>

            {tpl && (
                <div className="sticky bottom-0 z-40 mt-5 -mx-3 sm:-mx-4 bg-white/95 backdrop-blur border-t px-3 sm:px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] flex flex-wrap justify-end gap-2">
                    <button onClick={() => router.back()} className="px-3 sm:px-4 py-2 text-xs sm:text-sm border rounded-md">Vazgeç</button>
                    {contractId ? <button disabled={busy} onClick={() => save()} className="px-3 sm:px-4 py-2 text-xs sm:text-sm rounded-md bg-slate-900 text-white">{busy ? 'Kaydediliyor…' : 'Güncelle ve metni yeniden oluştur'}</button> : <>
                        <button disabled={busy} onClick={() => save('draft')} className="px-3 sm:px-4 py-2 text-xs sm:text-sm rounded-md border bg-white">Taslak olarak kaydet</button>
                        <button disabled={busy} onClick={() => save('active')} className="px-3 sm:px-4 py-2 text-xs sm:text-sm rounded-md bg-emerald-600 text-white">{busy ? 'Kaydediliyor…' : 'Kaydet · imzalandı'}</button>
                    </>}
                </div>
            )}
        </div>
    );
}

function payload(d: Row): Row {
    const n = (v: any) => (v === '' || v === null || v === undefined ? null : num(v));
    return {
        ...d,
        total_value: n(d.total_value) ?? 0,
        start_date: d.start_date || null, end_date: d.end_date || null,
        payment_plan: (d.payment_plan || []).map((r: Row) => ({ ...r, amount: n(r.amount) ?? 0 })).filter((r: Row) => r.amount > 0 && r.date),
        barter_units: (d.barter_units || []).map((r: Row) => ({ ...r, value: n(r.value) ?? 0 })).filter((r: Row) => r.unit_id),
        distribution: (d.distribution || []).filter((r: Row) => r.unit_id || r.label),
        parties: (d.parties || []).filter((r: Row) => r.ad_soyad),
    };
}

function PartyFields({ d, setIn, keys }: { d: Row; setIn: (k: string, p: Row) => void; keys: [string, string, any][] }) {
    return (
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
            {keys.map(([k, l, ph]) => (
                <label key={k} className={`space-y-1 ${k === 'adres' ? 'sm:col-span-2' : ''}`}><span className={lbl}>{l}</span>
                    <input className={inp} placeholder={ph || ''} value={d.party?.[k] ?? ''} onChange={e => setIn('party', { [k]: e.target.value })} /></label>
            ))}
        </div>
    );
}

function Repeater({ rows, onChange, empty, cols, addLabel }: { rows: Row[]; onChange: (r: Row[]) => void; empty: Row; cols: [string, string, string][]; addLabel: string }) {
    return (
        <div className="space-y-2">
            {rows.map((r, i) => (
                <div key={i} className="border rounded-lg p-2 flex flex-wrap gap-1.5 relative">
                    {cols.map(([k, l, w]) => <input key={k} placeholder={l} className={`${inp} h-8 ${w}`} value={r[k] ?? ''} onChange={e => onChange(rows.map((x, j) => j === i ? { ...x, [k]: e.target.value } : x))} />)}
                    <button type="button" onClick={() => onChange(rows.filter((_, j) => j !== i))} className="p-1 text-red-500"><Trash2 className="w-4 h-4" /></button>
                </div>
            ))}
            <button type="button" onClick={() => onChange([...rows, { ...empty }])} className="text-xs text-blue-700 flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> {addLabel}</button>
        </div>
    );
}

const sortUnits = (units: any[]) => [...units].sort((a, b) => (a.status === 'available' ? 0 : 1) - (b.status === 'available' ? 0 : 1) || String(a.block?.name ?? '').localeCompare(String(b.block?.name ?? ''), 'tr') || Number(a.unit_no) - Number(b.unit_no));

function UnitSelect({ units, value, onChange }: { units: any[]; value: number | null; onChange: (u: any) => void }) {
    const [q, setQ] = useState('');
    const list = sortUnits(units).filter(u => !q || unitLabel(u).toLocaleLowerCase('tr').includes(q.toLocaleLowerCase('tr')));
    const sel = units.find(u => u.id === value);
    return (
        <div className="space-y-1.5">
            {sel && <div className="flex items-center justify-between gap-2 bg-blue-50 border border-blue-200 rounded-lg px-3 py-2 text-sm"><span className="min-w-0 break-words"><b>{unitLabel(sel)}</b>{sel.list_price ? ` · ${tl(Number(sel.list_price), 0)}` : ''}</span>
                <button type="button" onClick={() => onChange(null)} className="text-xs text-slate-500 shrink-0">Değiştir</button></div>}
            {!sel && <>
                <input className={inp} placeholder="Blok, daire no veya tip ara…" value={q} onChange={e => setQ(e.target.value)} />
                <div className="max-h-56 overflow-y-auto border rounded-lg divide-y">
                    {list.map(u => (
                        <button type="button" key={u.id} onClick={() => onChange(u)} className="w-full text-left px-3 py-1.5 text-sm hover:bg-blue-50 flex items-center justify-between gap-2">
                            <span className="min-w-0 truncate">{unitLabel(u)}</span>
                            <span className="flex items-center gap-2 shrink-0"><span className="text-xs text-slate-500 font-mono">{u.list_price ? tl(Number(u.list_price), 0) : ''}</span>
                                <span className={`text-[10px] px-1.5 rounded ${UNIT_STATUS[u.status]?.cls ?? ''}`}>{UNIT_STATUS[u.status]?.label ?? u.status}</span></span>
                        </button>
                    ))}
                    {list.length === 0 && <p className="p-3 text-xs text-slate-500">Daire bulunamadı. Daireleri Proje Yönetimi › Üniteler ekranından ekleyin.</p>}
                </div>
            </>}
        </div>
    );
}

function UnitRows({ units, rows, onChange, valueKey, valueLabel }: { units: any[]; rows: Row[]; onChange: (r: Row[]) => void; valueKey: string; valueLabel: string }) {
    const sorted = sortUnits(units);
    return (
        <div className="space-y-1.5">
            {rows.map((r, i) => (
                <div key={i} className="flex gap-1.5 items-center">
                    <select className={`${inp} h-8 flex-1 min-w-0`} value={r.unit_id ?? ''} onChange={e => {
                        const u = units.find(x => x.id === Number(e.target.value));
                        onChange(rows.map((x, j) => j === i ? { ...x, unit_id: u?.id ?? null, [valueKey]: x[valueKey] || (u?.list_price ? Number(u.list_price) : '') } : x));
                    }}>
                        <option value="">Daire seçin…</option>
                        {sorted.map(u => <option key={u.id} value={u.id}>{unitLabel(u)} — {UNIT_STATUS[u.status]?.label ?? u.status}</option>)}
                    </select>
                    <input className={`${inp} h-8 w-28 sm:w-36 shrink-0 text-right font-mono`} placeholder={valueLabel} value={r[valueKey] ?? ''} onChange={e => onChange(rows.map((x, j) => j === i ? { ...x, [valueKey]: e.target.value } : x))} />
                    <button type="button" onClick={() => onChange(rows.filter((_, j) => j !== i))} className="p-1 text-red-500"><Trash2 className="w-4 h-4" /></button>
                </div>
            ))}
            <button type="button" onClick={() => onChange([...rows, { unit_id: null, [valueKey]: '' }])} className="text-xs text-blue-700 flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> Daire ekle</button>
        </div>
    );
}

function DistributionRows({ units, rows, owners, onChange }: { units: any[]; rows: Row[]; owners: string[]; onChange: (r: Row[]) => void }) {
    const sorted = sortUnits(units);
    const used = new Set(rows.map(r => r.unit_id));
    return (
        <div className="space-y-1.5">
            {rows.map((r, i) => (
                <div key={i} className="flex flex-wrap gap-1.5 items-center">
                    <select className={`${inp} h-8 flex-[2] min-w-[min(200px,100%)]`} value={r.unit_id ?? ''} onChange={e => onChange(rows.map((x, j) => j === i ? { ...x, unit_id: Number(e.target.value) || null } : x))}>
                        <option value="">Daire seçin…</option>
                        {sorted.map(u => <option key={u.id} value={u.id} disabled={used.has(u.id) && u.id !== r.unit_id}>{unitLabel(u)}</option>)}
                    </select>
                    <select className={`${inp} h-8 flex-1 min-w-[140px]`} value={r.owner ?? ''} onChange={e => onChange(rows.map((x, j) => j === i ? { ...x, owner: e.target.value } : x))}>
                        <option value="">Hak sahibi…</option>
                        {owners.map(o => <option key={o} value={o}>{o}</option>)}
                        <option value="Yüklenici">Yüklenici</option>
                    </select>
                    <input className={`${inp} h-8 w-28`} placeholder="Cephe / not" value={r.note ?? ''} onChange={e => onChange(rows.map((x, j) => j === i ? { ...x, note: e.target.value } : x))} />
                    <button type="button" onClick={() => onChange(rows.filter((_, j) => j !== i))} className="p-1 text-red-500"><Trash2 className="w-4 h-4" /></button>
                </div>
            ))}
            <button type="button" onClick={() => onChange([...rows, { unit_id: null, owner: owners[0] ?? '', note: '' }])} className="text-xs text-blue-700 flex items-center gap-1"><Plus className="w-3.5 h-3.5" /> Bağımsız bölüm ekle</button>
        </div>
    );
}
