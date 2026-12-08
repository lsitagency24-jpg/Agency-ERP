import { ConfirmDialog } from '@/components/ConfirmDialog';
import { DataTable } from '@/components/DataTable';
import { Tabs, FormDialog, Pager, type Meta } from '@/components/org';
import { PasswordRevealDialog, RoleChips, UserStatusBadge, type PermissionRow, type PersonRow, type RoleAssignment, type RoleRow } from '@/components/people';
import { EmptyState, ErrorState, Notice, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatDateTime, formatMoneyMinor, localName, minorToMajorString, parseMajorToMinor } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { useParams } from 'react-router-dom';
import type { MessageKey } from '@/i18n';

type Override = { id: string; permission: string; effect: 'allow' | 'deny'; scope: string; company_id: string | null; branch_id: string | null };
type Limit = { amount_minor: number; currency: string; source: string; inherited_minor: number; inherited_source: string; override_minor: number | null; allow_above: boolean };
type Detail = PersonRow & { expense_limit?: Limit | null; employment?: { employee_code: string; employment_type: string; employment_status: string; department: { name: string; name_bn: string | null } | null; designation: { name: string; name_bn: string | null } | null; joining_date: string | null; branches: { id: string; name: string; name_bn: string | null }[] } | null };

export default function UserProfilePage({ manager = false }: { manager?: boolean }) {
    const { id = '' } = useParams();
    const { t, locale, can } = useApp();
    const base = manager ? `/managers/${id}` : `/users/${id}`;
    const detail = useFetch<{ data: Detail }>(base);
    const [tab, setTab] = useState('overview');
    const u = detail.data?.data;

    const tabs = [
        { key: 'overview', label: t('prof.tab.overview') },
        { key: 'employment', label: t('prof.tab.employment') },
        ...(can('identity.user.view') ? [{ key: 'access', label: t('prof.tab.access') }, { key: 'orgaccess', label: t('prof.tab.orgAccess') }] : []),
        ...(can('identity.session.view') ? [{ key: 'security', label: t('prof.tab.security') }, { key: 'logins', label: t('prof.tab.logins') }] : []),
        ...(can('identity.user.view') ? [{ key: 'activity', label: t('prof.tab.activity') }] : []),
    ];

    if (detail.error) return detail.error.status === 404 ? <EmptyState title={t('prof.notFound')} icon="user" /> : <ErrorState onRetry={detail.reload} />;
    if (!u) return <div role="status"><span className="sr-only">{t('common.loading')}</span><Skeleton className="h-32" /></div>;

    return (
        <>
            <PageHeader title={locale === 'bn' && u.name_bn ? u.name_bn : u.name} description={`@${u.username}`} actions={<UserStatusBadge status={u.status} />} />
            <Tabs tabs={tabs} active={tab} onChange={setTab} label={t('prof.tabs')} />
            <div role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`}>
                {tab === 'overview' && <Overview u={u} manager={manager} reload={detail.reload} />}
                {tab === 'employment' && <Employment u={u} />}
                {tab === 'access' && <Access u={u} reload={detail.reload} />}
                {tab === 'orgaccess' && <OrgAccess u={u} />}
                {tab === 'security' && <Security u={u} reload={detail.reload} />}
                {tab === 'logins' && <Logins id={u.id} />}
                {tab === 'activity' && <Activity id={u.id} />}
            </div>
        </>
    );
}

function Row({ k, children }: { k: string; children: React.ReactNode }) {
    return <div className="flex justify-between gap-3 py-1.5 text-sm"><dt className="text-muted">{k}</dt><dd className="text-right font-medium">{children || '—'}</dd></div>;
}

function Overview({ u, manager, reload }: { u: Detail; manager: boolean; reload: () => void }) {
    const { t, locale, can, toast } = useApp();
    const [edit, setEdit] = useState(false);
    const [limitOpen, setLimitOpen] = useState(false);
    const [amount, setAmount] = useState('');
    const [above, setAbove] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const l = u.expense_limit;

    const saveLimit = async (clear = false) => {
        const minor = clear ? null : parseMajorToMinor(amount);
        if (!clear && minor === null) { setErr(t('err.amountInvalid')); return; }
        setBusy(true);
        try {
            await api('PUT', `/managers/${u.id}/expense-limit`, { amount_minor: minor, allow_above: above });
            toast('success', t('mgr.limit.saved'));
            setLimitOpen(false);
            reload();
        } catch (e) { setErr(e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    return (
        <div className="grid gap-5 lg:grid-cols-2">
            <Card title={t('prof.personal')} actions={can('identity.user.update') ? <Button variant="secondary" onClick={() => setEdit(true)}>{t('org.edit')}</Button> : undefined}>
                <dl className="divide-y divide-border">
                    <Row k={t('user.username')}><code>{u.username}</code></Row>
                    <Row k={t('user.email')}>{u.email}</Row>
                    <Row k={t('user.phone')}>{u.phone}</Row>
                    <Row k={t('user.address')}>{u.address}</Row>
                    <Row k={t('user.company')}>{u.home_company ? localName(u.home_company, locale) : ''}</Row>
                    <Row k={t('user.roles')}><RoleChips roles={u.roles} /></Row>
                    <Row k={t('user.lastLogin')}>{u.last_login_at ? formatDateTime(u.last_login_at, locale) : t('user.never')}</Row>
                    <Row k={t('user.mustChange')}>{u.must_change_password ? t('common.yes') : t('common.no')}</Row>
                    {u.status !== 'active' && <Row k={t('user.reason')}>{u.status_reason}</Row>}
                </dl>
            </Card>
            {manager && (
                <Card title={t('mgr.limit.title')} subtitle={t('mgr.limit.subtitle')} actions={can('workforce.manager.manage') ? <Button variant="secondary" onClick={() => { setAmount(minorToMajorString(l?.override_minor ?? l?.amount_minor)); setAbove(!!l?.allow_above); setErr(''); setLimitOpen(true); }}>{t('org.edit')}</Button> : undefined}>
                    {l ? (
                        <dl className="divide-y divide-border">
                            <Row k={t('mgr.limit.effective')}><span className="tnum">{formatMoneyMinor(l.amount_minor, l.currency, locale)}</span></Row>
                            <Row k={t('mgr.limit.source')}>{t(`mgr.limit.src.${l.source}` as MessageKey)}</Row>
                            <Row k={t('mgr.limit.inherited')}><span className="tnum">{formatMoneyMinor(l.inherited_minor, l.currency, locale)}</span></Row>
                        </dl>
                    ) : <p className="text-sm text-muted">{t('mgr.limit.hidden')}</p>}
                    <p className="mt-3 text-xs text-muted">{t('mgr.limit.foundation')}</p>
                </Card>
            )}
            <EditDialog u={u} open={edit} onClose={() => setEdit(false)} onSaved={() => { setEdit(false); reload(); }} />
            <FormDialog open={limitOpen} title={t('mgr.limit.title')} onClose={() => setLimitOpen(false)}
                footer={<><Button variant="secondary" onClick={() => setLimitOpen(false)}>{t('common.cancel')}</Button>
                    {l?.override_minor !== null && l?.override_minor !== undefined && <Button variant="secondary" loading={busy} onClick={() => void saveLimit(true)}>{t('mgr.limit.clear')}</Button>}
                    <Button loading={busy} onClick={() => void saveLimit()}>{t('common.save')}</Button></>}>
                <Field label={`${t('mgr.limit.amount')} (BDT)`} id="lim" error={err}><TextInput id="lim" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} invalid={!!err} /></Field>
                <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={above} onChange={(e) => setAbove(e.target.checked)} />{t('mgr.limit.allowAbove')}</label>
                <Notice tone="info">{t('mgr.limit.rule')}</Notice>
            </FormDialog>
        </div>
    );
}

function EditDialog({ u, open, onClose, onSaved }: { u: Detail; open: boolean; onClose: () => void; onSaved: () => void }) {
    const { t, toast } = useApp();
    const [f, setF] = useState({ name: u.name, name_bn: u.name_bn ?? '', phone: u.phone ?? '', email: u.email ?? '', address: u.address ?? '' });
    const [busy, setBusy] = useState(false);
    const [errs, setErrs] = useState<Record<string, string>>({});
    const save = async () => {
        setBusy(true);
        try {
            const v = (x: string) => (x.trim() === '' ? null : x.trim());
            await api('PATCH', `/users/${u.id}`, { name: f.name.trim(), name_bn: v(f.name_bn), phone: v(f.phone), email: v(f.email), address: v(f.address) });
            toast('success', t('user.saved'));
            onSaved();
        } catch (e) {
            if (e instanceof ApiError && e.status === 422) setErrs(Object.fromEntries(Object.entries(e.fieldErrors).map(([k, v]) => [k, v[0]])) as Record<string, string>);
            else toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        } finally { setBusy(false); }
    };
    return (
        <FormDialog open={open} title={t('org.edit')} onClose={onClose} footer={<><Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button loading={busy} onClick={() => void save()}>{t('common.save')}</Button></>}>
            {(['name', 'name_bn', 'phone', 'email', 'address'] as const).map((k) => (
                <Field key={k} label={t(({ name: 'org.form.name', name_bn: 'org.form.nameBn', phone: 'user.phone', email: 'user.email', address: 'user.address' } as const)[k])} id={`e-${k}`} error={errs[k]}>
                    <TextInput id={`e-${k}`} value={f[k]} onChange={(e) => setF({ ...f, [k]: e.target.value })} invalid={!!errs[k]} />
                </Field>
            ))}
        </FormDialog>
    );
}

function Employment({ u }: { u: Detail }) {
    const { t, locale, can } = useApp();
    const e = u.employment;
    if (!can('workforce.employment.view') && !e) return <Notice tone="info">{t('prof.employmentHidden')}</Notice>;
    // Non-manager profile: look the employee up by account
    return <EmploymentLookup u={u} fromManager={e} locale={locale} />;
}

function EmploymentLookup({ u, fromManager, locale }: { u: Detail; fromManager: Detail['employment'] | undefined; locale: 'en' | 'bn' }) {
    const { t } = useApp();
    const list = useFetch<{ data: { employee_code: string; employment_type: string; employment_status: string; joining_date: string | null; department: { name: string; name_bn: string | null } | null; designation: { name: string; name_bn: string | null } | null; branches: { id: string; name: string; name_bn: string | null }[]; account: { id: string } | null }[] }>(fromManager ? null : `/employees?search=${encodeURIComponent(u.name)}&per_page=50`);
    const e = fromManager ?? list.data?.data.find((x) => x.account?.id === u.id);
    if (!fromManager && list.loading) return <Skeleton className="h-24" />;
    if (!e) return <EmptyState title={t('prof.noEmployment')} icon="user" />;
    return (
        <Card title={t('prof.tab.employment')}>
            <dl className="divide-y divide-border">
                <Row k={t('emp.code')}><code>{e.employee_code}</code></Row>
                <Row k={t('emp.type')}>{t(`emp.type.${e.employment_type}` as MessageKey)}</Row>
                <Row k={t('emp.status')}>{t(`emp.status.${e.employment_status}` as MessageKey)}</Row>
                <Row k={t('emp.department')}>{e.department ? localName(e.department, locale) : ''}</Row>
                <Row k={t('emp.designation')}>{e.designation ? localName(e.designation, locale) : ''}</Row>
                <Row k={t('emp.joining')}>{e.joining_date}</Row>
                <Row k={t('emp.branches')}>{e.branches.map((b) => localName(b, locale)).join(', ')}</Row>
            </dl>
        </Card>
    );
}

function OrgAccess({ u }: { u: Detail }) {
    const { t, locale } = useApp();
    const rows = u.roles;
    return (
        <Card title={t('prof.tab.orgAccess')} subtitle={t('prof.orgAccessHint')}>
            {rows.length === 0 ? <EmptyState title={t('prof.noAccess')} icon="building" /> : (
                <DataTable caption={t('prof.tab.orgAccess')} rows={rows} rowKey={(r) => r.id} pageSize={Number.MAX_SAFE_INTEGER}
                    columns={[
                        { key: 'l', header: t('user.accessLevel'), render: (r) => t(`user.scope.${r.scope}` as MessageKey) },
                        { key: 'c', header: t('user.company'), render: (r) => (r.company ? localName(r.company, locale) : t('user.scope.group')) },
                        { key: 'b', header: t('user.branch'), render: (r) => (r.branch ? localName(r.branch, locale) : '—') },
                        { key: 'r', header: t('user.role'), render: (r) => localName(r.role, locale) },
                    ]} />
            )}
        </Card>
    );
}

function Access({ u, reload }: { u: Detail; reload: () => void }) {
    const { t, locale, me, can, toast } = useApp();
    const roles = useFetch<{ data: RoleRow[] }>('/roles');
    const perms = useFetch<{ data: PermissionRow[] }>(can('access.role.view') ? '/permissions' : null);
    const overrides = useFetch<{ data: Override[] }>(`/users/${u.id}/overrides`);
    const [grant, setGrant] = useState(false);
    const [g, setG] = useState({ role_id: '', scope: 'company', company_id: '', branch_id: '' });
    const [revoke, setRevoke] = useState<RoleAssignment | null>(null);
    const [ov, setOv] = useState(false);
    const [o, setO] = useState({ permission: '', effect: 'deny', scope: 'company', company_id: '' });
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const self = u.id === me?.user.id;
    const company = me?.companies.find((c) => c.id === g.company_id);

    const wrap = async (fn: () => Promise<unknown>, done: MessageKey, after: () => void) => {
        setBusy(true); setErr('');
        try { await fn(); toast('success', t(done)); after(); } catch (e) { setErr(e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    return (
        <div className="space-y-5">
            {self && <Notice tone="info">{t('prof.selfNote')}</Notice>}
            <Card title={t('prof.roles')} actions={can('identity.assignment.manage') && !self ? <Button variant="secondary" onClick={() => { setErr(''); setGrant(true); }}>{t('prof.addRole')}</Button> : undefined}>
                {u.roles.length === 0 ? <EmptyState title={t('prof.noAccess')} icon="shield" /> : (
                    <ul className="divide-y divide-border">
                        {u.roles.map((r) => (
                            <li key={r.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                <span><strong>{localName(r.role, locale)}</strong> <span className="text-muted">· {r.branch ? localName(r.branch, locale) : r.company ? localName(r.company, locale) : t('user.scope.group')}</span></span>
                                {can('identity.assignment.manage') && !self && <Button variant="secondary" onClick={() => setRevoke(r)}>{t('prof.removeRole')}</Button>}
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <Card title={t('prof.overrides')} subtitle={t('prof.overridesHint')} actions={can('access.permission.manage') && !self ? <Button variant="secondary" onClick={() => { setErr(''); setOv(true); }}>{t('prof.addOverride')}</Button> : undefined}>
                {(overrides.data?.data ?? []).length === 0 ? <EmptyState title={t('prof.noOverrides')} icon="shield" /> : (
                    <ul className="divide-y divide-border">
                        {overrides.data!.data.map((x) => (
                            <li key={x.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                <span><code>{x.permission}</code> <StatusBadge tone={x.effect === 'deny' ? 'danger' : 'success'}>{t(`prof.effect.${x.effect}` as MessageKey)}</StatusBadge> <span className="text-muted">· {t(`user.scope.${x.scope}` as MessageKey)}</span></span>
                                {can('access.permission.manage') && !self && <Button variant="secondary" onClick={() => void wrap(() => api('DELETE', `/users/${u.id}/overrides/${x.id}`), 'prof.overrideRemoved', () => overrides.reload())}>{t('prof.removeRole')}</Button>}
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <FormDialog open={grant} title={t('prof.addRole')} onClose={() => setGrant(false)} footer={<><Button variant="secondary" onClick={() => setGrant(false)}>{t('common.cancel')}</Button>
                <Button loading={busy} onClick={() => void wrap(() => api('POST', `/users/${u.id}/roles`, { role_id: Number(g.role_id), scope: g.scope, company_id: g.scope === 'group' ? null : g.company_id || null, branch_id: g.scope === 'branch' ? g.branch_id || null : null }), 'prof.roleAdded', () => { setGrant(false); reload(); })}>{t('common.save')}</Button></>}>
                {err && <div role="alert"><Notice tone="danger">{err}</Notice></div>}
                <Field label={t('user.role')} id="g-role"><SelectInput id="g-role" value={g.role_id} onChange={(e) => setG({ ...g, role_id: e.target.value })}><option value="">{t('user.chooseRole')}</option>{(roles.data?.data ?? []).filter((r) => r.status === 'active').map((r) => <option key={r.id} value={r.id}>{localName(r, locale)}</option>)}</SelectInput></Field>
                <Field label={t('user.accessLevel')} id="g-scope"><SelectInput id="g-scope" value={g.scope} onChange={(e) => setG({ ...g, scope: e.target.value, branch_id: '' })}>{(['branch', 'company', 'group'] as const).map((s) => <option key={s} value={s}>{t(`user.scope.${s}` as MessageKey)}</option>)}</SelectInput></Field>
                {g.scope !== 'group' && <Field label={t('user.company')} id="g-co"><SelectInput id="g-co" value={g.company_id} onChange={(e) => setG({ ...g, company_id: e.target.value, branch_id: '' })}><option value="">{t('user.chooseCompany')}</option>{(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}</SelectInput></Field>}
                {g.scope === 'branch' && <Field label={t('user.branch')} id="g-br"><SelectInput id="g-br" value={g.branch_id} onChange={(e) => setG({ ...g, branch_id: e.target.value })}><option value="">{t('user.chooseBranch')}</option>{(company?.branches ?? []).map((b) => <option key={b.id} value={b.id}>{localName(b, locale)}</option>)}</SelectInput></Field>}
            </FormDialog>
            <ConfirmDialog open={!!revoke} busy={busy} danger title={t('prof.confirmRemove.title')} body={t('prof.confirmRemove.body')} confirmLabel={t('prof.removeRole')}
                onCancel={() => setRevoke(null)} onConfirm={() => void wrap(() => api('DELETE', `/users/${u.id}/roles/${revoke!.id}`), 'prof.roleRemoved', () => { setRevoke(null); reload(); })} />
            <FormDialog open={ov} title={t('prof.addOverride')} onClose={() => setOv(false)} footer={<><Button variant="secondary" onClick={() => setOv(false)}>{t('common.cancel')}</Button>
                <Button loading={busy} onClick={() => void wrap(() => api('PUT', `/users/${u.id}/overrides`, { permission: o.permission, effect: o.effect, scope: o.scope, company_id: o.scope === 'group' ? null : o.company_id || null }), 'prof.overrideSaved', () => { setOv(false); overrides.reload(); })}>{t('common.save')}</Button></>}>
                {err && <div role="alert"><Notice tone="danger">{err}</Notice></div>}
                <Notice tone="warning">{t('prof.overrideWarn')}</Notice>
                <Field label={t('prof.permission')} id="o-perm"><SelectInput id="o-perm" value={o.permission} onChange={(e) => setO({ ...o, permission: e.target.value })}><option value="">—</option>{(perms.data?.data ?? []).filter((p) => p.status === 'implemented').map((p) => <option key={p.key} value={p.key}>{p.key}</option>)}</SelectInput></Field>
                <Field label={t('prof.effect')} id="o-eff"><SelectInput id="o-eff" value={o.effect} onChange={(e) => setO({ ...o, effect: e.target.value })}><option value="deny">{t('prof.effect.deny')}</option><option value="allow">{t('prof.effect.allow')}</option></SelectInput></Field>
                <Field label={t('user.accessLevel')} id="o-sc"><SelectInput id="o-sc" value={o.scope} onChange={(e) => setO({ ...o, scope: e.target.value })}><option value="company">{t('user.scope.company')}</option><option value="group">{t('user.scope.group')}</option></SelectInput></Field>
                {o.scope === 'company' && <Field label={t('user.company')} id="o-co"><SelectInput id="o-co" value={o.company_id} onChange={(e) => setO({ ...o, company_id: e.target.value })}><option value="">{t('user.chooseCompany')}</option>{(me?.companies ?? []).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}</SelectInput></Field>}
            </FormDialog>
        </div>
    );
}

type Sess = { ref: string; ip_address: string | null; device: string; last_activity_at: string; is_current: boolean };

function Security({ u, reload }: { u: Detail; reload: () => void }) {
    const { t, locale, can, me, toast } = useApp();
    const sessions = useFetch<{ data: Sess[]; supported: boolean }>(`/users/${u.id}/sessions`);
    const [reset, setReset] = useState(false);
    const [secret, setSecret] = useState<string | null>(null);
    const [status, setStatus] = useState<'suspend' | 'activate' | 'archive' | 'restore' | null>(null);
    const [busy, setBusy] = useState(false);
    const self = u.id === me?.user.id;
    const go = async (fn: () => Promise<unknown>, after: () => void) => { setBusy(true); try { await fn(); after(); } catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); } };
    return (
        <div className="space-y-5">
            <Card title={t('prof.account')}>
                <div className="flex flex-wrap gap-2">
                    {can('identity.user.password_reset') && !self && u.status !== 'archived' && <Button variant="secondary" onClick={() => setReset(true)}>{t('user.resetPassword')}</Button>}
                    {can('identity.user.status') && !self && (u.status === 'active' ? <Button variant="danger" onClick={() => setStatus('suspend')}>{t('user.suspend')}</Button> : u.status === 'suspended' ? <Button onClick={() => setStatus('activate')}>{t('user.activate')}</Button> : null)}
                    {can('identity.user.status') && !self && (u.status === 'archived' ? <Button onClick={() => setStatus('restore')}>{t('org.restore')}</Button> : <Button variant="secondary" onClick={() => setStatus('archive')}>{t('org.archive')}</Button>)}
                </div>
                <p className="mt-3 text-xs text-muted">{t('prof.securityHint')}</p>
            </Card>
            <Card title={t('prof.sessions')} subtitle={t('prof.sessionsHint')} actions={can('identity.session.revoke') && (sessions.data?.data.length ?? 0) > 0 ? <Button variant="secondary" loading={busy} onClick={() => void go(() => api('DELETE', `/users/${u.id}/sessions`), () => { toast('success', t('prof.sessionsRevoked')); sessions.reload(); })}>{t('prof.revokeAll')}</Button> : undefined}>
                {sessions.data && !sessions.data.supported ? <Notice tone="info">{t('prof.sessionsUnsupported')}</Notice> : (sessions.data?.data ?? []).length === 0 ? <EmptyState title={t('prof.noSessions')} icon="lock" /> : (
                    <ul className="divide-y divide-border">
                        {sessions.data!.data.map((s) => (
                            <li key={s.ref} className="flex items-center justify-between gap-3 py-2 text-sm">
                                <span>{s.device} <span className="text-muted">· {s.ip_address ?? '—'} · {formatDateTime(s.last_activity_at, locale)}</span></span>
                                {can('identity.session.revoke') && <Button variant="secondary" disabled={busy} onClick={() => void go(() => api('DELETE', `/users/${u.id}/sessions/${s.ref}`), () => { toast('success', t('prof.sessionRevoked')); sessions.reload(); })}>{t('prof.revoke')}</Button>}
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <ConfirmDialog open={reset} busy={busy} danger title={t('user.confirm.reset.title', { name: u.name })} body={t('user.confirm.reset.body')} confirmLabel={t('user.confirm.reset.cta')} onCancel={() => setReset(false)}
                onConfirm={() => void go(async () => { const r = await api<{ initial_password: string }>('POST', `/users/${u.id}/reset-password`); setSecret(r.initial_password); }, () => { setReset(false); sessions.reload(); })} />
            <ConfirmDialog open={!!status} busy={busy} danger={status === 'suspend' || status === 'archive'} title={status ? t(`user.confirm.${status}.title` as MessageKey, { name: u.name }) : ''} body={status ? t(`user.confirm.${status}.body` as MessageKey) : ''} confirmLabel={status ? t(`user.confirm.${status}.cta` as MessageKey) : ''} onCancel={() => setStatus(null)}
                onConfirm={() => void go(() => api('POST', `/users/${u.id}/${status}`, {}), () => { toast('success', t(`user.done.${status}` as MessageKey)); setStatus(null); reload(); })} />
            <PasswordRevealDialog password={secret} username={u.username} onClose={() => setSecret(null)} />
        </div>
    );
}

type Ev = { event: string; ip_address: string | null; user_agent: string | null; at: string };
function Logins({ id }: { id: string }) {
    const { t, locale } = useApp();
    const [page, setPage] = useState(1);
    const list = useFetch<{ data: Ev[]; meta: Meta }>(`/users/${id}/login-history?page=${page}`);
    if (list.error) return <ErrorState onRetry={list.reload} />;
    if (!list.data) return <Skeleton className="h-24" />;
    return (
        <Card title={t('prof.tab.logins')} subtitle={t('prof.loginsHint')}>
            {list.data.data.length === 0 ? <EmptyState title={t('prof.noLogins')} icon="log" /> : (
                <>
                    <DataTable caption={t('prof.tab.logins')} rows={list.data.data} rowKey={(r) => r.at + r.event} pageSize={Number.MAX_SAFE_INTEGER}
                        columns={[
                            { key: 'e', header: t('prof.event'), render: (r) => (<StatusBadge tone={r.event === 'failed' ? 'danger' : 'neutral'}>{t(`ev.${r.event}` as MessageKey)}</StatusBadge>) },
                            { key: 'i', header: 'IP', render: (r) => r.ip_address ?? '—' },
                            { key: 'u', header: t('prof.device'), render: (r) => <span className="block max-w-xs truncate text-xs" title={r.user_agent ?? ''}>{r.user_agent ?? '—'}</span> },
                            { key: 't', header: t('prof.when'), render: (r) => formatDateTime(r.at, locale) },
                        ]} />
                    <Pager meta={list.data.meta} onPage={setPage} />
                </>
            )}
        </Card>
    );
}

function Activity({ id }: { id: string }) {
    const { t, locale } = useApp();
    const list = useFetch<{ data: { action: string; at: string }[]; assignment_history: { action: string; role: string | null; scope: string | null; at: string }[] }>(`/users/${id}/activity`);
    if (list.error) return <ErrorState onRetry={list.reload} />;
    if (!list.data) return <Skeleton className="h-24" />;
    return (
        <div className="grid gap-5 lg:grid-cols-2">
            <Card title={t('prof.activity')}>
                {list.data.data.length === 0 ? <EmptyState title={t('prof.noActivity')} icon="log" /> : (
                    <ul className="divide-y divide-border">{list.data.data.map((a, i) => <li key={i} className="flex justify-between gap-2 py-2 text-sm"><code className="break-all">{a.action}</code><time className="shrink-0 text-xs text-muted">{formatDateTime(a.at, locale)}</time></li>)}</ul>
                )}
            </Card>
            <Card title={t('prof.assignmentHistory')}>
                {list.data.assignment_history.length === 0 ? <EmptyState title={t('prof.noActivity')} icon="log" /> : (
                    <ul className="divide-y divide-border">{list.data.assignment_history.map((a, i) => <li key={i} className="flex justify-between gap-2 py-2 text-sm"><span><code>{a.action}</code> {a.role && <span className="text-muted">· {a.role}</span>}</span><time className="shrink-0 text-xs text-muted">{formatDateTime(a.at, locale)}</time></li>)}</ul>
                )}
            </Card>
        </div>
    );
}
