import type { Locale } from '@/lib/format';

export type NavItem = { key: string; status: 'implemented' | 'planned'; phase: number | null; path: string | null };
export type NavGroup = { group: string; items: NavItem[] };
export type BranchRef = { id: string; code: string; name: string; name_bn: string | null; is_primary_unit: boolean };
export type CompanyRef = { id: string; code: string; name: string; name_bn: string | null; branches: BranchRef[] };

export type Me = {
    user: { id: string; name: string; email: string; username: string | null };
    roles: { key: string; name: string; name_bn: string | null }[];
    permissions: string[];
    home_path: string | null;
    preferences: { locale: Locale; theme: 'light' | 'dark'; sidebar_collapsed: boolean };
    context: { company_id: string | null; branch_id: string | null };
    companies: CompanyRef[];
    navigation: NavGroup[];
};

export type Theme = 'light' | 'dark';
