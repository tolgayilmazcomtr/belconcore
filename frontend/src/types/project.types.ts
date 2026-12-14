import type { LeadStatus } from '@/lib/crm';
export interface Project {
    id: number;
    name: string;
    code: string;
    description?: string;
    start_date?: string;
    end_date?: string;
    planned_budget?: number;
    status: 'planned' | 'active' | 'completed' | 'on_hold' | 'cancelled';
    created_at?: string;
    updated_at?: string;
    blocks_count?: number;
    units_count?: number;
}

export interface Block {
    id: number;
    project_id: number;
    name: string;
    code?: string;
    parcel_island?: string;
    scene_x?: number;
    scene_z?: number;
    scene_angle?: number;
    faces_per_row?: number;
    face_order?: string[];
    created_at?: string;
    updated_at?: string;
    units_count?: number;
}

export interface Unit {
    id: number;
    project_id: number;
    block_id: number;
    unit_no: string;
    floor_no?: string;
    unit_type?: string;
    gross_area?: number;
    net_area?: number;
    status: 'available' | 'sold' | 'reserved' | 'maintenance' | 'not_for_sale';
    list_price?: number;
    created_at?: string;
    updated_at?: string;
    block?: Block;
}

export interface Customer {
    id: number;
    project_id: number;
    type: 'individual' | 'corporate';
    first_name?: string;
    last_name?: string;
    company_name?: string;
    email?: string;
    phone?: string;
    phone_normalized?: string | null;
    source?: string | null;
    tax_office?: string;
    tax_number?: string;
    address?: string;
    city?: string;
    district?: string;
    country?: string;
    leads_count?: number;
    offers_count?: number;
    created_at?: string;
    updated_at?: string;
}

export interface Activity {
    id: number;
    project_id: number;
    lead_id: number;
    type: 'call' | 'meeting' | 'email' | 'note' | 'whatsapp' | 'visit' | 'follow_up' | 'status_change' | 'system';
    subject: string;
    notes?: string;
    due_date?: string;
    is_completed: boolean;
    user_id?: number;
    outcome?: string | null;
    occurred_at?: string | null;
    channel?: string | null;
    source?: string | null;
    user?: any; // To do: add User interface later if needed
    created_at?: string;
    updated_at?: string;
}

export interface Offer {
    id: number;
    project_id: number;
    lead_id: number;
    customer_id: number;
    unit_id?: number;
    offer_no: string;
    valid_until?: string;
    status: 'draft' | 'sent' | 'accepted' | 'rejected';
    approval_status?: 'none' | 'pending' | 'approved' | 'rejected';
    approved_by?: number | null;
    approved_at?: string | null;
    approver?: { id: number; name: string } | null;
    base_price: number;
    discount_amount: number;
    final_price: number;
    payment_plan?: any;
    notes?: string;
    created_by?: number;
    customer?: Customer;
    unit?: Unit;
    creator?: any;
    created_at?: string;
    updated_at?: string;
}

export interface Lead {
    id: number;
    project_id: number;
    customer_id?: number;
    unit_id?: number;
    title: string;
    description?: string;
    source?: string;
    status: LeadStatus;
    expected_value?: number;
    assigned_to?: number;
    customer?: Customer;
    unit?: Unit;
    assignee?: any;
    activities?: Activity[];
    offers?: Offer[];

    full_name?: string | null;
    phone?: string | null;
    phone_normalized?: string | null;
    email?: string | null;
    external_source?: 'meta' | 'sheet' | 'basak' | 'manual' | 'api';
    external_id?: string | null;
    platform?: string | null;
    campaign_id?: string | null;
    campaign_name?: string | null;
    adset_name?: string | null;
    ad_name?: string | null;
    form_name?: string | null;
    purpose?: 'residence' | 'investment' | 'info' | null;
    contact_preference?: 'price_first' | 'phone' | 'office_visit' | null;
    form_answers?: Record<string, string> | null;
    priority?: 'low' | 'normal' | 'high';
    last_outcome?: string | null;
    contact_attempts?: number;
    first_contact_at?: string | null;
    last_contact_at?: string | null;
    next_follow_up_at?: string | null;
    lost_reason?: string | null;
    tags?: string[];
    submitted_at?: string | null;
    activities_count?: number;
    transferred_from_project_id?: number | null;
    transferred_at?: string | null;
    transferred_from?: { id: number; name: string } | null;

    created_at?: string;
    updated_at?: string;
}

export interface LeadBoardColumn {
    status: LeadStatus;
    count: number;
    total_value: number;
    leads: Lead[];
}

export interface LeadStats {
    total: number;
    by_status: Record<LeadStatus, number>;
    open: number;
    uncontacted: number;
    high_intent_uncontacted: number;
    follow_up_today: number;
    follow_up_overdue: number;
    new_this_week: number;
    mine_open: number;
    unassigned_open: number;
}

// API Response Definitions
export interface ApiResponse<T> {
    data: T;
    meta?: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}
