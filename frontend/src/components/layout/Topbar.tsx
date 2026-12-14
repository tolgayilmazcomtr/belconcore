"use client";

import React, { useState, useEffect, useRef, useCallback } from "react";
import ReactDOM from "react-dom";
import {
  Bell, Search, UserCircle, Settings, LogOut, Menu,
  AlertTriangle, Clock, CheckCircle2, ChevronRight, X, UserPlus, Flame, CheckCheck,
  User, Shield, FileText, ChevronDown,
} from "lucide-react";
import { ProjectSelector } from "./ProjectSelector";
import { CommandPalette } from "./CommandPalette";
import { usePathname, useRouter } from "next/navigation";
import { useAuthStore } from "@/store/useAuthStore";
import { useProjectStore } from "@/store/useProjectStore";
import api from "@/lib/api";
import { toast } from "sonner";

// ─── CRM bildirimleri (yeni lead, aranmayan lead, özet) ──────────────────────

interface CrmNotif {
  id: string;
  type: string;
  data: { kind?: string; title?: string; message?: string; url?: string; project_id?: number; lead_id?: number; priority?: string };
  read_at: string | null;
  created_at: string;
}

function timeAgo(iso: string): string {
  const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
  if (s < 60) return "az önce";
  if (s < 3600) return `${Math.floor(s / 60)} dk önce`;
  if (s < 86400) return `${Math.floor(s / 3600)} sa önce`;
  return `${Math.floor(s / 86400)} gün önce`;
}

/** Bildirimdeki bağlantıyı açar; lead başka projedeyse önce o projeye geçer */
async function openNotifUrl(n: CrmNotif, router: ReturnType<typeof useRouter>) {
  const { activeProject, setActiveProject } = useProjectStore.getState();
  const pid = n.data.project_id;
  if (pid && activeProject?.id !== pid) {
    try {
      const res = await api.get(`/projects/${pid}`);
      const proj = res.data?.data ?? res.data;
      if (proj?.id) setActiveProject(proj);
    } catch { /* erişim yoksa mevcut projede kal */ }
  }
  if (n.data.url) router.push(n.data.url);
}

// ─── Types ────────────────────────────────────────────────────────────────────

interface OverdueInstallment {
  id: number;
  amount: number;
  due_date: string;
  days_until_due: number;
  contract?: { title: string };
}

interface NotifSummary {
  overdue_count: number;
  overdue_amount: number;
  due_in_7_count: number;
  upcoming_installments: OverdueInstallment[];
}

interface CheckReminder {
  id: number;
  document_type: "check" | "note";
  type: "received" | "given";
  counterparty?: string;
  amount: number;
  due_date: string;
  days_until_due: number;
  check_no?: string;
}

// ─── Snooze helpers (localStorage) ───────────────────────────────────────────

const SNOOZE_KEY = "check_snooze";

function getSnoozeMap(): Record<number, string> {
  try { return JSON.parse(localStorage.getItem(SNOOZE_KEY) ?? "{}"); }
  catch { return {}; }
}

function snoozeCheck(id: number, days: number) {
  const map = getSnoozeMap();
  const until = new Date();
  until.setDate(until.getDate() + days);
  map[id] = until.toISOString();
  localStorage.setItem(SNOOZE_KEY, JSON.stringify(map));
}

function isSnoozed(id: number): boolean {
  const map = getSnoozeMap();
  if (!map[id]) return false;
  return new Date(map[id]) > new Date();
}

// ─── Helpers ──────────────────────────────────────────────────────────────────

function fmt(n: number) {
  return new Intl.NumberFormat("tr-TR", {
    style: "currency", currency: "TRY", maximumFractionDigits: 0,
  }).format(n);
}

function fmtDate(d: string) {
  return new Date(d).toLocaleDateString("tr-TR", { day: "2-digit", month: "short" });
}

// ─── Snooze Dropdown ──────────────────────────────────────────────────────────

function SnoozeMenu({ onSnooze, onClose }: { onSnooze: (days: number) => void; onClose: () => void }) {
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    function h(e: MouseEvent) {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    }
    document.addEventListener("mousedown", h);
    return () => document.removeEventListener("mousedown", h);
  }, [onClose]);

  const options = [
    { label: "1 gün sonra", days: 1 },
    { label: "2 gün sonra", days: 2 },
    { label: "1 hafta sonra", days: 7 },
  ];

  return (
    <div ref={ref} className="absolute right-0 top-full mt-1 bg-white border border-slate-200 rounded-lg shadow-xl z-[300] py-1 w-36">
      {options.map(o => (
        <button
          key={o.days}
          onClick={() => { onSnooze(o.days); onClose(); }}
          className="w-full px-3 py-1.5 text-xs text-left text-slate-700 hover:bg-slate-50"
        >
          {o.label}
        </button>
      ))}
    </div>
  );
}

// ─── Notifications Panel ──────────────────────────────────────────────────────

interface NotifPanelProps {
  onClose: () => void;
  projectId?: number;
  anchorRect?: DOMRect;
}

function NotifPanel({ onClose, projectId, anchorRect }: NotifPanelProps) {
  const router = useRouter();
  const [contractData, setContractData] = useState<NotifSummary | null>(null);
  const [checkReminders, setCheckReminders] = useState<CheckReminder[]>([]);
  const [loading, setLoading] = useState(true);
  const [snoozeOpen, setSnoozeOpen] = useState<number | null>(null);
  const [snoozed, setSnoozed] = useState<Set<number>>(new Set());
  const [crm, setCrm] = useState<CrmNotif[]>([]);
  const [crmUnread, setCrmUnread] = useState(0);
  const panelRef = useRef<HTMLDivElement>(null);

  const loadCrm = useCallback(() => {
    api.get("/notifications", { params: { per_page: 15 } })
      .then(r => { setCrm(r.data?.data ?? []); setCrmUnread(r.data?.meta?.unread_count ?? 0); })
      .catch(() => {});
  }, []);
  useEffect(() => { loadCrm(); }, [loadCrm]);

  const openCrm = async (n: CrmNotif) => {
    if (!n.read_at) api.post(`/notifications/${n.id}/read`).catch(() => {});
    onClose();
    window.dispatchEvent(new CustomEvent("crm-notifications-changed"));
    await openNotifUrl(n, router);
  };
  const readAll = async () => {
    await api.post("/notifications/read-all").catch(() => {});
    loadCrm();
    window.dispatchEvent(new CustomEvent("crm-notifications-changed"));
  };

  useEffect(() => {
    function handleClick(e: MouseEvent) {
      if (panelRef.current && !panelRef.current.contains(e.target as Node)) {
        onClose();
      }
    }
    document.addEventListener("mousedown", handleClick);
    return () => document.removeEventListener("mousedown", handleClick);
  }, [onClose]);

  useEffect(() => {
    if (!projectId) { setLoading(false); return; }
    const today = new Date().toISOString().slice(0, 10);
    const in20 = new Date(Date.now() + 20 * 86400000).toISOString().slice(0, 10);

    Promise.all([
      api.get("/contracts/summary").catch(() => ({ data: { data: null } })),
      api.get("/checks", { params: { active_project_id: projectId, due_to: in20, status: "pending" } }).catch(() => ({ data: { data: [] } })),
    ]).then(([cRes, chRes]) => {
      setContractData(cRes.data?.data ?? null);
      const checks: CheckReminder[] = (chRes.data?.data ?? []).filter(
        (c: any) => c.days_until_due !== undefined && c.days_until_due <= 20
      );
      setCheckReminders(checks);
      // Build initial snoozed set
      const snoozedIds = new Set<number>(checks.filter(c => isSnoozed(c.id)).map(c => c.id));
      setSnoozed(snoozedIds);
    }).finally(() => setLoading(false));
  }, [projectId]);

  const handleSnooze = (id: number, days: number) => {
    snoozeCheck(id, days);
    setSnoozed(prev => new Set([...prev, id]));
  };

  const visibleChecks = checkReminders.filter(c => !snoozed.has(c.id));
  const contractBadge = contractData ? contractData.overdue_count + contractData.due_in_7_count : 0;
  const totalBadge = contractBadge + visibleChecks.length + crmUnread;

  const top = anchorRect ? anchorRect.bottom + 8 : 60;
  // Dar ekranda panel sola taşmasın: genişliği ve sağ boşluğu ekrana göre sınırla
  const width = Math.min(320, window.innerWidth - 16);
  const right = Math.max(8, Math.min(anchorRect ? window.innerWidth - anchorRect.right : 8, window.innerWidth - width - 8));

  return ReactDOM.createPortal(
    <div
      ref={panelRef}
      style={{ top, right, width }}
      className="fixed bg-white border border-slate-200 rounded-lg shadow-xl z-[999] overflow-hidden"
    >

      {/* Header */}
      <div className="flex items-center justify-between px-4 py-3 border-b border-slate-100">
        <div className="flex items-center gap-2">
          <Bell size={15} className="text-slate-600" />
          <span className="text-sm font-semibold text-slate-800">Bildirimler</span>
          {totalBadge > 0 && (
            <span className="px-1.5 py-0.5 bg-red-500 text-white text-[10px] font-bold rounded-full">
              {totalBadge}
            </span>
          )}
        </div>
        <button onClick={onClose} className="text-slate-400 hover:text-slate-600">
          <X size={14} />
        </button>
      </div>

      {/* Body */}
      <div className="max-h-[min(420px,calc(100dvh-8rem))] overflow-y-auto">
        {loading ? (
          <div className="px-4 py-6 text-sm text-slate-400 text-center">Yükleniyor...</div>
        ) : !projectId ? (
          <div className="px-4 py-6 text-sm text-slate-400 text-center">Proje seçili değil</div>
        ) : totalBadge === 0 && crm.length === 0 ? (
          <div className="flex flex-col items-center gap-2 px-4 py-8 text-slate-400">
            <CheckCircle2 size={28} className="text-emerald-400" />
            <p className="text-sm">Bekleyen bildirim yok</p>
          </div>
        ) : (
          <div className="divide-y divide-slate-50">
            {/* ── CRM bildirimleri ── */}
            {crm.length > 0 && (
              <div className="px-4 py-2 bg-slate-50 flex items-center justify-between">
                <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">CRM ({crmUnread} okunmamış)</p>
                {crmUnread > 0 && (
                  <button onClick={readAll} className="flex items-center gap-1 text-[10px] text-blue-600 hover:text-blue-800">
                    <CheckCheck size={11} /> Tümünü okundu yap
                  </button>
                )}
              </div>
            )}
            {crm.map(n => {
              const kind = n.data.kind ?? n.type;
              const icon = kind === "lead.sla" ? <Clock size={13} className="text-red-500" />
                : n.data.priority === "high" ? <Flame size={13} className="text-orange-500" />
                : <UserPlus size={13} className="text-blue-500" />;
              return (
                <button key={n.id} onClick={() => openCrm(n)}
                  className={`w-full text-left flex items-start gap-3 px-4 py-2.5 hover:bg-slate-50 ${n.read_at ? "opacity-60" : ""}`}>
                  <div className={`mt-0.5 p-1.5 rounded flex-shrink-0 ${kind === "lead.sla" ? "bg-red-50" : "bg-blue-50"}`}>{icon}</div>
                  <div className="flex-1 min-w-0">
                    <p className="text-xs font-medium text-slate-800 truncate">{n.data.title}</p>
                    {n.data.message && <p className="text-xs text-slate-500 truncate">{n.data.message}</p>}
                  </div>
                  <div className="flex flex-col items-end gap-1 flex-shrink-0">
                    <span className="text-[10px] text-slate-400">{timeAgo(n.created_at)}</span>
                    {!n.read_at && <span className="w-1.5 h-1.5 rounded-full bg-blue-500" />}
                  </div>
                </button>
              );
            })}

            {/* ── Sözleşme bildirimleri ── */}
            {contractData && contractData.overdue_count > 0 && (
              <div className="flex items-start gap-3 px-4 py-3">
                <div className="mt-0.5 p-1.5 bg-red-50 rounded">
                  <AlertTriangle size={14} className="text-red-500" />
                </div>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-slate-800">
                    {contractData.overdue_count} gecikmiş taksit
                  </p>
                  <p className="text-xs text-red-500 font-medium">{fmt(contractData.overdue_amount)} ödenmemiş</p>
                </div>
              </div>
            )}

            {contractData && contractData.due_in_7_count > 0 && (
              <div className="flex items-start gap-3 px-4 py-3">
                <div className="mt-0.5 p-1.5 bg-amber-50 rounded">
                  <Clock size={14} className="text-amber-500" />
                </div>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-slate-800">
                    {contractData.due_in_7_count} taksit 7 günde vadesi dolacak
                  </p>
                  <p className="text-xs text-slate-500">Yaklaşan ödemeler</p>
                </div>
              </div>
            )}

            {contractData?.upcoming_installments.slice(0, 3).map((inst) => {
              const isOverdue = inst.days_until_due < 0;
              return (
                <div key={inst.id} className="flex items-center gap-3 px-4 py-2.5">
                  <div className={`w-1.5 h-1.5 rounded-full flex-shrink-0 ${isOverdue ? "bg-red-400" : "bg-amber-400"}`} />
                  <div className="flex-1 min-w-0">
                    <p className="text-xs text-slate-700 truncate">{inst.contract?.title ?? "Sözleşme"}</p>
                    <p className="text-xs text-slate-500">{fmtDate(inst.due_date)} — {fmt(inst.amount)}</p>
                  </div>
                  <span className={`text-[10px] font-semibold flex-shrink-0 ${isOverdue ? "text-red-500" : "text-amber-600"}`}>
                    {isOverdue ? `${Math.abs(inst.days_until_due)}g geç` : `${inst.days_until_due}g`}
                  </span>
                </div>
              );
            })}

            {/* ── Çek / Senet bildirimleri ── */}
            {visibleChecks.length > 0 && (
              <div className="px-4 py-2 bg-slate-50">
                <p className="text-[10px] font-semibold text-slate-400 uppercase tracking-wide">
                  Yaklaşan Çek & Senet ({visibleChecks.length})
                </p>
              </div>
            )}

            {visibleChecks.map((c) => {
              const isOverdue = c.days_until_due < 0;
              const docLabel = c.document_type === "note" ? "Senet" : "Çek";
              const dirLabel = c.type === "received" ? "↙" : "↗";
              return (
                <div key={c.id} className="flex items-center gap-3 px-4 py-2.5">
                  <div className="mt-0.5 p-1.5 bg-blue-50 rounded flex-shrink-0">
                    <FileText size={13} className={isOverdue ? "text-red-500" : c.days_until_due <= 7 ? "text-amber-500" : "text-blue-500"} />
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="text-xs font-medium text-slate-800 truncate">
                      {dirLabel} {docLabel} — {c.counterparty || `#${c.id}`}
                    </p>
                    <p className="text-xs text-slate-500">
                      {fmtDate(c.due_date)} · {fmt(c.amount)}
                    </p>
                  </div>
                  <div className="flex flex-col items-end gap-1 flex-shrink-0">
                    <span className={`text-[10px] font-semibold ${isOverdue ? "text-red-500" : c.days_until_due <= 7 ? "text-amber-600" : "text-slate-500"}`}>
                      {isOverdue ? `${Math.abs(c.days_until_due)}g geç` : c.days_until_due === 0 ? "Bugün" : `${c.days_until_due}g`}
                    </span>
                    {/* Snooze button */}
                    <div className="relative">
                      <button
                        onClick={(e) => { e.stopPropagation(); setSnoozeOpen(snoozeOpen === c.id ? null : c.id); }}
                        className="flex items-center gap-0.5 text-[10px] text-slate-400 hover:text-slate-600 border border-slate-200 rounded px-1.5 py-0.5"
                        title="Ertele"
                      >
                        <Clock size={9} /> Ertele <ChevronDown size={9} />
                      </button>
                      {snoozeOpen === c.id && (
                        <SnoozeMenu
                          onSnooze={(days) => handleSnooze(c.id, days)}
                          onClose={() => setSnoozeOpen(null)}
                        />
                      )}
                    </div>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </div>

      {/* Footer */}
      <div className="border-t border-slate-100 px-4 py-2.5 flex items-center gap-3">
        <button
          onClick={() => { router.push("/crm/today"); onClose(); }}
          className="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-800 font-medium"
        >
          Bugün <ChevronRight size={12} />
        </button>
        <button
          onClick={() => { router.push("/accounting/contracts"); onClose(); }}
          className="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-800 font-medium"
        >
          Sözleşmeler <ChevronRight size={12} />
        </button>
        <button
          onClick={() => { router.push("/accounting/checks"); onClose(); }}
          className="flex items-center gap-1 text-xs text-slate-500 hover:text-slate-700 font-medium"
        >
          Çek & Senet <ChevronRight size={12} />
        </button>
      </div>
    </div>,
    document.body
  );
}

// ─── Profile Dropdown ─────────────────────────────────────────────────────────

interface ProfileDropdownProps {
  user: { name: string; email: string; roles?: { name: string }[] } | null;
  onClose: () => void;
  onLogout: () => void;
  anchorRect?: DOMRect;
}

function ProfileDropdown({ user, onClose, onLogout, anchorRect }: ProfileDropdownProps) {
  const router = useRouter();
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    function handleClick(e: MouseEvent) {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    }
    document.addEventListener("mousedown", handleClick);
    return () => document.removeEventListener("mousedown", handleClick);
  }, [onClose]);

  const role = user?.roles?.[0]?.name ?? "Kullanıcı";
  const initials = (user?.name ?? "?")
    .split(" ")
    .map((w) => w[0])
    .join("")
    .slice(0, 2)
    .toUpperCase();

  function nav(href: string) { router.push(href); onClose(); }

  const top = anchorRect ? anchorRect.bottom + 8 : 60;
  const right = Math.max(8, Math.min(anchorRect ? window.innerWidth - anchorRect.right : 8, window.innerWidth - 224 - 8));

  return ReactDOM.createPortal(
    <div
      ref={ref}
      style={{ top, right }}
      className="fixed w-56 bg-white border border-slate-200 rounded-lg shadow-xl z-[999] overflow-hidden"
    >
      <div className="px-4 py-3 border-b border-slate-100 bg-slate-50">
        <div className="flex items-center gap-2.5">
          <div className="w-9 h-9 rounded-full bg-blue-600 text-white flex items-center justify-center text-sm font-bold flex-shrink-0">
            {initials}
          </div>
          <div className="min-w-0">
            <p className="text-sm font-semibold text-slate-800 truncate">{user?.name ?? "—"}</p>
            <p className="text-[11px] text-slate-500 truncate">{user?.email ?? ""}</p>
            <span className="inline-block mt-0.5 px-1.5 py-0.5 bg-blue-50 text-blue-700 text-[10px] font-medium rounded">
              {role}
            </span>
          </div>
        </div>
      </div>

      <div className="py-1">
        <button onClick={() => nav("/settings/profile")} className="flex items-center gap-2.5 w-full px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 transition-colors">
          <User size={14} className="text-slate-400" /> Profilim
        </button>
        <button onClick={() => nav("/settings")} className="flex items-center gap-2.5 w-full px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 transition-colors">
          <Settings size={14} className="text-slate-400" /> Sistem Ayarları
        </button>
        <button onClick={() => nav("/settings/permissions")} className="flex items-center gap-2.5 w-full px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 transition-colors">
          <Shield size={14} className="text-slate-400" /> Yetkiler
        </button>
      </div>

      <div className="border-t border-slate-100 py-1">
        <button onClick={onLogout} className="flex items-center gap-2.5 w-full px-4 py-2 text-sm text-red-600 hover:bg-red-50 transition-colors">
          <LogOut size={14} /> Çıkış Yap
        </button>
      </div>
    </div>,
    document.body
  );
}

// ─── Bell badge (pre-fetch to show dot) ──────────────────────────────────────

function useBellBadge(projectId?: number) {
  const [count, setCount] = useState(0);
  const [crmUnread, setCrmUnread] = useState(0);
  const router = useRouter();

  useEffect(() => {
    if (!projectId) return;
    const in20 = new Date(Date.now() + 20 * 86400000).toISOString().slice(0, 10);
    Promise.all([
      api.get("/contracts/summary").catch(() => ({ data: { data: null } })),
      api.get("/checks", { params: { active_project_id: projectId, due_to: in20, status: "pending" } }).catch(() => ({ data: { data: [] } })),
    ]).then(([cRes, chRes]) => {
      const cd = cRes.data?.data;
      const contractCount = cd ? cd.overdue_count + cd.due_in_7_count : 0;
      const checks: any[] = (chRes.data?.data ?? []).filter((c: any) => c.days_until_due !== undefined && c.days_until_due <= 20);
      const checkCount = checks.filter(c => !isSnoozed(c.id)).length;
      setCount(contractCount + checkCount);
    });
  }, [projectId]);

  // CRM bildirimleri: dakikada bir kontrol; yeni gelen varsa köşede kısa uyarı
  useEffect(() => {
    let lastSeen: string | null = null;
    let first = true;
    const poll = () => {
      if (document.hidden && !first) return;
      api.get("/notifications", { params: { unread: 1, per_page: 5 } }).then(r => {
        const list: CrmNotif[] = r.data?.data ?? [];
        setCrmUnread(r.data?.meta?.unread_count ?? 0);
        const newest = list[0]?.created_at ?? null;
        if (!first && newest && newest !== lastSeen) {
          const fresh = list.filter(n => !lastSeen || n.created_at > lastSeen).slice(0, 3);
          fresh.forEach(n => toast(n.data.title ?? "Yeni bildirim", {
            description: n.data.message,
            action: n.data.url ? { label: "Aç", onClick: () => { api.post(`/notifications/${n.id}/read`).catch(() => {}); openNotifUrl(n, router); } } : undefined,
          }));
        }
        if (newest) lastSeen = newest;
        first = false;
      }).catch(() => {});
    };
    poll();
    const t = setInterval(poll, 60000);
    const onChange = () => { first = true; poll(); };
    window.addEventListener("crm-notifications-changed", onChange);
    window.addEventListener("focus", poll);
    return () => { clearInterval(t); window.removeEventListener("crm-notifications-changed", onChange); window.removeEventListener("focus", poll); };
  }, [router]);

  return { count: count + crmUnread, crmUnread };
}

// ─── Topbar ───────────────────────────────────────────────────────────────────

export function Topbar() {
  const pathname = usePathname();
  const router = useRouter();
  const { user, logout } = useAuthStore();
  const { activeProject } = useProjectStore();

  const [cmdOpen, setCmdOpen] = useState(false);
  const [notifOpen, setNotifOpen] = useState(false);
  const [profileOpen, setProfileOpen] = useState(false);
  const [bellRect, setBellRect] = useState<DOMRect | undefined>();
  const bellRef = useRef<HTMLButtonElement>(null);
  const [profileRect, setProfileRect] = useState<DOMRect | undefined>();
  const profileBtnRef = useRef<HTMLButtonElement>(null);

  const { count: badgeCount, crmUnread } = useBellBadge(activeProject?.id);

  useEffect(() => {
    function onKey(e: KeyboardEvent) {
      if ((e.ctrlKey || e.metaKey) && e.key === "k") {
        e.preventDefault();
        setCmdOpen((v) => !v);
      }
    }
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  const handleLogout = useCallback(async () => {
    try { await api.post("/logout"); } catch { /* ignore */ }
    logout();
    router.push("/login");
  }, [logout, router]);

  if (pathname === "/login") return null;

  return (
    <>
      <header className="h-[52px] flex items-center justify-between px-3 bg-primary text-white shadow-sm shrink-0 gap-2 relative z-40">
        {/* Left */}
        <div className="flex items-center gap-2 min-w-0 flex-1">
          <button
            className="md:hidden p-1.5 rounded hover:bg-white/20 transition-colors shrink-0"
            onClick={() => window.dispatchEvent(new CustomEvent("toggle-mobile-sidebar"))}
            aria-label="Menü"
          >
            <Menu size={20} />
          </button>

          <button
            onClick={() => setCmdOpen(true)}
            className="hidden md:flex items-center bg-white/10 rounded px-2.5 py-1.5 w-72 border border-white/20 hover:bg-white/20 transition-colors shrink-0 text-left gap-2"
          >
            <Search size={15} className="text-white/80 shrink-0" />
            <span className="text-[13px] text-white/70 flex-1">Modül veya sayfa ara...</span>
            <kbd className="hidden lg:flex items-center gap-0.5 text-[10px] text-white/50 font-mono border border-white/20 rounded px-1">
              ⌘K
            </kbd>
          </button>

          <div className="hidden md:block border-l border-white/20 h-6 shrink-0" />

          <div className="min-w-0 flex-1 md:flex-none">
            <ProjectSelector />
          </div>
        </div>

        {/* Right */}
        <div className="flex items-center gap-0.5 shrink-0">
          <button
            className="md:hidden p-1.5 rounded hover:bg-white/20 transition-colors"
            onClick={() => setCmdOpen(true)}
            aria-label="Arama"
          >
            <Search size={18} />
          </button>

          {/* Notifications */}
          <div className="relative">
            <button
              ref={bellRef}
              onClick={() => {
                setBellRect(bellRef.current?.getBoundingClientRect());
                setNotifOpen((v) => !v);
                setProfileOpen(false);
              }}
              className="relative p-1.5 rounded hover:bg-white/20 transition-colors"
              aria-label="Bildirimler"
            >
              <Bell size={18} />
              {crmUnread > 0 ? (
                <span className="absolute -top-0.5 -right-0.5 min-w-[16px] h-4 px-1 bg-red-500 text-white text-[10px] font-bold rounded-full border border-primary flex items-center justify-center">
                  {crmUnread > 99 ? "99+" : crmUnread}
                </span>
              ) : badgeCount > 0 && (
                <span className="absolute top-1 right-1 w-2 h-2 bg-red-500 rounded-full border border-primary" />
              )}
            </button>
            {notifOpen && (
              <NotifPanel
                onClose={() => setNotifOpen(false)}
                projectId={activeProject?.id}
                anchorRect={bellRect}
              />
            )}
          </div>

          <button
            onClick={() => router.push("/settings")}
            className="hidden md:flex p-1.5 rounded hover:bg-white/20 transition-colors"
            aria-label="Ayarlar"
          >
            <Settings size={18} />
          </button>

          {/* Profile */}
          <div className="relative ml-0.5 sm:ml-1 border-l border-white/10 pl-0.5 sm:pl-1">
            <button
              ref={profileBtnRef}
              onClick={() => {
                setProfileRect(profileBtnRef.current?.getBoundingClientRect());
                setProfileOpen((v) => !v);
                setNotifOpen(false);
              }}
              className="flex items-center gap-1.5 hover:bg-white/20 p-1 sm:pl-1.5 sm:pr-2 rounded transition-colors"
            >
              <div className="w-7 h-7 rounded-full bg-white/20 border border-white/30 flex items-center justify-center text-xs font-bold">
                {(user?.name ?? "?").split(" ").map((w) => w[0]).join("").slice(0, 2).toUpperCase()}
              </div>
              <div className="hidden md:flex flex-col text-left">
                <span className="text-[13px] font-medium leading-none">
                  {user?.name?.split(" ")[0] ?? "Kullanıcı"}
                </span>
                <span className="text-[10px] text-white/60 leading-none mt-0.5">
                  {user?.roles?.[0]?.name ?? "Yönetici"}
                </span>
              </div>
            </button>
            {profileOpen && (
              <ProfileDropdown
                user={user}
                onClose={() => setProfileOpen(false)}
                onLogout={handleLogout}
                anchorRect={profileRect}
              />
            )}
          </div>
        </div>
      </header>

      <CommandPalette open={cmdOpen} onClose={() => setCmdOpen(false)} />
    </>
  );
}
