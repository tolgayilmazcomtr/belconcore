// WhatsApp hazır mesaj yardımcıları

export interface MessageTemplate {
    id: number;
    title: string;
    body: string;
    sort_order: number;
    is_active: boolean;
}

export const TEMPLATE_VARS: { key: string; label: string }[] = [
    { key: '{ad}', label: 'Adı' },
    { key: '{ad_soyad}', label: 'Adı soyadı' },
    { key: '{proje}', label: 'Proje adı' },
    { key: '{satisci}', label: 'Sizin adınız' },
    { key: '{firma}', label: 'Firma adı' },
];

export interface TemplateContext {
    fullName?: string | null;
    project?: string | null;
    user?: string | null;
    company?: string | null;
}

/** "{ad}" vb. değişkenleri doldurur; boş kalan değişken ve fazla boşluklar temizlenir */
export function fillTemplate(body: string, ctx: TemplateContext): string {
    const full = (ctx.fullName ?? '').trim();
    const first = full.split(/\s+/)[0] ?? '';
    const map: Record<string, string> = {
        '{ad}': first,
        '{ad_soyad}': full,
        '{proje}': ctx.project ?? '',
        '{satisci}': ctx.user ?? '',
        '{firma}': ctx.company ?? ctx.project ?? '',
    };
    let out = body;
    for (const [k, v] of Object.entries(map)) out = out.split(k).join(v);
    return out.replace(/[ \t]+([,.!?])/g, '$1').replace(/[ \t]{2,}/g, ' ').trim();
}

/** Normalize telefon (5xxxxxxxxx veya +ülke...) → WhatsApp'ın beklediği uluslararası rakamlar */
export function waNumber(phoneNormalized?: string | null): string | null {
    if (!phoneNormalized) return null;
    return phoneNormalized.startsWith('+') ? phoneNormalized.slice(1) : `90${phoneNormalized}`;
}

/**
 * WhatsApp Web'i mesaj yazılmış halde açar. Masaüstünde aynı sekme ("whatsapp-web") yeniden kullanılır,
 * mobilde WhatsApp uygulaması açılır.
 */
export function openWhatsApp(phoneNormalized: string, text: string): boolean {
    const num = waNumber(phoneNormalized);
    if (!num) return false;
    const mobile = typeof navigator !== 'undefined' && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
    const base = mobile ? 'https://api.whatsapp.com/send' : 'https://web.whatsapp.com/send';
    const url = `${base}?phone=${num}${text ? `&text=${encodeURIComponent(text)}` : ''}`;
    window.open(url, mobile ? '_blank' : 'whatsapp-web');
    return true;
}
