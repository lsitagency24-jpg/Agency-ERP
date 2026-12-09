import { SelectInput } from '@/components/ui';
import { apiFail as fail } from '../finance/kit';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';

export type Ref = { id: string; name: string; name_bn: string | null; code?: string };
export type EduCompany = {
    id: string; name: string; name_bn: string | null; can_manage_categories: boolean; can_manage_courses: boolean; can_manage_batches: boolean; can_manage_students: boolean;
    branches: Ref[]; categories: Ref[]; courses: Ref[]; instructors: Ref[];
};
export type EduOpts = { data: { companies: EduCompany[]; days: string[] } };
export type Page<T> = { data: T[]; meta: { total: number; page: number; last_page: number } };
export const nm = (x: { name: string; name_bn: string | null }, locale: string) => (locale === 'bn' && x.name_bn ? x.name_bn : x.name);
export const apiFail = fail;

const KEY = 'lsit.edu.company';

/** The workspace company: remembered per browser; the server still checks every request. */
export function useEduScope() {
    const opts = useFetch<EduOpts>('/education/options', []);
    const companies = opts.data?.data.companies ?? [];
    const [id, setId] = useState<string>(() => { try { return new URLSearchParams(window.location.search).get('company') ?? sessionStorage.getItem(KEY) ?? localStorage.getItem(KEY) ?? ''; } catch { return ''; } });
    const company = companies.find((c) => c.id === id) ?? companies[0] ?? null;
    useEffect(() => { if (company) { try { sessionStorage.setItem(KEY, company.id); localStorage.setItem(KEY, company.id); } catch { /* not remembered */ } } }, [company]);
    return { opts, companies, company, setCompany: setId, loading: opts.loading && !opts.data, error: opts.error && !opts.data, reload: opts.reload };
}

export function CompanyPicker({ companies, value, onChange }: { companies: EduCompany[]; value: string; onChange: (id: string) => void }) {
    const { t, locale } = useApp();
    if (companies.length < 2) return null;
    return (
        <label className="ov-field ov-inline">{t('edu.company')}
            <SelectInput value={value} onChange={(e) => onChange(e.target.value)} data-testid="edu-company">{companies.map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput>
        </label>
    );
}
