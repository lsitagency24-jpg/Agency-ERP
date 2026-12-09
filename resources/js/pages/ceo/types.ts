export type Avail = 'available' | 'no_records' | 'not_configured' | 'not_implemented' | 'partially_available' | 'restricted' | 'error' | 'not_applicable';
export type Amounts = Record<'revenue' | 'other_income' | 'expenses' | 'net_profit' | 'receivables' | 'payables' | 'customer_advances' | 'govt_fees' | 'client_funds' | 'cash' | 'bank' | 'mfs' | 'other' | 'cash_total', string>;
export type Fin = { availability: Avail; reason?: string | null; amounts: Amounts | null; book?: string | null };
type Nm = { name: string; name_bn: string | null };
export type Metric = [kind: string, definition: string];
export type Overview = {
    meta: { generated_at: string; refresh_seconds: number; company_count: number; filters: { range: string; from: string | null; to: string | null; applied?: Record<string, boolean> } };
    catalog: Record<string, Record<string, Metric>>;
    leads?: { availability: Avail; metrics: Record<string, number | null>; drilldown?: { to: string } | null };
    lead_sources?: { availability: Avail; registry_defaults: string[]; sources?: { key: string; name: string; name_bn: string | null; leads: number }[]; cost?: { available: boolean; spent: string | null; pending: string; campaign_leads: number; cost_per_lead: string | null } };
    financials?: {
        availability: Avail; included_companies: string[]; excluded_companies: { company: string; availability: Avail; reason: string | null }[]; amounts: Amounts | null;
        central_treasury: { availability: Avail; amounts: Amounts | null; book?: string };
        not_available: { cash_collection: { availability: Avail } }; drilldown: { to: string };
    };
    companies?: (Nm & { id: string; code: string; status: string; business_type: (Nm & { code: string }) | null; branches_count: number; financial: Fin; leads?: { availability: Avail; metrics?: Record<string, number | null> }; managers: { availability: Avail; count: number | null }; providers: { key: string; availability: Avail }[]; education?: { availability: Avail; metrics: { courses_active: number; batches_active: number; batches_upcoming: number }; categories: { name: string; name_bn: string | null; courses: number; batches_running: number }[]; drilldown: { to: string } } | null; drilldown: { to: string } })[];
    simple?: { availability: Avail; amounts: SimpleAmounts | null; pending_requests?: { count: number; total: string }; receivables?: { total: string; overdue: string; count: number }; customer_advances?: string; has_records?: boolean; by_company: { id: string; code: string; amounts: SimpleAmounts }[] };
    categories?: { availability: Avail };
    branches?: { availability: Avail; rows: (Nm & { id: string; code: string; company: Nm & { id: string }; managers: (string | Nm)[] | null; financial: Fin; leads?: { availability: Avail; metrics?: Record<string, number | null> } })[] };
    managers?: { availability: Avail; rows: (Nm & { id: string; status: string; scope?: string | null; last_activity_at?: string | null; roles?: { company?: Nm | null; branch?: Nm | null }[] })[] };
    alerts?: { items: { key: string; count: number; severity: string; company?: string; company_name?: string; book?: string; to: string }[]; not_implemented: { key: string; module: string }[] };
};
export type SimpleAmounts = { billed: string; collected: string; expenses: string; profit: string; dues: string; held?: string };
export type Options = {
    ranges: string[]; companies: (Nm & { id: string; business_type: string | null })[]; branches: (Nm & { id: string; company: string })[];
    business_types: (Nm & { code: string })[]; managers: (Nm & { id: string })[];
};
export type Prefs = { sections: string[]; hidden: string[]; range: string; company: string | null; density: 'compact' | 'detailed'; collapsed: string[] };
export type FilterState = { range: string; from: string; to: string; company: string; branch: string; business_type: string; manager: string };
export const emptyFilters: FilterState = { range: 'this_month', from: '', to: '', company: '', branch: '', business_type: '', manager: '' };
export const ACCENTS = ['#15803d', '#be123c', '#4d7c0f', '#b45309', '#9a3412', '#0f766e'];
