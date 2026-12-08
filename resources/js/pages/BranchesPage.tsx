import { BranchFormDialog, type BranchRow } from '@/components/BranchForm';
import { BranchTable } from '@/components/BranchTable';
import { Icon } from '@/components/Icons';
import { Pager, useDebounced, type Meta } from '@/components/org';
import { EmptyState, ErrorState, TableSkeleton } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { formatNumber, localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import type { MessageKey } from '@/i18n';

export default function BranchesPage() {
    const { t, locale, me, can } = useApp();
    const [params, setParams] = useSearchParams();
    const company = params.get('company') ?? '';
    const [q, setQ] = useState('');
    const [status, setStatus] = useState('');
    const [sort, setSort] = useState('name');
    const [dir, setDir] = useState<'asc' | 'desc'>('asc');
    const [page, setPage] = useState(1);
    const [adding, setAdding] = useState(false);
    const dq = useDebounced(q);
    // First visit: start from the company chosen in the top-bar switcher (the person can still pick "all").
    const seeded = useRef(false);
    useEffect(() => {
        if (!seeded.current && !company && me?.context.company_id) setParams({ company: me.context.company_id }, { replace: true });
        seeded.current = true;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const qs = new URLSearchParams({ page: String(page), per_page: '10', sort, dir });
    if (dq.trim()) qs.set('q', dq.trim());
    if (status) qs.set('status', status);
    if (company) qs.set('company', company);
    const list = useFetch<{ data: BranchRow[]; meta: Meta; summary: Record<string, number> }>(`/branches?${qs}`);
    const reset = (fn: () => void) => { fn(); setPage(1); };
    const filtered = !!(dq.trim() || status || company);
    const summary = list.data?.summary;

    return (
        <>
            <PageHeader
                title={t('org.branches.title')}
                description={t('org.branches.desc')}
                actions={can('organization.branch.create') && <Button onClick={() => setAdding(true)}><Icon name="plus" size={16} />{t('org.branch.add')}</Button>}
            />
            <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {(['total', 'active', 'inactive', 'archived'] as const).map((k) => (
                    <Card key={k}>
                        <p className="text-sm text-muted">{t(`org.summary.${k}` as MessageKey)}</p>
                        <p className="tnum mt-1 text-2xl font-semibold">{summary ? formatNumber(summary[k] ?? 0, locale) : '—'}</p>
                    </Card>
                ))}
            </div>
            <Card>
                <div className="mb-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                    <TextInput aria-label={t('org.search')} placeholder={t('org.search')} value={q} onChange={(e) => reset(() => setQ(e.target.value))} className="lg:col-span-2" />
                    <SelectInput aria-label={t('org.col.company')} value={company} onChange={(e) => reset(() => setParams(e.target.value ? { company: e.target.value } : {}))}>
                        <option value="">{t('org.allCompanies')}</option>
                        {(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}
                    </SelectInput>
                    <SelectInput aria-label={t('org.col.status')} value={status} onChange={(e) => reset(() => setStatus(e.target.value))}>
                        <option value="">{t('org.status.default')}</option>
                        <option value="active">{t('common.active')}</option>
                        <option value="inactive">{t('common.inactive')}</option>
                        <option value="archived">{t('common.archived')}</option>
                        <option value="all">{t('common.all')}</option>
                    </SelectInput>
                    <div className="flex gap-2">
                        <SelectInput aria-label={t('org.sortBy')} value={sort} onChange={(e) => reset(() => setSort(e.target.value))}>
                            {['name', 'code', 'company', 'branch_type', 'status', 'created_at'].map((s) => <option key={s} value={s}>{t(`org.sort.${s}` as MessageKey)}</option>)}
                        </SelectInput>
                        <Button variant="secondary" aria-label={t('org.sortDir')} title={t('org.sortDir')} onClick={() => reset(() => setDir(dir === 'asc' ? 'desc' : 'asc'))}>{dir === 'asc' ? '↑' : '↓'}</Button>
                    </div>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={6} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? (
                    <EmptyState title={filtered ? t('org.empty') : t('org.emptyScope')} icon={filtered ? 'search' : 'branch'} />
                ) : (
                    <>
                        <BranchTable rows={list.data.data} showCompany onChanged={list.reload} />
                        <Pager meta={list.data.meta} onPage={setPage} />
                    </>
                )}
            </Card>
            <BranchFormDialog open={adding} companyId={company || null} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); list.reload(); }} />
        </>
    );
}
