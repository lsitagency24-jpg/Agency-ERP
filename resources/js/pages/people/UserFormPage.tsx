import { PasswordRevealDialog, type RoleRow } from '@/components/people';
import { ErrorState, Notice } from '@/components/States';
import { firstErrors } from '@/components/org';
import { Button, Card, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { ApiError } from '@/lib/api';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';

type Lookup = { id: string; name: string; name_bn: string | null; company: { id: string } | null };

/** One page, five sections. A single idempotency key per page load makes a double-click harmless. */
export default function UserFormPage() {
    const { t, locale, me, toast, can } = useApp();
    const navigate = useNavigate();
    const roles = useFetch<{ data: RoleRow[] }>('/roles');
    const depts = useFetch<{ data: Lookup[] }>(can('workforce.employee.view') || can('identity.user.create') ? '/departments' : null);
    const desigs = useFetch<{ data: Lookup[] }>(can('workforce.employee.view') || can('identity.user.create') ? '/designations' : null);
    const key = useRef(crypto.randomUUID());
    const lock = useRef(false);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [secret, setSecret] = useState<{ password: string; username: string; id: string } | null>(null);
    const [f, setF] = useState({
        name: '', name_bn: '', phone: '', email: '', address: '', username: '', role_id: '', scope: 'company', company_id: '', branch_id: '',
        isEmployee: true, employment_type: 'full_time', department_id: '', designation_id: '', joining_date: '',
    });
    const set = (k: keyof typeof f, v: string | boolean) => setF((s) => ({ ...s, [k]: v }));

    const role = roles.data?.data.find((r) => String(r.id) === f.role_id);
    const company = me?.companies.find((c) => c.id === f.company_id);
    const scopes = useMemo(() => (['branch', 'company', 'group'] as const).filter((s) => {
        const rank = { branch: 1, company: 2, group: 3 };
        return role ? rank[s] <= rank[role.scope_limit] : true;
    }), [role]);

    const submit = async () => {
        if (lock.current) return;
        const next: Record<string, string> = {};
        if (!f.name.trim()) next.name = t('err.fieldRequired');
        if (!f.role_id) next.role_id = t('err.fieldRequired');
        if (f.scope !== 'group' && !f.company_id) next.company_id = t('err.fieldRequired');
        if (f.scope === 'branch' && !f.branch_id) next.branch_id = t('err.fieldRequired');
        if (f.email && !/^\S+@\S+\.\S+$/.test(f.email)) next.email = t('err.emailInvalid');
        setErrors(next);
        if (Object.keys(next).length) return;
        lock.current = true;
        setBusy(true);
        const opt = (v: string) => (v.trim() === '' ? null : v.trim());
        try {
            const body: Record<string, unknown> = {
                name: f.name.trim(), name_bn: opt(f.name_bn), phone: opt(f.phone), email: opt(f.email), address: opt(f.address), username: opt(f.username),
                role_id: Number(f.role_id), scope: f.scope, company_id: f.scope === 'group' ? null : f.company_id || null, branch_id: f.scope === 'branch' ? f.branch_id || null : null,
            };
            if (f.isEmployee && f.scope !== 'group') {
                body.employee = {
                    employment_type: f.employment_type, department_id: opt(f.department_id), designation_id: opt(f.designation_id), joining_date: opt(f.joining_date),
                    branch_ids: f.branch_id ? [f.branch_id] : [],
                };
            }
            const res = await fetchCreate(body, key.current);
            toast('success', t('user.created'));
            setSecret({ password: res.initial_password, username: res.data.username, id: res.data.id });
        } catch (e) {
            lock.current = false;
            key.current = crypto.randomUUID();   // a failed attempt must not block the corrected retry
            setBusy(false);
            if (e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length) setErrors(firstErrors(e.fieldErrors));
            else if (e instanceof ApiError && ['duplicate_username', 'duplicate_phone', 'duplicate_email'].includes(e.code)) setErrors({ [e.code === 'duplicate_username' ? 'username' : e.code === 'duplicate_phone' ? 'phone' : 'email']: e.message });
            else toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        }
    };

    const err = (k: string) => errors[k] || undefined;
    if (roles.error) return <ErrorState onRetry={roles.reload} />;
    const deptsFor = (depts.data?.data ?? []).filter((d) => !f.company_id || d.company?.id === f.company_id);
    const desigsFor = (desigs.data?.data ?? []).filter((d) => !f.company_id || d.company?.id === f.company_id);

    return (
        <>
            <PageHeader title={t('user.add')} description={t('user.form.desc')} />
            <div className="max-w-3xl space-y-5">
                <Card title={t('user.form.personal')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={`${t('org.form.name')} *`} id="u-name" error={err('name')}><TextInput id="u-name" value={f.name} onChange={(e) => set('name', e.target.value)} invalid={!!err('name')} maxLength={120} /></Field>
                        <Field label={t('org.form.nameBn')} id="u-name-bn" hint={t('org.form.optional')}><TextInput id="u-name-bn" lang="bn" value={f.name_bn} onChange={(e) => set('name_bn', e.target.value)} maxLength={120} /></Field>
                        <Field label={t('user.phone')} id="u-phone" error={err('phone')} hint={t('user.phoneHint')}><TextInput id="u-phone" inputMode="tel" value={f.phone} onChange={(e) => set('phone', e.target.value)} invalid={!!err('phone')} /></Field>
                        <Field label={t('user.address')} id="u-address" hint={t('org.form.optional')}><TextArea id="u-address" value={f.address} onChange={(e) => set('address', e.target.value)} maxLength={500} /></Field>
                    </div>
                </Card>
                <Card title={t('user.form.login')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('user.email')} id="u-email" error={err('email')} hint={t('user.emailHint')}><TextInput id="u-email" type="email" value={f.email} onChange={(e) => set('email', e.target.value)} invalid={!!err('email')} /></Field>
                        <Field label={t('user.username')} id="u-username" error={err('username')} hint={t('user.usernameHint')}><TextInput id="u-username" value={f.username} onChange={(e) => set('username', e.target.value)} invalid={!!err('username')} maxLength={30} /></Field>
                    </div>
                    <div className="mt-3"><Notice tone="info">{t('user.form.passwordNote')}</Notice></div>
                </Card>
                <Card title={t('user.form.organization')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={`${t('user.role')} *`} id="u-role" error={err('role_id')}>
                            <SelectInput id="u-role" value={f.role_id} onChange={(e) => set('role_id', e.target.value)} invalid={!!err('role_id')}>
                                <option value="">{t('user.chooseRole')}</option>
                                {(roles.data?.data ?? []).filter((r) => r.status === 'active').map((r) => <option key={r.id} value={r.id}>{localName(r, locale)}</option>)}
                            </SelectInput>
                        </Field>
                        <Field label={t('user.accessLevel')} id="u-scope">
                            <SelectInput id="u-scope" value={f.scope} onChange={(e) => setF((s) => ({ ...s, scope: e.target.value, branch_id: '' }))}>
                                {scopes.map((s) => <option key={s} value={s}>{t(`user.scope.${s}` as never)}</option>)}
                            </SelectInput>
                        </Field>
                        {f.scope !== 'group' && (
                            <Field label={`${t('user.company')} *`} id="u-company" error={err('company_id')}>
                                <SelectInput id="u-company" value={f.company_id} onChange={(e) => setF((s) => ({ ...s, company_id: e.target.value, branch_id: '', department_id: '', designation_id: '' }))} invalid={!!err('company_id')}>
                                    <option value="">{t('user.chooseCompany')}</option>
                                    {(me?.companies ?? []).filter((c) => c.status !== 'archived').map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}
                                </SelectInput>
                            </Field>
                        )}
                        {f.scope === 'branch' && (
                            <Field label={`${t('user.branch')} *`} id="u-branch" error={err('branch_id')}>
                                <SelectInput id="u-branch" value={f.branch_id} onChange={(e) => set('branch_id', e.target.value)} invalid={!!err('branch_id')} disabled={!company}>
                                    <option value="">{t('user.chooseBranch')}</option>
                                    {(company?.branches ?? []).filter((b) => b.status !== 'archived').map((b) => <option key={b.id} value={b.id}>{localName(b, locale)}</option>)}
                                </SelectInput>
                            </Field>
                        )}
                    </div>
                    <p className="mt-3 text-xs text-muted">{t('user.form.roleHint')}</p>
                </Card>
                {f.scope !== 'group' && (
                    <Card title={t('user.form.employment')}>
                        <label className="mb-3 flex items-center gap-2 text-sm"><input type="checkbox" checked={f.isEmployee} onChange={(e) => set('isEmployee', e.target.checked)} />{t('user.form.createEmployee')}</label>
                        {f.isEmployee && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label={t('emp.type')} id="u-etype">
                                    <SelectInput id="u-etype" value={f.employment_type} onChange={(e) => set('employment_type', e.target.value)}>
                                        {['full_time', 'part_time', 'contractual', 'daily_basis', 'intern', 'other'].map((x) => <option key={x} value={x}>{t(`emp.type.${x}` as never)}</option>)}
                                    </SelectInput>
                                </Field>
                                <Field label={t('emp.joining')} id="u-join" hint={t('org.form.optional')}><TextInput id="u-join" type="date" value={f.joining_date} onChange={(e) => set('joining_date', e.target.value)} /></Field>
                                <Field label={t('emp.department')} id="u-dept" hint={t('org.form.optional')}>
                                    <SelectInput id="u-dept" value={f.department_id} onChange={(e) => set('department_id', e.target.value)}><option value="">—</option>{deptsFor.map((d) => <option key={d.id} value={d.id}>{localName(d, locale)}</option>)}</SelectInput>
                                </Field>
                                <Field label={t('emp.designation')} id="u-desig" hint={t('org.form.optional')}>
                                    <SelectInput id="u-desig" value={f.designation_id} onChange={(e) => set('designation_id', e.target.value)}><option value="">—</option>{desigsFor.map((d) => <option key={d.id} value={d.id}>{localName(d, locale)}</option>)}</SelectInput>
                                </Field>
                            </div>
                        )}
                    </Card>
                )}
                <div className="flex gap-2">
                    <Button loading={busy} onClick={() => void submit()}>{t('user.create')}</Button>
                    <Button variant="secondary" disabled={busy} onClick={() => navigate('/users')}>{t('common.cancel')}</Button>
                </div>
            </div>
            <PasswordRevealDialog password={secret?.password ?? null} username={secret?.username} onClose={() => { const id = secret?.id; setSecret(null); navigate(id ? `/users/${id}` : '/users'); }} />
        </>
    );
}

/** Same as api() but adds the Idempotency-Key header that api() does not know about. */
export async function fetchCreate(body: unknown, key: string) {
    const base = document.querySelector('meta[name="app-base"]')?.getAttribute('content') ?? '';
    const xsrf = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
    const res = await fetch(`${base}/api/v1/users`, {
        method: 'POST', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf, 'Idempotency-Key': key },
        body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new ApiError(res.status, data.code ?? 'error', data.message ?? 'Request failed', data);
    return data as { data: { id: string; username: string }; initial_password: string };
}
