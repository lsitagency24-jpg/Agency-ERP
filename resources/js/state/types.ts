import type { Locale } from '@/lib/format';

export type NavItem = { key: string; status: 'implemented' | 'planned'; phase: number | null; path: string | null };
export type NavGroup = { group: string; items: NavItem[] };
export type EntityStatus = 'active' | 'inactive' | 'archived';
export type BranchRef = { id: string; code: string; name: string; name_bn: string | null; is_primary_unit: boolean; status: EntityStatus };
export type CompanyRef = { id: string; code: string; name: string; name_bn: string | null; status: EntityStatus; has_logo: boolean; branches: BranchRef[] };

export type Me = {
    user: { id: string; name: string; email: string; username: string | null; status?: string; must_change_password?: boolean };
    roles: { key: string; name: string; name_bn: string | null }[];
    permissions: string[];
    home_path: string | null;
    preferences: { locale: Locale; theme: 'light' | 'dark'; sidebar_collapsed: boolean };
    context: { company_id: string | null; branch_id: string | null };
    can_view_all_companies: boolean;
    companies: CompanyRef[];
    navigation: NavGroup[];
    workspaces?: { education: NavGroup[] };
};

export type Theme = 'light' | 'dark';
