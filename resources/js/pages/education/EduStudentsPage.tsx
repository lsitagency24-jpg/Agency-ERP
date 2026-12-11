import { DataTable } from '@/components/DataTable';
import { ErrorState } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { Taka } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { CompanyPicker, nm, useEduScope, type Page } from './kit';
import { photoUrl, type StudentRow } from './studentKit';

export default function EduStudentsPage() {
    const { t, locale } = useApp();
    const sc = useEduScope();
    const nav = useNavigate();
    const [q, setQ] = useState(''); const [course, setCourse] = useState(''); const [status, setStatus] = useState(''); const [noBatch, setNoBatch] = useState(false);
    const qs = new URLSearchParams({ company: sc.company?.id ?? '', per_page: '100', ...(q ? { q } : {}), ...(course ? { course } : {}), ...(status ? { status } : {}), ...(noBatch ? { no_batch: '1' } : {}) }).toString();
    const list = useFetch<Page<StudentRow>>(sc.company ? `/education/students?${qs}` : null, [qs]);
    const canAdmit = !!sc.company?.can_manage_students;

    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    if (!sc.loading && !sc.company) return <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>;
    return (
        <>
            <PageHeader title={t('stu.title')} description={t('stu.sub')} actions={canAdmit ? <Button onClick={() => nav('/education/admission')} data-testid="stu-new">{t('stu.new')}</Button> : undefined} />
            <div className="ov-bar mb-4" role="search"><div className="ov-bar-row">
                <CompanyPicker companies={sc.companies} value={sc.company?.id ?? ''} onChange={sc.setCompany} />
                <label className="ov-field ov-inline flex-1">{t('edu.f.search')}<TextInput value={q} onChange={(e) => setQ(e.target.value)} data-testid="stu-search" /></label>
                <label className="ov-field ov-inline">{t('stu.col.course')}<SelectInput value={course} onChange={(e) => setCourse(e.target.value)}><option value="">{t('edu.f.all')}</option>{(sc.company?.courses ?? []).map((c) => <option key={c.id} value={c.id}>{nm(c, locale)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline">{t('stu.col.status')}<SelectInput value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('edu.f.all')}</option>{['active', 'completed', 'dropped'].map((s) => <option key={s} value={s}>{t(`stu.status.${s}` as MessageKey)}</option>)}</SelectInput></label>
                <label className="ov-field ov-inline flex items-center gap-2"><input type="checkbox" checked={noBatch} onChange={(e) => setNoBatch(e.target.checked)} data-testid="stu-nobatch" />{t('stu.f.noBatch')}</label>
            </div></div>
            {list.error && !list.data && <Card><ErrorState onRetry={list.reload} title={t('edu.loadError')} /></Card>}
            <Card flush>
                <DataTable caption={t('stu.title')} loading={(list.loading && !list.data) || sc.loading} rows={list.data?.data ?? []} rowKey={(r) => r.id} pageSize={1000} empty={{ title: t('stu.none'), icon: 'users' }}
                    columns={[
                        { key: 'p', header: '', render: (r) => (r.has_photo ? <img src={photoUrl(r.id)} alt="" className="h-9 w-9 rounded-full object-cover" /> : <span className="flex h-9 w-9 items-center justify-center rounded-full bg-surface-2 text-xs text-muted">{r.name.slice(0, 1)}</span>) },
                        { key: 'c', header: t('stu.col.id'), render: (r) => <Link to={`/education/students/${r.id}`} className="text-link hover:underline">{r.student_code}</Link> },
                        { key: 'n', header: t('stu.col.name'), render: (r) => <span className="font-medium">{nm(r, locale)}</span> },
                        { key: 'm', header: t('stu.col.mobile'), render: (r) => r.mobile },
                        { key: 'k', header: t('stu.col.course'), render: (r) => (r.course ? nm(r.course, locale) : '—') },
                        { key: 'b', header: t('stu.col.batch'), render: (r) => (r.batch ? nm(r.batch, locale) : <span className="rounded bg-amber-500/15 px-2 py-0.5 text-xs text-amber-700 dark:text-amber-300">{t('stu.waitingBatch')}</span>) },
                        { key: 'f', header: t('stu.col.fee'), className: 'text-right', render: (r) => <Taka v={r.fee} /> },
                        { key: 'pd', header: t('stu.col.paid'), className: 'text-right', render: (r) => <Taka v={r.paid} /> },
                        { key: 'd', header: t('stu.col.due'), className: 'text-right', render: (r) => <Taka v={r.due} className={r.due !== '0.00' ? 'font-semibold text-warning-fg' : ''} /> },
                        { key: 's', header: t('stu.col.status'), render: (r) => <StatusBadge tone={r.status === 'active' ? 'success' : r.status === 'completed' ? 'info' : 'neutral'}>{t(`stu.status.${r.status}` as MessageKey)}</StatusBadge> },
                    ]} />
            </Card>
        </>
    );
}
