import { create } from 'zustand';
import { Customer, Lead, Activity, Offer, LeadBoardColumn } from '@/types/project.types';

interface CrmState {
    customers: Customer[];
    leads: Lead[];
    activities: Activity[];
    offers: Offer[];

    setCustomers: (customers: Customer[]) => void;
    setLeads: (leads: Lead[]) => void;
    setActivities: (activities: Activity[]) => void;
    setOffers: (offers: Offer[]) => void;

    // Kanban (sunucu taraflı, sütun bazlı sayfalı)
    board: LeadBoardColumn[];
    setBoard: (board: LeadBoardColumn[] | ((prev: LeadBoardColumn[]) => LeadBoardColumn[])) => void;
    /** Lead oluşturma/düzenleme sonrası Kanban'ın yeniden yüklenmesi için artırılır */
    boardRefreshKey: number;
    refreshBoard: () => void;

    selectedCustomer: Customer | null;
    setSelectedCustomer: (customer: Customer | null) => void;

    selectedLead: Lead | null;
    setSelectedLead: (lead: Lead | null) => void;
}

export const useCrmStore = create<CrmState>((set) => ({
    customers: [],
    leads: [],
    activities: [],
    offers: [],

    setCustomers: (customers) => set({ customers }),
    setLeads: (leads) => set({ leads }),
    setActivities: (activities) => set({ activities }),
    setOffers: (offers) => set({ offers }),

    board: [],
    setBoard: (board) => set((s) => ({ board: typeof board === 'function' ? board(s.board) : board })),
    boardRefreshKey: 0,
    refreshBoard: () => set((s) => ({ boardRefreshKey: s.boardRefreshKey + 1 })),

    selectedCustomer: null,
    setSelectedCustomer: (customer) => set({ selectedCustomer: customer }),

    selectedLead: null,
    setSelectedLead: (lead) => set({ selectedLead: lead }),
}));
