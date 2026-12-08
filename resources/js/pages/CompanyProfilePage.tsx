import { BranchFormDialog, type BranchRow } from '@/components/BranchForm';
import { BranchTable } from '@/components/BranchTable';
import { Icon } from '@/components/Icons';
import { ModuleChecklist, type RegistryModule } from '@/components/ModuleChecklist';
import { CompanyAvatar, EntityStatusBadge, Pager, Tabs, type Meta } from '@/components/org';
import { EmptyState, ErrorState, Notice, Skeleton, TableSkeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, StatusBadge, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { formatDateTime, formatMoneyMinor, formatNumber, localName, minorToMajorString, parseMajorToMinor, timezones } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import type { EntityStatus } from '@/state/types';
import { useEffect, useMemo, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import type { MessageKey } from '@/i18n';

type Profile = {
    id: string; code: string; name: string; name_bn: string | null; status: EntityStatus; description: string | null; email: string | null; phone: string | null;
    whatsapp: string | null; website: string | null; address: string | null; established_on: string | null; currency: string; timezone: string; preferred_locale: string | null;
    business_type: { code: string; name: string; name_bn: string | null } | null; has_logo: boolean; logo_version: number | null;
    branches_count: number; assigned_users_count: number; enabled_modules_count: number; operational_modules_count: number;
    threshold: { amount_minor: number | null; currency: string; source: string };
    abilities: { update: boolean; archive: boolean; manage_branches: boolean; manage_modules: boolean; manage_settings: boolean; view_activity: boolean };
    recent_activity: { id: number; action: string; occurred_at: string }[];
};

const actionLabel = (t: ReturnType<typeof useApp>['t'], action: string) => {
    const key = `activity.${action}` as MessageKey;
    const text = t(key);
    return text === key ? action : text;
};

export default function CompanyProfilePage() {
    const { id } = useParams();
    const { t, locale } = useApp();
    const [params, setParams] = useSearchParams();
    const tab = params.get('tab') ?? 'overview';
    const profile = useFetch<{ data: Profile }>(`/companies/${id}`);
    const c = profile.data?.data;

    if (profile.loading && !c) return <Skeleton className="h-64" />;
    if (profile.error?.status === 404) return <Card><EmptyState title={t('err.notFound')} body={t('err.notFoundBody')} icon="alert" /></Card>;
    if (profile.error || !c) return <ErrorState onRetry={profile.reload} />;

    const tabs = [
        { key: 'overview', label: t('profile.tab.overview') },
        { key: 'branches', label: t('profile.tab.branches') },
        { key: 'modules', label: t('profile.tab.modules') },
        { key: 'settings', label: t('profile.tab.settings') },
        ...(c.abilities.view_activity ? [{ key: 'activity', label: t('profile.tab.activity') }] : []),
    ];
    const active = tabs.some((x) => x.key === tab) ? tab : 'overview';

    return (
        <>
            <div className="mb-1 text-sm"><Link to="/companies" className="text-link hover:underline">← {t('org.companies.title')}</Link></div>
            <PageHeader
                title={localName(c, locale)}
                description={c.business_type ? localName(c.business_type, locale) : undefined}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {c.abilities.update && c.status !== 'archived' && (
                            <Link to={`/companies/${c.id}/edit`} className="inline-flex h-9 items-center gap-2 rounded-md bg-primary px-3.5 text-sm font-medium text-primary-fg hover:bg-primary-hover"><Icon name="edit" size={16} />{t('profile.editCompany')}</Link>
                        )}
                        {c.abilities.manage_branches && (
                            <Link to={`/branches?company=${c.id}`} className="inline-flex h-9 items-center gap-2 rounded-md border border-border px-3.5 text-sm font-medium hover:bg-surface-2"><Icon name="branch" size={16} />{t('profile.manageBranches')}</Link>
                        )}
                    </div>
                }
            />
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <CompanyAvatar id={c.id} name={c.name} hasLogo={c.has_logo} version={c.logo_version} size={56} />
                <code className="rounded bg-surface-2 px-2 py-1 text-sm">{c.code}</code>
                <EntityStatusBadge status={c.status} />
            </div>
            {c.status === 'inactive' && <div className="mb-4"><Notice tone="warning">{t('profile.inactiveNote')}</Notice></div>}
            {c.status === 'archived' && <div className="mb-4"><Notice tone="warning">{t('profile.archivedNote')}</Notice></div>}
            <Tabs label={t('profile.tabs')} tabs={tabs} active={active} onChange={(k) => setParams(k === 'overview' ? {} : { tab: k })} />
            <div role="tabpanel" id={`panel-${active}`} aria-labelledby={`tab-${active}`}>
                {active === 'overview' && <Overview c={c} />}
                {active === 'branches' && <BranchesTab c={c} onChanged={profile.reload} />}
                {active === 'modules' && <ModulesTab c={c} onChanged={profile.reload} />}
                {active === 'settings' && <SettingsTab c={c} onChanged={profile.reload} />}
                {active === 'activity' && <ActivityTab c={c} />}
            </div>
        </>
    );
}

function Overview({ c }: { c: Profile }) {
    const { t, locale } = useApp();
    const dash = '—';
    const rows: [string, string | null][] = [
        [t('org.col.type'), c.business_type ? localName(c.business_type, locale) : null],
        [t('org.form.email'), c.email], [t('org.form.phone'), c.phone], [t('org.form.whatsapp'), c.whatsapp], [t('org.form.website'), c.website],
        [t('org.form.address'), c.address], [t('org.form.established'), c.established_on], [t('org.form.description'), c.description],
    ];
    return (
        <div className="space-y-5">
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {([
                    ['branches', c.branches_count], ['users', c.assigned_users_count], ['modules', c.enabled_modules_count], ['operational', c.operational_modules_count],
                ] as const).map(([k, v]) => (
                    <Card key={k}><p className="text-sm text-muted">{t(`profile.kpi.${k}` as MessageKey)}</p><p className="tnum mt-1 text-2xl font-semibold">{formatNumber(v, locale)}</p></Card>
                ))}
            </div>
            <p className="text-xs text-muted">{t('profile.kpiNote')}</p>
            <div className="grid gap-5 lg:grid-cols-3">
                <Card title={t('profile.details')} className="lg:col-span-2">
                    <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                        {rows.map(([k, v]) => (
                            <div key={k} className={k === t('org.form.description') || k === t('org.form.address') ? 'sm:col-span-2' : ''}>
                                <dt className="text-xs text-muted">{k}</dt>
                                <dd className="mt-0.5 break-words text-sm">{v ? (k === t('org.form.website') ? <a href={v} target="_blank" rel="noopener noreferrer" className="text-link underline">{v}</a> : v) : dash}</dd>
                            </div>
                        ))}
                    </dl>
                </Card>
                <Card title={t('profile.recent')}>
                    {c.abilities.view_activity ? (c.recent_activity.length === 0 ? <p className="text-sm text-muted">{t('profile.noActivity')}</p> : (
                        <ul className="space-y-2">
                            {c.recent_activity.map((a) => (
                                <li key={a.id} className="text-sm"><span className="block">{actionLabel(t, a.action)}</span><span className="text-xs text-muted">{formatDateTime(a.occurred_at, locale)}</span></li>
                            ))}
                        </ul>
                    )) : <p className="text-sm text-muted">{t('profile.noActivityAccess')}</p>}
                </Card>
            </div>
        </div>
    );
}

function BranchesTab({ c, onChanged }: { c: Profile; onChanged: () => void }) {
    const { t } = useApp();
    const [adding, setAdding] = useState(false);
    const list = useFetch<{ data: BranchRow[]; meta: Meta }>(`/branches?company=${c.id}&status=all&per_page=100&sort=name`);
    const reload = () => { list.reload(); onChanged(); };
    return (
        <Card title={t('org.branches.title')} actions={c.abilities.manage_branches && c.status === 'active' && <Button onClick={() => setAdding(true)}><Icon name="plus" size={16} />{t('org.branch.add')}</Button>}>
            {list.loading && !list.data ? <TableSkeleton cols={5} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? (
                <EmptyState title={t('profile.noBranches')} body={c.abilities.manage_branches ? t('profile.noBranchesBody') : undefined} icon="branch" />
            ) : <BranchTable rows={list.data.data} showCompany={false} onChanged={reload} />}
            <BranchFormDialog open={adding} companyId={c.id} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); reload(); }} />
        </Card>
    );
}

type ModState = RegistryModule & { enabled: boolean; configured: boolean; operational: boolean };

function ModulesTab({ c, onChanged }: { c: Profile; onChanged: () => void }) {
    const { t, toast } = useApp();
    const mods = useFetch<{ data: ModState[] }>(`/companies/${c.id}/modules`);
    const [draft, setDraft] = useState<Set<string>>(new Set());
    const [busy, setBusy] = useState(false);
    const base = useMemo(() => new Set((mods.data?.data ?? []).filter((m) => m.enabled).map((m) => m.key)), [mods.data]);
    useEffect(() => setDraft(new Set(base)), [base]);
    const dirty = [...draft].some((k) => !base.has(k)) || [...base].some((k) => !draft.has(k));
    const editable = c.abilities.manage_modules && c.status !== 'archived';

    const save = async () => {
        const body: Record<string, boolean> = {};
        (mods.data?.data ?? []).forEach((m) => { if (draft.has(m.key) !== base.has(m.key)) body[m.key] = draft.has(m.key); });
        setBusy(true);
        try {
            await api('PUT', `/companies/${c.id}/modules`, { modules: body });
            toast('success', t('modules.saved'));
            mods.reload();
            onChanged();
        } catch (e) {
            toast('error', e instanceof ApiError ? (Object.values(e.fieldErrors)[0]?.[0] ?? e.message) : t('err.genericBody'));
        } finally { setBusy(false); }
    };
    const applyTemplate = async () => {
        setBusy(true);
        try {
            const r = await api<{ changes: { added: string[] } }>('POST', `/companies/${c.id}/modules/apply-template`, {});
            toast('success', t('modules.templateApplied', { n: r.changes.added.length }));
            mods.reload();
            onChanged();
        } catch (e) { toast('error', e instanceof ApiError ? e.message : t('err.genericBody')); } finally { setBusy(false); }
    };

    if (mods.loading && !mods.data) return <Skeleton className="h-48" />;
    if (mods.error || !mods.data) return <ErrorState onRetry={mods.reload} />;
    return (
        <Card title={t('profile.tab.modules')} subtitle={t('modules.subtitle')}
            actions={editable && <div className="flex gap-2"><Button variant="secondary" disabled={busy} onClick={() => void applyTemplate()}><Icon name="layers" size={16} />{t('modules.applyTemplate')}</Button><Button disabled={!dirty} loading={busy} onClick={() => void save()}>{t('common.save')}</Button></div>}>
            <div className="mb-3"><Notice tone="info">{t('modules.plannedNote')}</Notice></div>
            <ModuleChecklist modules={mods.data.data} selected={draft} disabled={!editable} idPrefix="co-mod"
                onToggle={(k, on) => setDraft((s) => { const n = new Set(s); if (on) n.add(k); else n.delete(k); return n; })} />
            <p className="mt-3 text-xs text-muted">{t('modules.noPermissionNote')}</p>
        </Card>
    );
}

type Settings = {
    currency: string; timezone: string; preferred_locale: string | null;
    expense_approval_threshold: { global_amount_minor: number; override_amount_minor: number | null; effective_amount_minor: number; source: string; inherited: boolean };
    branches: { id: string; code: string; name: string; name_bn: string | null; override_amount_minor: number | null; effective_amount_minor: number; source: string }[];
};

function SettingsTab({ c, onChanged }: { c: Profile; onChanged: () => void }) {
    const { t, locale, toast } = useApp();
    const s = useFetch<{ data: Settings }>(`/companies/${c.id}/settings`);
    const [f, setF] = useState({ currency: 'BDT', timezone: 'Asia/Dhaka', preferred_locale: '', threshold: '', inherit: true });
    const [err, setErr] = useState('');
    const [busy, setBusy] = useState(false);
    const d = s.data?.data;
    useEffect(() => {
        if (!d) return;
        setF({ currency: d.currency, timezone: d.timezone, preferred_locale: d.preferred_locale ?? '', threshold: minorToMajorString(d.expense_approval_threshold.override_amount_minor), inherit: d.expense_approval_threshold.inherited });
    }, [d]);
    const editable = c.abilities.manage_settings && c.status !== 'archived';

    if (s.loading && !d) return <Skeleton className="h-48" />;
    if (s.error || !d) return <ErrorState onRetry={s.reload} />;
    const th = d.expense_approval_threshold;
    const src = (source: string) => (source === 'organization' ? t('settings.src.global') : source === 'company' ? t('settings.src.company') : t('settings.src.branch'));

    const save = async () => {
        setErr('');
        const minor = f.inherit ? null : parseMajorToMinor(f.threshold);
        if (!f.inherit && minor === null) { setErr(t('org.err.amount')); return; }
        setBusy(true);
        try {
            await api('PUT', `/companies/${c.id}/settings`, { currency: f.currency, timezone: f.timezone, preferred_locale: f.preferred_locale || null, expense_threshold_minor: minor });
            toast('success', t('settings.saved'));
            s.reload();
            onChanged();
        } catch (e) { toast('error', e instanceof ApiError ? (Object.values(e.fieldErrors)[0]?.[0] ?? e.message) : t('err.genericBody')); } finally { setBusy(false); }
    };

    return (
        <div className="space-y-5">
            <Card title={t('settings.threshold')} subtitle={t('settings.thresholdHint')}>
                <div className="mb-3 flex flex-wrap items-center gap-2">
                    <span className="tnum text-2xl font-semibold">{formatMoneyMinor(th.effective_amount_minor, d.currency, locale)}</span>
                    <StatusBadge tone={th.inherited ? 'neutral' : 'primary'}>{th.inherited ? t('settings.inherited') : t('settings.overridden')}</StatusBadge>
                    <span className="text-xs text-muted">{t('settings.globalIs', { v: formatMoneyMinor(th.global_amount_minor, d.currency, locale) })}</span>
                </div>
                {editable ? (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="sm:col-span-2 flex items-center gap-2">
                            <input id="s-inherit" type="checkbox" className="h-4 w-4" checked={f.inherit} onChange={(e) => setF({ ...f, inherit: e.target.checked })} />
                            <label htmlFor="s-inherit" className="text-sm">{t('settings.useGlobal')}</label>
                        </div>
                        <Field label={t('org.form.threshold', { cur: f.currency })} id="s-threshold" error={err}>
                            <TextInput id="s-threshold" inputMode="decimal" disabled={f.inherit} value={f.threshold} onChange={(e) => setF({ ...f, threshold: e.target.value })} invalid={!!err} />
                        </Field>
                    </div>
                ) : <p className="text-sm text-muted">{t('settings.readOnly')}</p>}
            </Card>
            <Card title={t('settings.general')}>
                <div className="grid gap-4 sm:grid-cols-3">
                    <Field label={t('org.form.currency')} id="s-currency"><SelectInput id="s-currency" disabled={!editable} value={f.currency} onChange={(e) => setF({ ...f, currency: e.target.value })}>{['BDT', 'USD', 'EUR', 'GBP', 'INR', 'SAR', 'AED', 'MYR'].map((x) => <option key={x}>{x}</option>)}</SelectInput></Field>
                    <Field label={t('org.form.timezone')} id="s-tz"><SelectInput id="s-tz" disabled={!editable} value={f.timezone} onChange={(e) => setF({ ...f, timezone: e.target.value })}>{(timezones().includes(f.timezone) ? timezones() : [f.timezone, ...timezones()]).map((z) => <option key={z}>{z}</option>)}</SelectInput></Field>
                    <Field label={t('org.form.language')} id="s-locale"><SelectInput id="s-locale" disabled={!editable} value={f.preferred_locale} onChange={(e) => setF({ ...f, preferred_locale: e.target.value })}><option value="">{t('org.form.inheritGlobal')}</option><option value="en">English</option><option value="bn">বাংলা</option></SelectInput></Field>
                </div>
                <p className="mt-3 text-xs text-muted">{t('settings.generalNote')}</p>
                {editable && <div className="mt-4 flex justify-end"><Button loading={busy} onClick={() => void save()}>{t('common.save')}</Button></div>}
            </Card>
            <Card title={t('settings.branchOverrides')} subtitle={t('settings.branchOverridesHint')}>
                {d.branches.length === 0 ? <p className="text-sm text-muted">{t('profile.noBranches')}</p> : (
                    <ul className="divide-y divide-border">
                        {d.branches.map((b) => (
                            <li key={b.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                <span>{localName(b, locale)} <code className="ml-1 text-xs text-muted">{b.code}</code></span>
                                <span className="flex items-center gap-2"><span className="tnum">{formatMoneyMinor(b.effective_amount_minor, d.currency, locale)}</span><StatusBadge tone={b.source === 'branch' ? 'primary' : 'neutral'}>{src(b.source)}</StatusBadge></span>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
        </div>
    );
}

type Activity = { id: number; occurred_at: string; action: string; actor: string | null; old_values: Record<string, unknown> | null; new_values: Record<string, unknown> | null };

function ActivityTab({ c }: { c: Profile }) {
    const { t, locale } = useApp();
    const [page, setPage] = useState(1);
    const list = useFetch<{ data: Activity[]; meta: Meta }>(`/companies/${c.id}/activity?page=${page}&per_page=15`);
    return (
        <Card title={t('profile.tab.activity')} subtitle={t('profile.activityHint')}>
            {list.loading && !list.data ? <TableSkeleton cols={3} /> : list.error ? <ErrorState onRetry={list.reload} /> : !list.data || list.data.data.length === 0 ? <EmptyState title={t('profile.noActivity')} icon="log" /> : (
                <>
                    <ul className="divide-y divide-border">
                        {list.data.data.map((a) => (
                            <li key={a.id} className="py-2.5">
                                <div className="flex flex-wrap items-baseline justify-between gap-2"><span className="text-sm font-medium">{actionLabel(t, a.action)}</span><span className="text-xs text-muted">{formatDateTime(a.occurred_at, locale)}</span></div>
                                <p className="text-xs text-muted">{t('profile.by', { name: a.actor ?? t('profile.system') })}</p>
                                {(a.old_values || a.new_values) && (
                                    <details className="mt-1 text-xs"><summary className="cursor-pointer text-link">{t('profile.changes')}</summary>
                                        <pre className="mt-1 overflow-x-auto rounded bg-surface-2 p-2">{JSON.stringify({ before: a.old_values, after: a.new_values }, null, 2)}</pre>
                                    </details>
                                )}
                            </li>
                        ))}
                    </ul>
                    <Pager meta={list.data.meta} onPage={setPage} />
                </>
            )}
        </Card>
    );
}
