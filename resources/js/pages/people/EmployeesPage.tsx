import { DataTable } from '@/components/DataTable';
import { FormDialog, Pager, RowActions, firstErrors, useDebounced, type Meta } from '@/components/org';
import { EmptyState, ErrorState, Notice, TableSkeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { Icon } from '@/components/Icons';
import { api, ApiError } from '@/lib/api';
import { formatMoneyMinor, localName, parseMajorToMinor } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import type { MessageKey } from '@/i18n';

type Ref = { id: string; name: string; name_bn: string | null };
type Emp = {
    id: string; employee_code: string; name: string; name_bn: string | null; phone: string | null; employment_type: string; employment_status: string; joining_date: string | null;
    company: (Ref & { code: string }) | null; branches: Ref[]; department: Ref | null; designation: Ref | null; account: { id: string; username: string; status: string } | null;
    compensation?: { id: string; salary_type: string; monthly_amount_minor: number | null; daily_rate_minor: number | null; commission: { percent?: number } | null; currency: string; effective_from: string; effective_to: string | null }[];
};
const TYPES = ['full_time', 'part_time', 'contractual', 'daily_basis', 'intern', 'other'];
const STATUSES = ['active', 'on_leave', 'suspended', 'resigned', 'terminated', 'archived'];

export default function EmployeesPage() {
    const { t, locale, me, can, toast } = useApp();
    const [q, setQ] = useState('');
    const [status, setStatus] = useState('');
    const [type, setType] = useState('');
    const [company, setCompany] = useState('');
    const [page, setPage] = useState(1);
    const dq = useDebounced(q);
    const qs = new URLSearchParams({ page: String(page), per_page: '10' });
    if (dq.trim()) qs.set('search', dq.trim());
    if (status) qs.set('status', status);
    if (type) qs.set('type', type);
    if (company) qs.set('company', company);
    const list = useFetch<{ data: Emp[]; meta: Meta }>(`/employees?${qs}`);
    const manage = can('workforce.employee.manage');
    const [form, setForm] = useState(false);
    const [detail, setDetail] = useState<string | null>(null);
    const [change, setChange] = useState<{ row: Emp; status: string } | null>(null);
    const [busy, setBusy] = useState(false);

    const applyStatus = async () => {
        if (!change) return;
        setBusy(true);
        try {
            await api('POST', `/employees/${change.row.id}/status`, { status: change.status });
            toast('success', t('emp.statusChanged'));
            setChange(null);
            list.reload();
        } catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    return (
        <>
            <PageHeader title={t('emp.title')} description={t('emp.desc')} actions={manage && <Button onClick={() => setForm(true)}><Icon name="plus" size={16} />{t('emp.add')}</Button>} />
            <Card>
                <div className="mb-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <TextInput aria-label={t('common.search')} placeholder={t('emp.searchPlaceholder')} value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} />
                    <SelectInput aria-label={t('emp.status')} value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}><option value="">{t('user.filter.anyStatus')}</option>{STATUSES.map((s) => <option key={s} value={s}>{t(`emp.status.${s}` as MessageKey)}</option>)}</SelectInput>
                    <SelectInput aria-label={t('emp.type')} value={type} onChange={(e) => { setType(e.target.value); setPage(1); }}><option value="">{t('emp.anyType')}</option>{TYPES.map((s) => <option key={s} value={s}>{t(`emp.type.${s}` as MessageKey)}</option>)}</SelectInput>
                    <SelectInput aria-label={t('user.company')} value={company} onChange={(e) => { setCompany(e.target.value); setPage(1); }}><option value="">{t('user.filter.anyCompany')}</option>{(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}</SelectInput>
                </div>
                {list.loading && !list.data ? <TableSkeleton cols={6} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? <EmptyState title={t('emp.empty')} icon="user" /> : (
                    <>
                        <DataTable caption={t('emp.title')} rows={list.data.data} rowKey={(r) => r.id} pageSize={Number.MAX_SAFE_INTEGER} columns={[
                            { key: 'c', header: t('emp.code'), render: (r) => <code>{r.employee_code}</code> },
                            { key: 'n', header: t('org.col.name'), render: (r) => <button type="button" className="font-medium text-primary hover:underline" onClick={() => setDetail(r.id)}>{locale === 'bn' && r.name_bn ? r.name_bn : r.name}</button> },
                            { key: 'co', header: t('user.company'), render: (r) => (r.company ? localName(r.company, locale) : '—') },
                            { key: 'd', header: t('emp.designation'), render: (r) => (r.designation ? localName(r.designation, locale) : '—') },
                            { key: 't', header: t('emp.type'), render: (r) => t(`emp.type.${r.employment_type}` as MessageKey) },
                            { key: 's', header: t('emp.status'), render: (r) => <StatusBadge tone={r.employment_status === 'active' ? 'success' : r.employment_status === 'on_leave' ? 'warning' : 'neutral'}>{t(`emp.status.${r.employment_status}` as MessageKey)}</StatusBadge> },
                            { key: 'a', header: t('org.col.actions'), className: 'w-16', render: (r) => manage ? (
                                <RowActions label={t('org.rowActions', { name: r.name })} items={[
                                    { key: 'view', label: t('org.view'), icon: 'eye', onClick: () => setDetail(r.id) },
                                    ...STATUSES.filter((s) => s !== r.employment_status).map((s) => ({ key: s, label: t('emp.setStatus', { status: t(`emp.status.${s}` as MessageKey) }), icon: s === 'active' ? 'check' : 'archive', danger: ['resigned', 'terminated', 'archived'].includes(s), onClick: () => setChange({ row: r, status: s }) })),
                                ]} />) : null },
                        ]} />
                        <Pager meta={list.data.meta} onPage={setPage} />
                    </>
                )}
            </Card>
            <EmployeeForm open={form} onClose={() => setForm(false)} onSaved={() => { setForm(false); list.reload(); }} />
            <EmployeeDetail id={detail} onClose={() => setDetail(null)} />
            <FormDialog open={!!change} title={t('emp.confirmStatus')} onClose={() => setChange(null)}
                footer={<><Button variant="secondary" onClick={() => setChange(null)}>{t('common.cancel')}</Button><Button loading={busy} variant={change && ['resigned', 'terminated', 'archived'].includes(change.status) ? 'danger' : 'primary'} onClick={() => void applyStatus()}>{t('common.save')}</Button></>}>
                {change && <p className="text-sm">{t('emp.confirmStatusBody', { name: change.row.name, status: t(`emp.status.${change.status}` as MessageKey) })}</p>}
                {change && ['resigned', 'terminated', 'archived'].includes(change.status) && change.row.account && <Notice tone="warning">{t('emp.endsAccount')}</Notice>}
            </FormDialog>
        </>
    );
}

function EmployeeForm({ open, onClose, onSaved }: { open: boolean; onClose: () => void; onSaved: () => void }) {
    const { t, locale, me, toast } = useApp();
    const depts = useFetch<{ data: (Ref & { company: { id: string } | null })[] }>(open ? '/departments' : null);
    const desigs = useFetch<{ data: (Ref & { company: { id: string } | null })[] }>(open ? '/designations' : null);
    const [f, setF] = useState({ company_id: '', name: '', name_bn: '', phone: '', employment_type: 'full_time', department_id: '', designation_id: '', joining_date: '', branch_id: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const company = me?.companies.find((c) => c.id === f.company_id);
    const save = async () => {
        const next: Record<string, string> = {};
        if (!f.company_id) next.company_id = t('err.fieldRequired');
        if (!f.name.trim()) next.name = t('err.fieldRequired');
        setErrors(next);
        if (Object.keys(next).length) return;
        setBusy(true);
        const v = (x: string) => (x.trim() === '' ? null : x.trim());
        try {
            await api('POST', '/employees', { company_id: f.company_id, name: f.name.trim(), name_bn: v(f.name_bn), phone: v(f.phone), employment_type: f.employment_type, department_id: v(f.department_id), designation_id: v(f.designation_id), joining_date: v(f.joining_date), branch_ids: f.branch_id ? [f.branch_id] : [] });
            toast('success', t('emp.saved'));
            setF({ ...f, name: '', name_bn: '', phone: '' });
            onSaved();
        } catch (e) {
            if (e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length) setErrors(firstErrors(e.fieldErrors));
            else toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        } finally { setBusy(false); }
    };
    return (
        <FormDialog open={open} wide title={t('emp.add')} onClose={onClose} footer={<><Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => void save()}>{t('common.save')}</Button></>}>
            <Notice tone="info">{t('emp.noAccountNote')}</Notice>
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label={`${t('user.company')} *`} id="ef-co" error={errors.company_id}><SelectInput id="ef-co" value={f.company_id} onChange={(e) => setF({ ...f, company_id: e.target.value, branch_id: '', department_id: '', designation_id: '' })} invalid={!!errors.company_id}><option value="">{t('user.chooseCompany')}</option>{(me?.companies ?? []).filter((c) => c.status !== 'archived').map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}</SelectInput></Field>
                <Field label={`${t('org.form.name')} *`} id="ef-name" error={errors.name}><TextInput id="ef-name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} invalid={!!errors.name} /></Field>
                <Field label={t('org.form.nameBn')} id="ef-bn"><TextInput id="ef-bn" lang="bn" value={f.name_bn} onChange={(e) => setF({ ...f, name_bn: e.target.value })} /></Field>
                <Field label={t('user.phone')} id="ef-ph" error={errors.phone}><TextInput id="ef-ph" value={f.phone} onChange={(e) => setF({ ...f, phone: e.target.value })} invalid={!!errors.phone} /></Field>
                <Field label={t('emp.type')} id="ef-type"><SelectInput id="ef-type" value={f.employment_type} onChange={(e) => setF({ ...f, employment_type: e.target.value })}>{TYPES.map((s) => <option key={s} value={s}>{t(`emp.type.${s}` as MessageKey)}</option>)}</SelectInput></Field>
                <Field label={t('emp.joining')} id="ef-join"><TextInput id="ef-join" type="date" value={f.joining_date} onChange={(e) => setF({ ...f, joining_date: e.target.value })} /></Field>
                <Field label={t('emp.department')} id="ef-dept"><SelectInput id="ef-dept" value={f.department_id} onChange={(e) => setF({ ...f, department_id: e.target.value })}><option value="">—</option>{(depts.data?.data ?? []).filter((d) => d.company?.id === f.company_id).map((d) => <option key={d.id} value={d.id}>{localName(d, locale)}</option>)}</SelectInput></Field>
                <Field label={t('emp.designation')} id="ef-des"><SelectInput id="ef-des" value={f.designation_id} onChange={(e) => setF({ ...f, designation_id: e.target.value })}><option value="">—</option>{(desigs.data?.data ?? []).filter((d) => d.company?.id === f.company_id).map((d) => <option key={d.id} value={d.id}>{localName(d, locale)}</option>)}</SelectInput></Field>
                <Field label={t('emp.branch')} id="ef-br" hint={t('org.form.optional')}><SelectInput id="ef-br" value={f.branch_id} onChange={(e) => setF({ ...f, branch_id: e.target.value })} disabled={!company}><option value="">—</option>{(company?.branches ?? []).map((b) => <option key={b.id} value={b.id}>{localName(b, locale)}</option>)}</SelectInput></Field>
            </div>
        </FormDialog>
    );
}

function EmployeeDetail({ id, onClose }: { id: string | null; onClose: () => void }) {
    const { t, locale, can, toast } = useApp();
    const d = useFetch<{ data: Emp; compensation_visible: boolean }>(id ? `/employees/${id}` : null);
    const [comp, setComp] = useState(false);
    const [c, setC] = useState({ salary_type: 'fixed_monthly', monthly: '', daily: '', percent: '', effective_from: new Date().toISOString().slice(0, 10) });
    const [err, setErr] = useState('');
    const [busy, setBusy] = useState(false);
    const e = d.data?.data;
    const save = async () => {
        const monthly = c.monthly ? parseMajorToMinor(c.monthly) : null;
        const daily = c.daily ? parseMajorToMinor(c.daily) : null;
        if ((c.monthly && monthly === null) || (c.daily && daily === null)) { setErr(t('err.amountInvalid')); return; }
        setBusy(true); setErr('');
        try {
            await api('POST', `/employees/${id}/compensation`, { salary_type: c.salary_type, monthly_amount_minor: monthly, daily_rate_minor: daily, commission: c.percent ? { percent: Number(c.percent) } : null, effective_from: c.effective_from });
            toast('success', t('emp.comp.saved'));
            setComp(false);
            d.reload();
        } catch (x) { setErr(x instanceof ApiError ? x.message : t('err.genericBody')); } finally { setBusy(false); }
    };
    return (
        <FormDialog open={!!id} wide title={e ? `${e.employee_code} · ${e.name}` : t('common.loading')} onClose={onClose} footer={<Button variant="secondary" onClick={onClose}>{t('common.close')}</Button>}>
            {e && (
                <>
                    <dl className="divide-y divide-border text-sm">
                        {([['user.company', e.company ? localName(e.company, locale) : ''], ['emp.department', e.department ? localName(e.department, locale) : ''], ['emp.designation', e.designation ? localName(e.designation, locale) : ''],
                            ['emp.type', t(`emp.type.${e.employment_type}` as MessageKey)], ['emp.status', t(`emp.status.${e.employment_status}` as MessageKey)], ['emp.joining', e.joining_date ?? ''], ['emp.branches', e.branches.map((b) => localName(b, locale)).join(', ')],
                            ['emp.account', e.account ? `@${e.account.username} (${t(`user.status.${e.account.status}` as MessageKey)})` : t('emp.noAccount')]] as [MessageKey, string][]).map(([k, v]) => (
                            <div key={k} className="flex justify-between gap-3 py-1.5"><dt className="text-muted">{t(k)}</dt><dd className="text-right font-medium">{v || '—'}</dd></div>
                        ))}
                    </dl>
                    <div>
                        <div className="mb-2 flex items-center justify-between"><h3 className="text-sm font-semibold">{t('emp.comp.title')}</h3>
                            {can('workforce.compensation.manage') && <Button variant="secondary" onClick={() => { setErr(''); setComp(true); }}>{t('emp.comp.add')}</Button>}</div>
                        {!d.data?.compensation_visible ? <Notice tone="info">{t('emp.comp.hidden')}</Notice> : !e.compensation || e.compensation.length === 0 ? <p className="text-sm text-muted">{t('emp.comp.none')}</p> : (
                            <ul className="divide-y divide-border text-sm">{e.compensation.map((p) => (
                                <li key={p.id} className="flex flex-wrap justify-between gap-2 py-2"><span>{t(`emp.comp.type.${p.salary_type}` as MessageKey)}{p.monthly_amount_minor !== null && <> · <span className="tnum">{formatMoneyMinor(p.monthly_amount_minor, p.currency, locale)}</span></>}{p.daily_rate_minor !== null && <> · <span className="tnum">{formatMoneyMinor(p.daily_rate_minor, p.currency, locale)}/{t('emp.comp.day')}</span></>}{p.commission?.percent !== undefined && <> · {p.commission.percent}%</>}</span>
                                    <span className="text-xs text-muted">{p.effective_from} → {p.effective_to ?? t('emp.comp.current')}</span></li>))}</ul>
                        )}
                        <p className="mt-2 text-xs text-muted">{t('emp.comp.foundation')}</p>
                    </div>
                    <FormDialog open={comp} title={t('emp.comp.add')} onClose={() => setComp(false)} footer={<><Button variant="secondary" onClick={() => setComp(false)}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => void save()}>{t('common.save')}</Button></>}>
                        {err && <div role="alert"><Notice tone="danger">{err}</Notice></div>}
                        <Field label={t('emp.comp.type')} id="c-type"><SelectInput id="c-type" value={c.salary_type} onChange={(x) => setC({ ...c, salary_type: x.target.value })}>{['fixed_monthly', 'daily_wage', 'commission', 'combined'].map((s) => <option key={s} value={s}>{t(`emp.comp.type.${s}` as MessageKey)}</option>)}</SelectInput></Field>
                        {['fixed_monthly', 'combined'].includes(c.salary_type) && <Field label={`${t('emp.comp.monthly')} (BDT)`} id="c-m"><TextInput id="c-m" inputMode="decimal" value={c.monthly} onChange={(x) => setC({ ...c, monthly: x.target.value })} /></Field>}
                        {c.salary_type === 'daily_wage' && <Field label={`${t('emp.comp.daily')} (BDT)`} id="c-d"><TextInput id="c-d" inputMode="decimal" value={c.daily} onChange={(x) => setC({ ...c, daily: x.target.value })} /></Field>}
                        {['commission', 'combined'].includes(c.salary_type) && <Field label={t('emp.comp.percent')} id="c-p"><TextInput id="c-p" inputMode="decimal" value={c.percent} onChange={(x) => setC({ ...c, percent: x.target.value })} /></Field>}
                        <Field label={t('emp.comp.from')} id="c-f"><TextInput id="c-f" type="date" value={c.effective_from} onChange={(x) => setC({ ...c, effective_from: x.target.value })} /></Field>
                    </FormDialog>
                </>
            )}
        </FormDialog>
    );
}
