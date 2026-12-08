import { ModuleChecklist, type RegistryModule } from '@/components/ModuleChecklist';
import { Icon } from '@/components/Icons';
import { firstErrors } from '@/components/org';
import { CompanyAvatar } from '@/components/org';
import { ErrorState, Notice, Skeleton } from '@/components/States';
import { Button, Card, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { localName, parseMajorToMinor, timezones } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { NoAccessPage } from './ErrorPages';

type Type = { code: string; name: string; name_bn: string | null; status: string; default_modules: string[] };
type Company = {
    id: string; code: string; name: string; name_bn: string | null; description: string | null; email: string | null; phone: string | null;
    whatsapp: string | null; website: string | null; address: string | null; established_on: string | null;
    business_type: { code: string } | null; has_logo: boolean; logo_version: number | null; status: string;
};

const CURRENCIES = ['BDT', 'USD', 'EUR', 'GBP', 'INR', 'SAR', 'AED', 'MYR'];
const blank = { name: '', name_bn: '', business_type: '', description: '', established_on: '', email: '', phone: '', whatsapp: '', website: '', address: '',
    currency: 'BDT', timezone: 'Asia/Dhaka', preferred_locale: '', threshold: '', branch_name: '', branch_name_bn: '', branch_code: '', branch_address: '' };

export default function CompanyFormPage() {
    const { id } = useParams();
    const editing = !!id;
    const { t, locale, can, toast, refresh } = useApp();
    const navigate = useNavigate();
    const [f, setF] = useState(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [logo, setLogo] = useState<File | null>(null);
    const [modules, setModules] = useState<Set<string>>(new Set());
    const [touchedModules, setTouchedModules] = useState(false);
    const submitting = useRef(false);

    const company = useFetch<{ data: Company }>(editing ? `/companies/${id}` : null);
    const types = useFetch<{ data: Type[] }>('/business-types');
    const registry = useFetch<{ data: RegistryModule[] }>(!editing && can('organization.company_module.view') ? '/modules' : null);
    const tz = useMemo(timezones, []);

    useEffect(() => {
        const c = company.data?.data;
        if (!c) return;
        setF({ ...blank, name: c.name, name_bn: c.name_bn ?? '', business_type: c.business_type?.code ?? '', description: c.description ?? '', established_on: c.established_on ?? '',
            email: c.email ?? '', phone: c.phone ?? '', whatsapp: c.whatsapp ?? '', website: c.website ?? '', address: c.address ?? '' });
    }, [company.data]);

    // New company: pre-tick the chosen business type's template until the person edits the list by hand.
    const template = types.data?.data.find((x) => x.code === f.business_type)?.default_modules;
    useEffect(() => {
        if (!editing && !touchedModules) setModules(new Set(template ?? []));
    }, [template, editing, touchedModules]);

    const set = (k: keyof typeof blank) => (e: { target: { value: string } }) => {
        setF((s) => ({ ...s, [k]: e.target.value }));
        setErrors((er) => ({ ...er, [k]: '' }));
    };

    if (editing ? !can('organization.company.update') : !can('organization.company.create')) return <NoAccessPage />;
    if (editing && company.loading && !company.data) return <Skeleton className="h-64" />;
    if (editing && company.error) return <ErrorState onRetry={company.reload} />;

    const validate = (): Record<string, string> => {
        const er: Record<string, string> = {};
        if (!f.name.trim()) er.name = t('err.fieldRequired');
        if (!f.business_type) er.business_type = t('err.fieldRequired');
        if (f.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.email)) er.email = t('org.err.email');
        if (f.website && !/^https?:\/\/\S+$/i.test(f.website)) er.website = t('org.err.website');
        if (f.phone && !/^[0-9+()\-\s.]{5,40}$/.test(f.phone)) er.phone = t('org.err.phone');
        if (f.whatsapp && !/^[0-9+()\-\s.]{5,40}$/.test(f.whatsapp)) er.whatsapp = t('org.err.phone');
        if (!editing && f.threshold.trim() && parseMajorToMinor(f.threshold) === null) er.threshold = t('org.err.amount');
        if (!editing && !f.branch_name.trim() && (f.branch_code.trim() || f.branch_address.trim() || f.branch_name_bn.trim())) er.branch_name = t('err.fieldRequired');
        return er;
    };

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        if (submitting.current) return; // a second click or Enter press must not create a duplicate
        const er = validate();
        setErrors(er);
        if (Object.keys(er).length) {
            document.getElementById(`f-${Object.keys(er)[0]}`)?.focus();
            return;
        }
        submitting.current = true;
        setSaving(true);
        const text = (v: string) => (v.trim() === '' ? null : v.trim());
        try {
            const base = {
                name: f.name.trim(), name_bn: text(f.name_bn), business_type: f.business_type, description: text(f.description),
                email: text(f.email), phone: text(f.phone), whatsapp: text(f.whatsapp), website: text(f.website), address: text(f.address),
                established_on: text(f.established_on),
            };
            let target = id as string;
            if (editing) {
                await api('PATCH', `/companies/${id}`, base);
            } else {
                const body: Record<string, unknown> = { ...base, currency: f.currency, timezone: f.timezone, preferred_locale: text(f.preferred_locale) };
                if (f.threshold.trim()) body.expense_threshold_minor = parseMajorToMinor(f.threshold);
                if (f.branch_name.trim()) body.initial_branch = { name: f.branch_name.trim(), name_bn: text(f.branch_name_bn), code: text(f.branch_code), address: text(f.branch_address) };
                if (can('organization.company_module.manage') && registry.data) body.modules = { keys: [...modules].filter((k) => !registry.data!.data.find((m) => m.key === k)?.is_core) };
                target = (await api<{ data: { id: string } }>('POST', '/companies', body)).data.id;
            }
            if (logo) {
                const fd = new FormData();
                fd.append('logo', logo);
                try {
                    await api('POST', `/companies/${target}/logo`, fd);
                } catch (le) {
                    toast('error', le instanceof ApiError ? le.message : t('org.err.logo'));
                }
            }
            toast('success', t(editing ? 'org.company.saved' : 'org.company.created'));
            void refresh();
            navigate(`/companies/${target}`);
        } catch (err) {
            submitting.current = false;
            setSaving(false);
            if (err instanceof ApiError && err.status === 422) {
                const fe = firstErrors(err.fieldErrors);
                const mapped: Record<string, string> = {};
                for (const [k, v] of Object.entries(fe)) mapped[k.replace('initial_branch.', 'branch_').replace('expense_threshold_minor', 'threshold')] = v;
                setErrors(mapped);
                toast('error', t('org.err.fix'));
            } else {
                toast('error', err instanceof ApiError ? err.message : t('err.genericBody'));
            }
        }
    };

    const err = (k: string) => errors[k] || undefined;
    const activeTypes = (types.data?.data ?? []).filter((x) => x.status === 'active' || x.code === f.business_type);

    return (
        <form onSubmit={(e) => void submit(e)} noValidate>
            <PageHeader title={editing ? t('org.company.edit') : t('org.company.add')} description={t(editing ? 'org.company.editDesc' : 'org.company.addDesc')}
                actions={<Link to={editing ? `/companies/${id}` : '/companies'} className="inline-flex h-9 items-center rounded-lg border border-border px-3.5 text-sm font-medium hover:bg-surface-2">{t('common.cancel')}</Link>} />
            <div className="space-y-5">
                <Card title={t('org.form.basic')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={`${t('org.form.name')} *`} id="f-name" error={err('name')}>
                            <TextInput id="f-name" value={f.name} onChange={set('name')} invalid={!!err('name')} maxLength={150} autoComplete="off" />
                        </Field>
                        <Field label={t('org.form.nameBn')} id="f-name_bn" error={err('name_bn')} hint={t('org.form.optional')}>
                            <TextInput id="f-name_bn" value={f.name_bn} onChange={set('name_bn')} invalid={!!err('name_bn')} maxLength={150} lang="bn" />
                        </Field>
                        <Field label={`${t('org.col.type')} *`} id="f-business_type" error={err('business_type')}>
                            <SelectInput id="f-business_type" value={f.business_type} onChange={set('business_type')} invalid={!!err('business_type')}>
                                <option value="">{t('org.form.chooseType')}</option>
                                {activeTypes.map((x) => <option key={x.code} value={x.code}>{localName(x, locale)}</option>)}
                            </SelectInput>
                        </Field>
                        <Field label={t('org.form.established')} id="f-established_on" error={err('established_on')} hint={t('org.form.optional')}>
                            <TextInput id="f-established_on" type="date" value={f.established_on} onChange={set('established_on')} invalid={!!err('established_on')} max={new Date().toISOString().slice(0, 10)} />
                        </Field>
                        <div className="sm:col-span-2">
                            <Field label={t('org.form.description')} id="f-description" error={err('description')} hint={t('org.form.optional')}>
                                <TextArea id="f-description" value={f.description} onChange={set('description')} invalid={!!err('description')} maxLength={2000} />
                            </Field>
                        </div>
                        <div className="sm:col-span-2">
                            <Field label={t('org.form.logo')} id="f-logo" hint={t('org.form.logoHint')} error={err('logo')}>
                                <div className="flex items-center gap-3">
                                    {editing && company.data && !logo && <CompanyAvatar id={company.data.data.id} name={company.data.data.name} hasLogo={company.data.data.has_logo} version={company.data.data.logo_version} size={48} />}
                                    <input id="f-logo" type="file" accept="image/png,image/jpeg,image/webp" onChange={(e) => setLogo(e.target.files?.[0] ?? null)} className="text-sm" />
                                </div>
                            </Field>
                        </div>
                    </div>
                </Card>

                <Card title={t('org.form.contact')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={t('org.form.email')} id="f-email" error={err('email')}><TextInput id="f-email" type="email" value={f.email} onChange={set('email')} invalid={!!err('email')} /></Field>
                        <Field label={t('org.form.phone')} id="f-phone" error={err('phone')}><TextInput id="f-phone" type="tel" value={f.phone} onChange={set('phone')} invalid={!!err('phone')} /></Field>
                        <Field label={t('org.form.whatsapp')} id="f-whatsapp" error={err('whatsapp')}><TextInput id="f-whatsapp" type="tel" value={f.whatsapp} onChange={set('whatsapp')} invalid={!!err('whatsapp')} /></Field>
                        <Field label={t('org.form.website')} id="f-website" error={err('website')}><TextInput id="f-website" type="url" placeholder="https://" value={f.website} onChange={set('website')} invalid={!!err('website')} /></Field>
                        <div className="sm:col-span-2">
                            <Field label={t('org.form.address')} id="f-address" error={err('address')}><TextArea id="f-address" value={f.address} onChange={set('address')} invalid={!!err('address')} maxLength={500} /></Field>
                        </div>
                    </div>
                </Card>

                {!editing && (
                    <>
                        <Card title={t('org.form.config')} subtitle={t('org.form.configHint')}>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label={t('org.form.currency')} id="f-currency" error={err('currency')}>
                                    <SelectInput id="f-currency" value={f.currency} onChange={set('currency')}>{CURRENCIES.map((c) => <option key={c}>{c}</option>)}</SelectInput>
                                </Field>
                                <Field label={t('org.form.timezone')} id="f-timezone" error={err('timezone')}>
                                    <SelectInput id="f-timezone" value={f.timezone} onChange={set('timezone')}>{tz.map((z) => <option key={z}>{z}</option>)}</SelectInput>
                                </Field>
                                <Field label={t('org.form.language')} id="f-preferred_locale">
                                    <SelectInput id="f-preferred_locale" value={f.preferred_locale} onChange={set('preferred_locale')}>
                                        <option value="">{t('org.form.inheritGlobal')}</option>
                                        <option value="en">English</option>
                                        <option value="bn">বাংলা</option>
                                    </SelectInput>
                                </Field>
                                {can('organization.company_settings.manage') && (
                                    <Field label={t('org.form.threshold', { cur: f.currency })} id="f-threshold" error={err('threshold')} hint={t('org.form.thresholdHint')}>
                                        <TextInput id="f-threshold" inputMode="decimal" value={f.threshold} onChange={set('threshold')} invalid={!!err('threshold')} placeholder="3,000" />
                                    </Field>
                                )}
                            </div>
                        </Card>

                        <Card title={t('org.form.unit')} subtitle={t('org.form.unitHint')}>
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field label={t('org.form.unitName')} id="f-branch_name" error={err('branch_name')} hint={t('org.form.optional')}><TextInput id="f-branch_name" value={f.branch_name} onChange={set('branch_name')} invalid={!!err('branch_name')} maxLength={150} /></Field>
                                <Field label={t('org.form.unitCode')} id="f-branch_code" error={err('branch_code')} hint={t('org.form.codeHint')}><TextInput id="f-branch_code" value={f.branch_code} onChange={set('branch_code')} invalid={!!err('branch_code')} maxLength={40} /></Field>
                                <div className="sm:col-span-2"><Field label={t('org.form.address')} id="f-branch_address" error={err('branch_address')}><TextInput id="f-branch_address" value={f.branch_address} onChange={set('branch_address')} /></Field></div>
                            </div>
                        </Card>

                        {can('organization.company_module.manage') && (
                            <Card title={t('org.form.modules')} subtitle={t('org.form.modulesHint')}>
                                {registry.loading && !registry.data ? <Skeleton className="h-24" /> : registry.error ? <ErrorState onRetry={registry.reload} /> : (
                                    <div className="space-y-3">
                                        <Notice tone="info">{t('modules.plannedNote')}</Notice>
                                        <ModuleChecklist
                                            modules={registry.data?.data ?? []}
                                            selected={modules}
                                            onToggle={(k, on) => { setTouchedModules(true); setModules((s) => { const n = new Set(s); if (on) n.add(k); else n.delete(k); return n; }); }}
                                            idPrefix="new-mod"
                                        />
                                    </div>
                                )}
                            </Card>
                        )}
                    </>
                )}

                {editing && <Notice tone="info">{t('org.form.editSettingsNote')}</Notice>}
            </div>
            <div className="sticky bottom-0 -mx-4 mt-5 flex justify-end gap-2 border-t border-border bg-bg px-4 py-3 sm:-mx-6 sm:px-6">
                <Button type="submit" loading={saving}>{saving ? t('org.saving') : <><Icon name="check" size={16} />{t(editing ? 'common.save' : 'org.company.create')}</>}</Button>
            </div>
        </form>
    );
}
