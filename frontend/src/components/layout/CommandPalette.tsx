'use client';

import React, { useEffect, useState, useRef, useCallback, useMemo } from 'react';
import { useRouter } from 'next/navigation';
import { Search, X } from 'lucide-react';
import { useAuthStore } from '@/store/useAuthStore';

// ─── All navigable pages with shortcuts ──────────────────────────────────────
export interface CommandItem {
    label: string;
    href: string;
    section: string;
    module?: string;
    shortcut?: string[];
    keywords?: string;
}

export const COMMANDS: CommandItem[] = [
    // Dashboard
    { label: 'Dashboard', href: '/', section: 'GENEL', module: 'module.dashboard', shortcut: ['G', 'D'], keywords: 'ana sayfa' },

    // Proje Yönetimi
    { label: 'Tüm Projeler', href: '/projects', section: 'PROJE YÖNETİMİ', module: 'module.projects', shortcut: ['G', 'P'], keywords: 'proje' },
    { label: 'Bloklar / Binalar', href: '/blocks', section: 'PROJE YÖNETİMİ', module: 'module.projects', shortcut: ['G', 'B'], keywords: 'blok bina' },
    { label: 'Üniteler / Daireler', href: '/units', section: 'PROJE YÖNETİMİ', module: 'module.projects', shortcut: ['G', 'U'], keywords: 'ünite daire' },
    { label: '3D Satış Ekranı', href: '/3d-sale', section: 'PROJE YÖNETİMİ', module: 'module.projects', keywords: '3d satış' },

    // CRM
    { label: 'Müşteriler', href: '/customers', section: 'CRM & SATIŞ', module: 'module.crm', shortcut: ['G', 'M'], keywords: 'müşteri crm' },
    { label: 'CRM Özeti', href: '/crm/dashboard', section: 'CRM & SATIŞ', module: 'module.crm', shortcut: ['G', 'L'], keywords: 'crm dashboard özet rapor lead görüşme' },
    { label: 'Bugün aranacaklar', href: '/crm/today', section: 'CRM & SATIŞ', module: 'module.crm', shortcut: ['G', 'O'], keywords: 'bugün takip arama görev' },
    { label: 'Fırsatlar', href: '/crm', section: 'CRM & SATIŞ', module: 'module.crm', shortcut: ['G', 'F'], keywords: 'fırsat lead kanban' },
    { label: 'Teklifler', href: '/offers', section: 'CRM & SATIŞ', module: 'module.crm', shortcut: ['G', 'T'], keywords: 'teklif offer' },
    { label: 'Satış Sunum Ekranı', href: '/presentation', section: 'CRM & SATIŞ', module: 'module.presentation', keywords: 'sunum müşteri ekranı dijital ikiz fiyat 3d' },

    // Accounting
    { label: 'Genel Bakış', href: '/accounting', section: 'ÖN MUHASEBE', module: 'module.accounting', shortcut: ['G', 'G'], keywords: 'muhasebe genel bakış' },
    { label: 'Cariler', href: '/accounting/accounts', section: 'ÖN MUHASEBE', module: 'module.accounting', shortcut: ['G', 'C'], keywords: 'cari hesap müşteri tedarikçi hesap özeti bakiye ekstre mutabakat' },
    { label: 'Satışlar', href: '/accounting/sales', section: 'FATURALAR', module: 'module.accounting', shortcut: ['G', 'S'], keywords: 'satış fatura' },
    { label: 'Alışlar', href: '/accounting/purchases', section: 'FATURALAR', module: 'module.accounting', shortcut: ['G', 'A'], keywords: 'alış fatura tedarikçi' },
    { label: 'Sözleşmeler', href: '/contracts', section: 'SÖZLEŞMELER', keywords: 'sözleşme kontrat daire satış kat karşılığı arsa taşeron tedarik' },
    { label: 'Yeni Sözleşme', href: '/contracts/new', section: 'SÖZLEŞMELER', keywords: 'sözleşme oluştur yaz hazırla satış taşeron arsa' },
    { label: 'Sözleşme Şablonları', href: '/contracts/templates', section: 'SÖZLEŞMELER', keywords: 'şablon sözleşme metni madde düzenle' },
    { label: 'Tahsilat / Ödeme Fişleri', href: '/accounting/vouchers', section: 'FATURALAR', module: 'module.accounting', keywords: 'tahsilat ödeme fiş makbuz nakit çek senet ciro barter daire taşeron karma' },
    { label: 'Yeni Fatura', href: '/accounting/invoices/new?type=purchase', section: 'FATURALAR', module: 'module.accounting', keywords: 'fatura gir ekle alış satış yeni' },
    { label: 'Yeni Tahsilat', href: '/accounting/vouchers/new?direction=receipt', section: 'FATURALAR', module: 'module.accounting', keywords: 'tahsilat al makbuz' },
    { label: 'Yeni Ödeme', href: '/accounting/vouchers/new?direction=payment', section: 'FATURALAR', module: 'module.accounting', keywords: 'ödeme yap tediye barter daire çek' },
    { label: 'Kasa ve Bankalar', href: '/accounting/finance', section: 'FİNANS', module: 'module.accounting', shortcut: ['G', 'K'], keywords: 'kasa banka nakit' },
    { label: 'Maliyet Takip', href: '/accounting/costs', section: 'FİNANS', module: 'module.stock', shortcut: ['G', 'M'], keywords: 'maliyet imalat inşaat bütçe' },
    { label: 'Gelişmiş Raporlar', href: '/accounting/reports/advanced', section: 'RAPORLAR', module: 'module.reports', keywords: 'rapor gelir gider kâr zarar nakit akış tahmin yaşlandırma alacak borç bütçe m2 daire satış kdv ekstre dönem kilidi' },
    { label: 'Muhasebe Aktarımı (Sheet / Excel)', href: '/accounting/import', section: 'FİNANS', module: 'module.accounting', keywords: 'aktar içe aktar sheet excel google tablo muhasebe nest' },
    { label: 'Ortak Hesapları', href: '/accounting/partners', section: 'FİNANS', module: 'module.accounting', keywords: 'ortak ortaklar pay sermaye kim kime borçlu kâr dağıtım' },
    { label: 'Taşeron Hakedişleri', href: '/accounting/progress-payments', section: 'FİNANS', module: 'module.accounting', keywords: 'hakediş taşeron stopaj teminat tevkifat' },
    { label: 'Gün Sonu Raporu', href: '/accounting/reports/daily', section: 'RAPORLAR', module: 'module.reports', shortcut: ['G', 'R'], keywords: 'gün sonu rapor' },
    { label: 'KDV Raporu', href: '/accounting/reports/vat', section: 'RAPORLAR', module: 'module.reports', keywords: 'kdv vergi' },
    { label: 'Alacak Raporu', href: '/accounting/reports/receivable', section: 'RAPORLAR', module: 'module.reports', keywords: 'alacak' },
    { label: 'Borç Raporu', href: '/accounting/reports/payable', section: 'RAPORLAR', module: 'module.reports', keywords: 'borç' },

    // Other
    { label: 'Stok & Maliyet', href: '/inventory', section: 'DİĞER', module: 'module.stock', shortcut: ['G', 'I'], keywords: 'stok depo envanter' },
    { label: 'Şantiye İlerleme', href: '/site-progress', section: 'DİĞER', module: 'module.site', shortcut: ['G', 'X'], keywords: 'şantiye inşaat ilerleme' },
    { label: 'Raporlar', href: '/reports', section: 'DİĞER', module: 'module.reports', keywords: 'rapor' },
    { label: 'Sistem Ayarları', href: '/settings', section: 'DİĞER', module: 'module.settings', shortcut: ['G', 'Y'], keywords: 'ayar sistem' },
    { label: 'Entegrasyonlar ve CRM Ayarları', href: '/settings/integrations', section: 'DİĞER', module: 'module.crm', keywords: 'entegrasyon sheet senkron api anahtar n8n zapier atama uyarı' },
    { label: 'Mükerrer Müşteriler', href: '/customers/duplicates', section: 'CRM & SATIŞ', module: 'module.crm', keywords: 'mükerrer çift müşteri birleştir' },
    { label: 'Şablon Editörü', href: '/settings/templates', section: 'DİĞER', module: 'module.settings', keywords: 'şablon template' },
];

// ─── Shortcut badge ───────────────────────────────────────────────────────────
function ShortcutBadge({ keys }: { keys: string[] }) {
    return (
        <div className="flex items-center gap-0.5 shrink-0">
            {keys.map((k, i) => (
                <kbd key={i}
                    className="inline-flex items-center justify-center w-5 h-5 rounded border border-slate-300 bg-slate-100 text-[10px] font-semibold text-slate-500 font-mono">
                    {k}
                </kbd>
            ))}
        </div>
    );
}

// ─── Command Palette ──────────────────────────────────────────────────────────
interface Props {
    open: boolean;
    onClose: () => void;
}

export function CommandPalette({ open, onClose }: Props) {
    const router = useRouter();
    const user = useAuthStore(s => s.user);
    const isAdmin = user?.roles?.some(r => r.name === 'Admin') ?? false;
    const modules = user?.modules;

    const allowedCommands = useMemo(() => {
        return COMMANDS.filter(c => {
            if (!c.module) return true;
            if (isAdmin) return true;
            if (!Array.isArray(modules)) return true;
            return modules.includes(c.module);
        });
    }, [isAdmin, modules]);

    const [query, setQuery] = useState('');
    const [activeIdx, setActiveIdx] = useState(0);
    const inputRef = useRef<HTMLInputElement>(null);
    const listRef = useRef<HTMLDivElement>(null);

    // Filter
    const filtered = useMemo(() => {
        if (!query.trim()) return allowedCommands;
        const q = query.toLowerCase();
        return allowedCommands.filter(c =>
            c.label.toLowerCase().includes(q) ||
            c.section.toLowerCase().includes(q) ||
            (c.keywords || '').toLowerCase().includes(q) ||
            (c.href || '').toLowerCase().includes(q)
        );
    }, [query, allowedCommands]);

    // Group by section
    const grouped = useMemo(() => {
        const map = new Map<string, CommandItem[]>();
        filtered.forEach(c => {
            if (!map.has(c.section)) map.set(c.section, []);
            map.get(c.section)!.push(c);
        });
        return map;
    }, [filtered]);

    // Flat list for keyboard arrow nav
    const flat = useMemo(() => filtered, [filtered]);

    useEffect(() => {
        setActiveIdx(0);
        setQuery('');
    }, [open]);

    useEffect(() => {
        if (open) setTimeout(() => inputRef.current?.focus(), 60);
    }, [open]);

    const navigate = useCallback((href: string) => {
        router.push(href);
        onClose();
    }, [router, onClose]);

    const handleKey = useCallback((e: React.KeyboardEvent) => {
        if (e.key === 'Escape') { onClose(); return; }
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActiveIdx(i => Math.min(i + 1, flat.length - 1));
        }
        if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActiveIdx(i => Math.max(i - 1, 0));
        }
        if (e.key === 'Enter' && flat[activeIdx]) {
            navigate(flat[activeIdx].href);
        }
    }, [flat, activeIdx, navigate, onClose]);

    // Scroll active into view
    useEffect(() => {
        const el = listRef.current?.querySelector(`[data-idx="${activeIdx}"]`);
        el?.scrollIntoView({ block: 'nearest' });
    }, [activeIdx]);

    if (!open) return null;

    return (
        <div className="fixed inset-0 z-[9999] flex items-start justify-center pt-[10vh] bg-black/40 backdrop-blur-sm"
            onClick={e => { if (e.target === e.currentTarget) onClose(); }}>
            <div className="w-full max-w-[560px] mx-4 bg-white rounded-2xl shadow-2xl border-2 border-blue-400 overflow-hidden"
                onKeyDown={handleKey}>
                {/* Search input */}
                <div className="flex items-center gap-3 px-4 py-3.5 border-b border-slate-100">
                    <Search size={18} className="text-slate-400 shrink-0" />
                    <input ref={inputRef}
                        value={query}
                        onChange={e => { setQuery(e.target.value); setActiveIdx(0); }}
                        placeholder="Yapmak istediğiniz işlemi yazabilirsiniz."
                        className="flex-1 text-[15px] text-slate-700 placeholder:text-slate-400 outline-none bg-transparent" />
                    <kbd className="hidden sm:inline px-2 py-0.5 text-[11px] font-semibold border border-slate-300 rounded text-slate-500">ESC</kbd>
                    <button type="button" onClick={onClose} aria-label="Kapat" className="sm:hidden -mr-1 inline-flex size-9 items-center justify-center rounded-full text-slate-600 hover:bg-slate-100"><X size={18} /></button>
                </div>

                {/* Results */}
                <div ref={listRef} className="max-h-[420px] overflow-y-auto py-1">
                    {grouped.size === 0 && (
                        <p className="px-4 py-6 text-sm text-slate-400 text-center">Sonuç bulunamadı</p>
                    )}
                    {Array.from(grouped.entries()).map(([section, items]) => (
                        <div key={section}>
                            <p className="px-4 pt-3 pb-1 text-[10px] font-bold tracking-widest text-slate-400 uppercase">
                                {section}
                            </p>
                            {items.map(item => {
                                const idx = flat.indexOf(item);
                                const isActive = idx === activeIdx;
                                return (
                                    <button key={item.href}
                                        data-idx={idx}
                                        onClick={() => navigate(item.href)}
                                        onMouseEnter={() => setActiveIdx(idx)}
                                        className={`w-full flex items-center gap-3 px-4 py-2.5 text-[13.5px] transition-colors text-left
                                            ${isActive ? 'bg-slate-100' : 'hover:bg-slate-50'}`}>
                                        <span className={`flex-1 font-medium ${isActive ? 'text-slate-900' : 'text-slate-700'}`}>
                                            {item.label}
                                        </span>
                                        {item.shortcut && <ShortcutBadge keys={item.shortcut} />}
                                    </button>
                                );
                            })}
                        </div>
                    ))}
                </div>

                {/* Footer */}
                <div className="flex items-center gap-4 px-4 py-2 border-t border-slate-100 bg-slate-50/70">
                    <div className="flex items-center gap-1.5 text-[11px] text-slate-400">
                        <kbd className="px-1 py-0.5 border border-slate-300 rounded text-[10px]">↑</kbd>
                        <kbd className="px-1 py-0.5 border border-slate-300 rounded text-[10px]">↓</kbd>
                        <span>yönlendirin</span>
                    </div>
                    <div className="flex items-center gap-1.5 text-[11px] text-slate-400">
                        <kbd className="px-1 py-0.5 border border-slate-300 rounded text-[10px]">↵</kbd>
                        <span>açın</span>
                    </div>
                    <div className="ml-auto text-[10px] text-slate-400">G+harf = direkt git</div>
                </div>
            </div>
        </div>
    );
}
