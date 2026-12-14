'use client';

import React, { useCallback, useEffect, useState } from 'react';
import { Lead, Offer } from '@/types/project.types';
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Badge } from '@/components/ui/badge';
import {
    User, MapPin, FileText, Download, Calendar, Pencil, Phone, Mail, PhoneCall,
    ArrowRightLeft, Flame, CalendarClock, Megaphone, Copy,
} from 'lucide-react';
import { useCrmStore } from '@/store/useCrmStore';
import {
    CONTACT_PREF_LABELS, PLATFORM_LABELS, PURPOSE_LABELS, fmtDateTime, leadDisplayName, outcomeLabel,
    statusDef, telLink,
} from '@/lib/crm';
import { OfferCreateModal } from '@/components/crm/OfferCreateModal';
import { LeadCreateModal } from '@/components/crm/LeadCreateModal';
import { LogCallModal } from '@/components/crm/LogCallModal';
import { LeadTransferDialog } from '@/components/crm/LeadTransferDialog';
import { LeadTimeline, TimelineItem } from '@/components/crm/LeadTimeline';
import { WhatsAppButton } from '@/components/crm/WhatsAppButton';
import { Button } from '@/components/ui/button';
import api from '@/lib/api';
import { toast } from 'sonner';

interface LeadDetailPanelProps {
    lead: Lead | null;
    open: boolean;
    onClose: () => void;
    /** Lead güncellendiğinde / aktarıldığında listeyi veya Kanban'ı yenilemek için */
    onChanged?: () => void;
}

const fmtMoney = (amount?: number) => {
    if (!amount) return 'Belirtilmemiş';
    return new Intl.NumberFormat('tr-TR', { style: 'currency', currency: 'TRY', minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(amount);
};

function InfoRow({ icon, label, value }: { icon: React.ReactNode; label: string; value?: React.ReactNode }) {
    if (value === undefined || value === null || value === '') return null;
    return (
        <div className="flex items-start gap-3">
            <span className="text-slate-400 mt-0.5 shrink-0">{icon}</span>
            <div className="min-w-0">
                <div className="text-sm font-medium text-slate-800 break-words">{value}</div>
                <p className="text-xs text-slate-500">{label}</p>
            </div>
        </div>
    );
}

export function LeadDetailPanel({ lead: initialLead, open, onClose, onChanged }: LeadDetailPanelProps) {
    const { refreshBoard } = useCrmStore();
    const [lead, setLead] = useState<Lead | null>(initialLead);
    const [timeline, setTimeline] = useState<TimelineItem[]>([]);
    const [timelineLoading, setTimelineLoading] = useState(false);
    const [logOpen, setLogOpen] = useState(false);
    const [transferOpen, setTransferOpen] = useState(false);

    useEffect(() => { setLead(initialLead); }, [initialLead]);

    const leadId = initialLead?.id;

    const load = useCallback(async () => {
        if (!leadId) return;
        setTimelineLoading(true);
        try {
            const [leadRes, tlRes] = await Promise.all([
                api.get(`/leads/${leadId}`),
                api.get(`/leads/${leadId}/timeline`),
            ]);
            setLead(leadRes.data.data);
            setTimeline(tlRes.data.data || []);
        } catch {
            toast.error('Lead ayrıntıları yüklenemedi.');
        } finally {
            setTimelineLoading(false);
        }
    }, [leadId]);

    useEffect(() => { if (open) load(); }, [open, load]);

    const changed = () => { load(); refreshBoard(); onChanged?.(); };

    if (!lead) return null;

    const def = statusDef(lead.status);
    const phone = lead.phone || lead.customer?.phone;
    const email = lead.email || lead.customer?.email;
    const tel = telLink(phone);
    const overdue = lead.next_follow_up_at && new Date(lead.next_follow_up_at).getTime() < Date.now();
    const offers: Offer[] = lead.offers ?? [];
    const answers = lead.form_answers ?? {};

    const copyPhone = () => {
        if (!phone) return;
        navigator.clipboard?.writeText(phone).then(() => toast.success('Telefon kopyalandı.'));
    };

    return (
        <Sheet open={open} onOpenChange={onClose}>
            <SheetContent className="w-full sm:max-w-[1000px] p-0 flex flex-col h-full bg-slate-50/50">
                <div className="bg-white border-b pl-4 sm:pl-6 pr-14 sm:pr-16 py-4 sm:py-5 shrink-0 shadow-sm relative z-10">
                    <SheetHeader>
                        <div className="flex items-start gap-4">
                            <div className="bg-slate-100 p-3 rounded-xl shrink-0">
                                <User className="h-7 w-7 text-primary" />
                            </div>
                            <div className="flex-1 min-w-0">
                                <SheetTitle className="text-xl sm:text-2xl font-bold text-slate-800 leading-tight flex items-center gap-2">
                                    {lead.priority === 'high' && <Flame className="w-5 h-5 text-orange-500" />}
                                    <span className="truncate">{leadDisplayName(lead)}</span>
                                </SheetTitle>
                                <div className="flex flex-wrap items-center gap-2 mt-2 text-sm">
                                    <Badge className={`${def.badge} shadow-none font-medium`}>{def.label}</Badge>
                                    {lead.last_outcome && <Badge variant="outline" className="font-normal">{outcomeLabel(lead.last_outcome)}</Badge>}
                                    {(lead.contact_attempts ?? 0) > 0 && <span className="text-xs text-slate-500">{lead.contact_attempts} deneme</span>}
                                    {lead.next_follow_up_at && (
                                        <span className={`text-xs font-medium flex items-center gap-1 ${overdue ? 'text-red-600' : 'text-sky-700'}`}>
                                            <CalendarClock className="w-3.5 h-3.5" />
                                            {overdue ? 'Gecikmiş takip: ' : 'Takip: '}{fmtDateTime(lead.next_follow_up_at)}
                                        </span>
                                    )}
                                    {lead.assignee?.name && <span className="text-xs text-slate-500">· {lead.assignee.name}</span>}
                                    {lead.lost_reason && <span className="text-xs text-red-600">· {lead.lost_reason}</span>}
                                </div>
                                <div className="flex flex-wrap items-center gap-3 mt-2 text-sm">
                                    {phone && (
                                        <span className="flex items-center gap-1.5 font-mono text-slate-700">
                                            <Phone className="w-3.5 h-3.5 text-emerald-600" />
                                            {tel ? <a href={tel} className="hover:text-primary">{phone}</a> : phone}
                                            <button onClick={copyPhone} title="Kopyala" className="text-slate-400 hover:text-slate-600"><Copy className="w-3.5 h-3.5" /></button>
                                        </span>
                                    )}
                                    {email && (
                                        <a href={`mailto:${email}`} className="flex items-center gap-1.5 text-slate-600 hover:text-primary min-w-0 break-all">
                                            <Mail className="w-3.5 h-3.5" />{email}
                                        </a>
                                    )}
                                </div>
                            </div>
                        </div>
                    </SheetHeader>
                    <div className="mt-4 flex flex-wrap gap-2 justify-end">
                        <Button size="sm" className="gap-1.5" onClick={() => setLogOpen(true)}>
                            <PhoneCall className="w-3.5 h-3.5" /> Görüşme Kaydet
                        </Button>
                        {tel && (
                            <Button size="sm" variant="outline" className="gap-1.5" asChild>
                                <a href={tel}><Phone className="w-3.5 h-3.5" /> Ara</a>
                            </Button>
                        )}
                        <WhatsAppButton leadId={lead.id} fullName={leadDisplayName(lead)}
                            phoneNormalized={lead.phone_normalized || lead.customer?.phone_normalized} onSent={load} />
                        <Button size="sm" variant="outline" className="gap-1.5" onClick={() => setTransferOpen(true)}>
                            <ArrowRightLeft className="w-3.5 h-3.5" /> Başka Projeye Aktar
                        </Button>
                        <LeadCreateModal
                            editLead={lead}
                            onSuccess={changed}
                            trigger={
                                <Button variant="outline" size="sm" className="gap-1.5">
                                    <Pencil className="w-3.5 h-3.5" /> Düzenle
                                </Button>
                            }
                        />
                    </div>
                </div>

                <div className="flex-1 overflow-hidden flex flex-col bg-slate-50">
                    <Tabs defaultValue="timeline" className="h-full flex flex-col w-full">
                        <div className="px-4 sm:px-6 pt-3 bg-white border-b overflow-x-auto">
                            <TabsList className="bg-transparent border-b-0 gap-6 h-auto p-0 w-max justify-start">
                                {[['timeline', `Zaman Tüneli (${timeline.length})`], ['details', 'Kaynak ve Detaylar'], ['offers', `Teklifler (${offers.length})`]].map(([v, l]) => (
                                    <TabsTrigger key={v} value={v}
                                        className="data-[state=active]:bg-transparent data-[state=active]:border-b-2 data-[state=active]:border-primary rounded-none shadow-none pb-3 px-1 text-sm font-medium text-slate-500 data-[state=active]:text-primary">
                                        {l}
                                    </TabsTrigger>
                                ))}
                            </TabsList>
                        </div>

                        <div className="flex-1 overflow-hidden">
                            <ScrollArea className="h-full [&_[data-radix-scroll-area-viewport]>div]:!block">
                                <div className="p-4 sm:p-6">
                                    <TabsContent value="timeline" className="m-0">
                                        <LeadTimeline leadId={lead.id} items={timeline} loading={timelineLoading} onNoteAdded={load} />
                                    </TabsContent>

                                    <TabsContent value="details" className="m-0 space-y-6">
                                        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                            <div className="bg-white rounded-xl shadow-sm border border-slate-100 p-5 space-y-4">
                                                <h3 className="font-semibold text-slate-800 border-b border-slate-100 pb-2">Reklam ve Form</h3>
                                                <InfoRow icon={<Megaphone className="w-4 h-4" />} label="Kaynak" value={lead.source} />
                                                <InfoRow icon={<Megaphone className="w-4 h-4" />} label="Platform" value={lead.platform ? (PLATFORM_LABELS[lead.platform] ?? lead.platform) : undefined} />
                                                <InfoRow icon={<Megaphone className="w-4 h-4" />} label="Kampanya" value={lead.campaign_name} />
                                                <InfoRow icon={<Megaphone className="w-4 h-4" />} label="Reklam seti / Reklam" value={[lead.adset_name, lead.ad_name].filter(Boolean).join(' / ') || undefined} />
                                                <InfoRow icon={<FileText className="w-4 h-4" />} label="Form" value={lead.form_name} />
                                                <InfoRow icon={<Calendar className="w-4 h-4" />} label="Başvuru tarihi" value={fmtDateTime(lead.submitted_at || lead.created_at)} />
                                                {lead.transferred_from_project_id && (
                                                    <InfoRow icon={<ArrowRightLeft className="w-4 h-4" />} label="Aktarıldığı proje"
                                                        value={`${lead.transferred_from?.name ?? '#' + lead.transferred_from_project_id} · ${fmtDateTime(lead.transferred_at)}`} />
                                                )}
                                            </div>
                                            <div className="bg-white rounded-xl shadow-sm border border-slate-100 p-5 space-y-4">
                                                <h3 className="font-semibold text-slate-800 border-b border-slate-100 pb-2">İlgi ve Tercihler</h3>
                                                <InfoRow icon={<User className="w-4 h-4" />} label="Amaç" value={lead.purpose ? PURPOSE_LABELS[lead.purpose] : undefined} />
                                                <InfoRow icon={<Phone className="w-4 h-4" />} label="Görüşme tercihi" value={lead.contact_preference ? CONTACT_PREF_LABELS[lead.contact_preference] : undefined} />
                                                <InfoRow icon={<MapPin className="w-4 h-4" />} label="İlgilendiği birim"
                                                    value={lead.unit ? `Blok: ${(lead.unit as unknown as { block?: { name?: string } }).block?.name || '-'} / No: ${lead.unit.unit_no}` : undefined} />
                                                <InfoRow icon={<FileText className="w-4 h-4" />} label="Beklenen tutar" value={lead.expected_value ? fmtMoney(lead.expected_value) : undefined} />
                                                <InfoRow icon={<FileText className="w-4 h-4" />} label="Açıklama" value={lead.description ? <span className="whitespace-pre-wrap font-normal">{lead.description}</span> : undefined} />
                                                {(lead.tags?.length ?? 0) > 0 && (
                                                    <div className="flex flex-wrap gap-1">{lead.tags!.map(t => <Badge key={t} variant="outline">{t}</Badge>)}</div>
                                                )}
                                            </div>
                                        </div>
                                        {Object.keys(answers).length > 0 && (
                                            <div className="bg-white rounded-xl shadow-sm border border-slate-100 p-5">
                                                <h3 className="font-semibold text-slate-800 border-b border-slate-100 pb-2 mb-3">Form Cevapları</h3>
                                                <dl className="grid grid-cols-1 gap-2 text-sm">
                                                    {Object.entries(answers).map(([q, a]) => (
                                                        <div key={q}>
                                                            <dt className="text-xs text-slate-500">{q.replace(/_/g, ' ')}</dt>
                                                            <dd className="text-slate-800">{String(a).replace(/_/g, ' ')}</dd>
                                                        </div>
                                                    ))}
                                                </dl>
                                            </div>
                                        )}
                                    </TabsContent>

                                    <TabsContent value="offers" className="m-0">
                                        <div className="space-y-4">
                                            <div className="flex flex-wrap justify-between items-center gap-3 bg-white px-4 sm:px-5 py-3 rounded-lg border border-slate-200 shadow-sm">
                                                <div>
                                                    <h3 className="text-slate-800 font-semibold">Teklifler</h3>
                                                    <p className="text-xs text-slate-500">Müşteriye sunulan fiyatlandırmalar ve PDF dokümanları</p>
                                                </div>
                                                <OfferCreateModal lead={lead} onSuccess={changed} />
                                            </div>
                                            {offers.length === 0 ? (
                                                <div className="bg-white rounded-xl shadow-sm border border-slate-100 p-8 text-center text-slate-500">
                                                    Henüz bu fırsat için bir teklif oluşturulmadı.
                                                </div>
                                            ) : offers.map(offer => (
                                                <div key={offer.id} className="bg-white border hover:border-primary/30 transition-colors p-4 rounded-xl shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                                    <div className="flex items-start gap-4 min-w-0">
                                                        <div className="bg-primary/10 p-3 rounded-lg text-primary"><FileText className="w-6 h-6" /></div>
                                                        <div>
                                                            <div className="flex items-center gap-2 mb-1">
                                                                <h4 className="font-bold text-slate-800 text-sm">{offer.offer_no}</h4>
                                                                <Badge variant="outline" className="text-[10px] h-5 rounded-sm capitalize">{offer.status}</Badge>
                                                            </div>
                                                            <div className="flex flex-wrap text-xs text-slate-500 gap-x-4 gap-y-1">
                                                                <span className="flex items-center"><Calendar className="w-3 h-3 mr-1" /> O: {new Date(offer.created_at || '').toLocaleDateString('tr-TR')}</span>
                                                                <span className="flex items-center text-orange-500"><Calendar className="w-3 h-3 mr-1" /> S: {offer.valid_until ? new Date(offer.valid_until).toLocaleDateString('tr-TR') : '-'}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center justify-between sm:justify-end gap-4">
                                                        <div className="sm:text-right">
                                                            <p className="text-xs text-slate-500">Net Tutar</p>
                                                            <p className="font-bold text-slate-800">{fmtMoney(offer.final_price)}</p>
                                                        </div>
                                                        <Button variant="outline" size="sm" className="gap-2 text-primary hover:text-primary border-primary/20 hover:bg-primary/5"
                                                            onClick={() => window.open(`${process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api'}/offers/${offer.id}/pdf`, '_blank')}>
                                                            <Download className="w-4 h-4" /> PDF İndir
                                                        </Button>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </TabsContent>
                                </div>
                            </ScrollArea>
                        </div>
                    </Tabs>
                </div>

                <LogCallModal lead={lead} open={logOpen} onOpenChange={setLogOpen} onSaved={changed} />
                <LeadTransferDialog lead={lead} open={transferOpen} onOpenChange={setTransferOpen}
                    onTransferred={() => { onClose(); refreshBoard(); onChanged?.(); }} />
            </SheetContent>
        </Sheet>
    );
}
