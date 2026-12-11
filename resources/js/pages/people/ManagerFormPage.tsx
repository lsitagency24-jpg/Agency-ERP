import { PasswordRevealDialog, type RoleRow } from '@/components/people';
import { ErrorState, Notice } from '@/components/States';
import { firstErrors } from '@/components/org';
import { Button, Card, Field, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { ApiError } from '@/lib/api';
import { localName } from '@/lib/format';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { fetchCreate } from './UserFormPage';

type Kind = 'company_manager' | 'branch_manager';

/** The simple way to add a manager: choose the type, the company (and branch), the name and phone. Role, access level and employee record are filled in automatically. */
export default function ManagerFormPage() {
    const { t, locale, me, toast } = useApp();
    const navigate = useNavigate();
    const roles = useFetch<{ data: RoleRow[] }>('/roles');
    const key = useRef(crypto.randomUUID());
    const lock = useRef(false);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [secret, setSecret] = useState<{ password: string; username: string; id: string } | null>(null);
    const companies = (me?.companies ?? []).filter((c) => c.status !== 'archived');
    const [f, setF] = useState({ kind: 'branch_manager' as Kind, company_id: companies.length === 1 ? companies[0].id : '', branch_id: '', name: '', name_bn: '', phone: '', email: '', username: '' });
    const set = (k: keyof typeof f, v: string) => { setF((s) => ({ ...s, [k]: v })); setErrors((x) => { const { [k]: _gone, ...rest } = x; return rest; }); };
    const company = companies.find((c) => c.id === f.company_id);
    const branches = (company?.branches ?? []).filter((b) => b.status !== 'archived');
    const role = roles.data?.data.find((r) => r.key === f.kind && r.status === 'active');
    const err = (k: string) => errors[k] || undefined;

    const submit = async () => {
        if (lock.current) return;
        const next: Record<string, string> = {};
        if (!f.name.trim()) next.name = t('err.fieldRequired');
        if (!f.company_id) next.company_id = t('err.fieldRequired');
        if (f.kind === 'branch_manager' && !f.branch_id) next.branch_id = t('err.fieldRequired');
        if (!f.phone.trim() && !f.email.trim() && !f.username.trim()) next.phone = t('mgr.new.loginNeeded');
        if (f.email && !/^\S+@\S+\.\S+$/.test(f.email)) next.email = t('err.emailInvalid');
        if (!role) next.kind = t('mgr.new.noRole');
        setErrors(next);
        if (Object.keys(next).length || !role) return;
        lock.current = true; setBusy(true);
        const opt = (v: string) => (v.trim() === '' ? null : v.trim());
        const branch = f.kind === 'branch_manager';
        try {
            const res = await fetchCreate({
                name: f.name.trim(), name_bn: opt(f.name_bn), phone: opt(f.phone), email: opt(f.email), username: opt(f.username),
                role_id: Number(role.id), scope: branch ? 'branch' : 'company', company_id: f.company_id, branch_id: branch ? f.branch_id : null,
                employee: { employment_type: 'full_time', branch_ids: branch ? [f.branch_id] : [] },
            }, key.current);
            toast('success', t('mgr.new.created'));
            setSecret({ password: res.initial_password, username: res.data.username, id: res.data.id });
        } catch (e) {
            lock.current = false; key.current = crypto.randomUUID(); setBusy(false);
            if (e instanceof ApiError && e.status === 422 && Object.keys(e.fieldErrors).length) setErrors(firstErrors(e.fieldErrors));
            else if (e instanceof ApiError && ['duplicate_username', 'duplicate_phone', 'duplicate_email'].includes(e.code)) setErrors({ [e.code === 'duplicate_username' ? 'username' : e.code === 'duplicate_phone' ? 'phone' : 'email']: e.message });
            else toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
        }
    };

    if (roles.error) return <ErrorState onRetry={roles.reload} />;
    const card = (k: Kind, title: string, body: string) => (
        <label className={`flex cursor-pointer flex-col gap-1 rounded-lg border p-3 ${f.kind === k ? 'border-primary bg-primary/5' : 'border-border'}`} data-testid={`mgr-kind-${k}`}>
            <span className="flex items-center gap-2 font-medium"><input type="radio" name="mgr-kind" checked={f.kind === k} onChange={() => setF((s) => ({ ...s, kind: k, branch_id: '' }))} />{title}</span>
            <span className="text-xs text-muted">{body}</span>
        </label>
    );
    return (
        <>
            <PageHeader title={t('mgr.new.title')} description={t('mgr.new.desc')} />
            <div className="max-w-3xl space-y-5">
                <Card title={t('mgr.new.step1')}>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {card('company_manager', t('mgr.new.company'), t('mgr.new.companyHint'))}
                        {card('branch_manager', t('mgr.new.branch'), t('mgr.new.branchHint'))}
                    </div>
                    {err('kind') && <p className="mt-2 text-sm text-danger" role="alert">{err('kind')}</p>}
                    <div className="mt-4 grid gap-4 sm:grid-cols-2">
                        <Field label={`${t('user.company')} *`} id="m-company" error={err('company_id')}>
                            <SelectInput id="m-company" value={f.company_id} onChange={(e) => setF((s) => ({ ...s, company_id: e.target.value, branch_id: '' }))} invalid={!!err('company_id')} data-testid="mgr-company">
                                <option value="">{t('user.chooseCompany')}</option>
                                {companies.map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}
                            </SelectInput>
                        </Field>
                        {f.kind === 'branch_manager' && (
                            <Field label={`${t('user.branch')} *`} id="m-branch" error={err('branch_id')}>
                                <SelectInput id="m-branch" value={f.branch_id} onChange={(e) => set('branch_id', e.target.value)} invalid={!!err('branch_id')} disabled={!company} data-testid="mgr-branch">
                                    <option value="">{t('user.chooseBranch')}</option>
                                    {branches.map((b) => <option key={b.id} value={b.id}>{localName(b, locale)}</option>)}
                                </SelectInput>
                            </Field>
                        )}
                    </div>
                </Card>
                <Card title={t('mgr.new.step2')}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={`${t('org.form.name')} *`} id="m-name" error={err('name')}><TextInput id="m-name" value={f.name} onChange={(e) => set('name', e.target.value)} invalid={!!err('name')} maxLength={120} data-testid="mgr-name" /></Field>
                        <Field label={t('org.form.nameBn')} id="m-name-bn" hint={t('org.form.optional')}><TextInput id="m-name-bn" lang="bn" value={f.name_bn} onChange={(e) => set('name_bn', e.target.value)} maxLength={120} /></Field>
                        <Field label={t('user.phone')} id="m-phone" error={err('phone')} hint={t('user.phoneHint')}><TextInput id="m-phone" inputMode="tel" value={f.phone} onChange={(e) => set('phone', e.target.value)} invalid={!!err('phone')} data-testid="mgr-phone" /></Field>
                        <Field label={t('user.email')} id="m-email" error={err('email')} hint={t('org.form.optional')}><TextInput id="m-email" type="email" value={f.email} onChange={(e) => set('email', e.target.value)} invalid={!!err('email')} /></Field>
                    </div>
                    <div className="mt-3"><Notice tone="info">{t('user.form.passwordNote')}</Notice></div>
                </Card>
                <div className="flex gap-2">
                    <Button loading={busy} disabled={!roles.data} onClick={() => void submit()} data-testid="mgr-create">{t('mgr.new.create')}</Button>
                    <Button variant="secondary" disabled={busy} onClick={() => navigate('/managers')}>{t('common.cancel')}</Button>
                </div>
            </div>
            <PasswordRevealDialog password={secret?.password ?? null} username={secret?.username} onClose={() => { const id = secret?.id; setSecret(null); navigate(id ? `/managers/${id}` : '/managers'); }} />
        </>
    );
}
