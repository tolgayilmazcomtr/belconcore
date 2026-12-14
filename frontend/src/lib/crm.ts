// ============================================================
// CRM sabitleri — durum, sonuç, amaç etiketleri ve renkleri.
// Backend: App\Models\Lead::STATUSES ve App\Services\Crm\Outcome ile birebir aynı tutulmalı.
// ============================================================

export type LeadStatus =
    | 'new' | 'unreachable' | 'contacted' | 'follow_up' | 'qualified'
    | 'appointment' | 'proposal' | 'won' | 'lost' | 'invalid';

export interface LeadStatusDef {
    id: LeadStatus;
    label: string;
    badge: string;   // rozet sınıfları
    column: string;  // kanban sütun arka planı
    border: string;  // kanban başlık kenarlığı
    dot: string;     // nokta rengi
}

export const LEAD_STATUSES: LeadStatusDef[] = [
    { id: 'new',         label: 'Yeni',          badge: 'bg-blue-100 text-blue-700',       column: 'bg-blue-100/50',    border: 'border-blue-200',    dot: 'bg-blue-500' },
    { id: 'unreachable', label: 'Ulaşılamadı',   badge: 'bg-orange-100 text-orange-700',   column: 'bg-orange-100/40',  border: 'border-orange-200',  dot: 'bg-orange-500' },
    { id: 'contacted',   label: 'Görüşüldü',     badge: 'bg-amber-100 text-amber-700',     column: 'bg-amber-100/50',   border: 'border-amber-200',   dot: 'bg-amber-500' },
    { id: 'follow_up',   label: 'Takipte',       badge: 'bg-sky-100 text-sky-700',         column: 'bg-sky-100/50',     border: 'border-sky-200',     dot: 'bg-sky-500' },
    { id: 'qualified',   label: 'Nitelikli',     badge: 'bg-indigo-100 text-indigo-700',   column: 'bg-indigo-100/50',  border: 'border-indigo-200',  dot: 'bg-indigo-500' },
    { id: 'appointment', label: 'Randevu / Ofis', badge: 'bg-violet-100 text-violet-700',  column: 'bg-violet-100/50',  border: 'border-violet-200',  dot: 'bg-violet-500' },
    { id: 'proposal',    label: 'Teklif',        badge: 'bg-purple-100 text-purple-700',   column: 'bg-purple-100/50',  border: 'border-purple-200',  dot: 'bg-purple-500' },
    { id: 'won',         label: 'Satış',         badge: 'bg-emerald-100 text-emerald-700', column: 'bg-emerald-100/50', border: 'border-emerald-200', dot: 'bg-emerald-500' },
    { id: 'lost',        label: 'Kayıp',         badge: 'bg-red-100 text-red-700',         column: 'bg-red-100/50',     border: 'border-red-200',     dot: 'bg-red-500' },
    { id: 'invalid',     label: 'Geçersiz',      badge: 'bg-slate-200 text-slate-600',     column: 'bg-slate-100/70',   border: 'border-slate-300',   dot: 'bg-slate-400' },
];

export const CLOSED_STATUSES: LeadStatus[] = ['won', 'lost', 'invalid'];

const STATUS_BY_ID = Object.fromEntries(LEAD_STATUSES.map(s => [s.id, s])) as Record<string, LeadStatusDef>;

export function statusDef(status?: string | null): LeadStatusDef {
    return STATUS_BY_ID[status ?? ''] ?? {
        id: (status ?? 'new') as LeadStatus, label: status ?? '—',
        badge: 'bg-slate-100 text-slate-600', column: 'bg-slate-100/50', border: 'border-slate-200', dot: 'bg-slate-400',
    };
}

export const OUTCOMES: { id: string; label: string; reached: boolean }[] = [
    { id: 'answered',           label: 'Görüşüldü',            reached: true },
    { id: 'no_answer',          label: 'Cevap yok',            reached: false },
    { id: 'busy',               label: 'Meşgul',               reached: false },
    { id: 'unreachable',        label: 'Ulaşılamadı',          reached: false },
    { id: 'wrong_number',       label: 'Yanlış numara',        reached: false },
    { id: 'not_interested',     label: 'İlgilenmiyor',         reached: true },
    { id: 'callback_requested', label: 'Geri arama istedi',    reached: true },
    { id: 'info_sent',          label: 'Bilgi / katalog iletildi', reached: true },
    { id: 'appointment_set',    label: 'Randevu alındı',       reached: true },
    { id: 'visited',            label: 'Ofisi ziyaret etti',   reached: true },
    { id: 'offer_sent',         label: 'Teklif iletildi',      reached: true },
];

export const outcomeLabel = (id?: string | null) => OUTCOMES.find(o => o.id === id)?.label ?? id ?? '';

export const PURPOSE_LABELS: Record<string, string> = {
    residence: 'Oturum için', investment: 'Yatırım için', info: 'Sadece bilgi',
};

export const CONTACT_PREF_LABELS: Record<string, string> = {
    price_first: 'Önce fiyat / ödeme bilgisi', phone: 'Telefonla bilgi', office_visit: 'Satış ofisinde görüşme',
};

export const PLATFORM_LABELS: Record<string, string> = { ig: 'Instagram', fb: 'Facebook' };

/** Lead'in görünen adı: ad soyad → müşteri adı → başlık */
export function leadDisplayName(lead: {
    full_name?: string | null; title?: string;
    customer?: { type?: string; company_name?: string; first_name?: string; last_name?: string } | null;
}): string {
    if (lead.full_name) return lead.full_name;
    const c = lead.customer;
    if (c) {
        const n = c.type === 'corporate' ? c.company_name : `${c.first_name ?? ''} ${c.last_name ?? ''}`.trim();
        if (n) return n;
    }
    return lead.title ?? '—';
}

/** Telefonu wa.me için uluslararası biçime çevirir */
export function whatsappLink(phoneNormalized?: string | null): string | null {
    if (!phoneNormalized) return null;
    const digits = phoneNormalized.startsWith('+') ? phoneNormalized.slice(1) : `90${phoneNormalized}`;
    return `https://wa.me/${digits}`;
}

/** Backend Outcome::suggestStatus ile aynı mantık: sonuca göre önerilen yeni durum (geri gitmez) */
const STATUS_RANK: Record<string, number> = {
    new: 0, unreachable: 1, contacted: 2, follow_up: 3, qualified: 4, appointment: 5, proposal: 6, won: 9, lost: 9, invalid: 9,
};

export function suggestStatus(outcome: string, current: string, hasFollowUp: boolean): LeadStatus | null {
    if (CLOSED_STATUSES.includes(current as LeadStatus)) return null;
    const map: Record<string, LeadStatus> = {
        wrong_number: 'invalid', not_interested: 'lost',
        no_answer: 'unreachable', busy: 'unreachable', unreachable: 'unreachable',
        answered: hasFollowUp ? 'follow_up' : 'contacted',
        callback_requested: 'follow_up', info_sent: 'follow_up',
        appointment_set: 'appointment', visited: 'appointment', offer_sent: 'proposal',
    };
    const target = map[outcome];
    if (!target || target === current) return null;
    if (CLOSED_STATUSES.includes(target)) return target;
    return (STATUS_RANK[target] ?? 0) > (STATUS_RANK[current] ?? 0) ? target : null;
}

/** "tel:" bağlantısı için */
export function telLink(phone?: string | null): string | null {
    if (!phone) return null;
    return `tel:${phone.replace(/[^\d+]/g, '')}`;
}

export const fmtDateTime = (iso?: string | null) =>
    iso ? new Date(iso).toLocaleString('tr-TR', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';

export const fmtDateShort = (iso?: string | null) =>
    iso ? new Date(iso).toLocaleDateString('tr-TR', { day: 'numeric', month: 'short' }) : '';
