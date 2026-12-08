import { api, ApiError } from '@/lib/api';
import { localName, minorToMajorString, parseMajorToMinor } from '@/lib/format';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';
import { useEffect, useRef, useState } from 'react';
import { firstErrors, FormDialog } from './org';
import { Button, Field, SelectInput, TextArea, TextInput } from './ui';

export type BranchRow = {
    id: string; code: string; name: string; name_bn: string | null; branch_type: string; is_primary_unit: boolean; status: 'active' | 'inactive' | 'archived';
    address: string | null; phone: string | null; email: string | null; opened_on: string | null;
    company: { id: string; code: string; name: string; name_bn: string | null; status: string } | null;
    threshold?: { override_amount_minor: number | null; amount_minor: number | null; source: string; currency: string };
};

export const BRANCH_TYPES = ['head_office', 'branch_office', 'training_center', 'operational_unit', 'other'] as const;

const blank = { company_id: '', name: '', name_bn: '', code: '', branch_type: 'branch_office', address: '', phone: '', email: '', opened_on: '', is_primary_unit: false, threshold: '' };

/** Create (no `branch`) or edit one branch. Company and code are fixed once created. */
export function BranchFormDialog({ open, branch, companyId, onClose, onSaved }: {
    open: boolean; branch?: BranchRow | null; companyId?: string | null; onClose: () => void; onSaved: () => void;
}) {
    const { t, me, can, locale, toast, refresh } = useApp();
    const [f, setF] = useState(blank);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const lock = useRef(false);
    const [loaded, setLoaded] = useState(true);
    const editing = !!branch;
    const companies = (me?.companies ?? []).filter((c) => c.status === 'active');

    useEffect(() => {
        if (!open) return;
        lock.current = false;
        setSaving(false);
        setErrors({});
        if (branch) {
            // The list row has no threshold; load the full record so saving can never wipe an override by accident.
            setLoaded(false);
            let live = true;
            api<{ data: BranchRow }>('GET', `/branches/${branch.id}`).then(({ data: b }) => {
                if (!live) return;
                setF({ ...blank, company_id: b.company?.id ?? '', name: b.name, name_bn: b.name_bn ?? '', code: b.code, branch_type: b.branch_type,
                    address: b.address ?? '', phone: b.phone ?? '', email: b.email ?? '', opened_on: b.opened_on ?? '', is_primary_unit: b.is_primary_unit,
                    threshold: minorToMajorString(b.threshold?.override_amount_minor) });
                setLoaded(true);
            }).catch(() => { if (live) { toast('error', t('err.genericBody')); onClose(); } });
            return () => { live = false; };
        } else {
            setLoaded(true);
            setF({ ...blank, company_id: companyId ?? me?.context.company_id ?? companies[0]?.id ?? '' });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, branch?.id]);

    const set = (k: keyof typeof blank) => (e: { target: { value: string } }) => { setF((s) => ({ ...s, [k]: e.target.value })); setErrors((x) => ({ ...x, [k]: '' })); };
    const err = (k: string) => errors[k] || undefined;
    const canThreshold = can('organization.company_settings.manage');

    const submit = async () => {
        if (lock.current) return;
        const er: Record<string, string> = {};
        if (!editing && !f.company_id) er.company_id = t('err.fieldRequired');
        if (!f.name.trim()) er.name = t('err.fieldRequired');
        if (f.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.email)) er.email = t('org.err.email');
        if (f.phone && !/^[0-9+()\-\s.]{5,40}$/.test(f.phone)) er.phone = t('org.err.phone');
        if (f.code && !/^[A-Za-z0-9][A-Za-z0-9_-]{1,39}$/.test(f.code)) er.code = t('org.err.code');
        if (f.threshold.trim() && parseMajorToMinor(f.threshold) === null) er.threshold = t('org.err.amount');
        setErrors(er);
        if (Object.keys(er).length) return;

        lock.current = true;
        setSaving(true);
        const text = (v: string) => (v.trim() === '' ? null : v.trim());
        const body: Record<string, unknown> = {
            name: f.name.trim(), name_bn: text(f.name_bn), branch_type: f.branch_type, address: text(f.address), phone: text(f.phone),
            email: text(f.email), opened_on: text(f.opened_on), is_primary_unit: f.is_primary_unit,
        };
        if (canThreshold) body.expense_threshold_minor = f.threshold.trim() ? parseMajorToMinor(f.threshold) : null;
        try {
            if (editing) {
                await api('PATCH', `/branches/${branch!.id}`, body);
            } else {
                await api('POST', '/branches', { ...body, company_id: f.company_id, code: text(f.code) });
            }
            toast('success', t(editing ? 'org.branch.saved' : 'org.branch.created'));
            void refresh();
            onSaved();
        } catch (e) {
            lock.current = false;
            setSaving(false);
            if (e instanceof ApiError && e.status === 422) {
                const fe = firstErrors(e.fieldErrors);
                setErrors({ ...fe, threshold: fe.expense_threshold_minor ?? '' });
                if (!Object.keys(fe).length) toast('error', e.message);
            } else {
                toast('error', e instanceof ApiError ? e.message : t('err.genericBody'));
            }
        }
    };

    return (
        <FormDialog open={open} onClose={onClose} title={t(editing ? 'org.branch.edit' : 'org.branch.add')} wide
            footer={<><Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button><Button loading={saving} disabled={!loaded} onClick={() => void submit()}>{saving ? t('org.saving') : t('common.save')}</Button></>}>
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label={`${t('org.col.company')} *`} id="b-company_id" error={err('company_id')}>
                    <SelectInput id="b-company_id" value={f.company_id} onChange={set('company_id')} disabled={editing || !!companyId} invalid={!!err('company_id')}>
                        <option value="">{t('org.branch.chooseCompany')}</option>
                        {(editing && branch?.company ? [branch.company] : companies).map((c) => <option key={c.id} value={c.id}>{localName(c, locale)}</option>)}
                    </SelectInput>
                </Field>
                <Field label={t('org.col.type')} id="b-branch_type">
                    <SelectInput id="b-branch_type" value={f.branch_type} onChange={set('branch_type')}>
                        {BRANCH_TYPES.map((b) => <option key={b} value={b}>{t(`branchType.${b}` as MessageKey)}</option>)}
                    </SelectInput>
                </Field>
                <Field label={`${t('org.form.name')} *`} id="b-name" error={err('name')}><TextInput id="b-name" value={f.name} onChange={set('name')} invalid={!!err('name')} maxLength={150} /></Field>
                <Field label={t('org.form.nameBn')} id="b-name_bn" hint={t('org.form.optional')}><TextInput id="b-name_bn" value={f.name_bn} onChange={set('name_bn')} lang="bn" maxLength={150} /></Field>
                <Field label={t('org.col.code')} id="b-code" error={err('code')} hint={editing ? t('org.branch.codeFixed') : t('org.form.codeHint')}>
                    <TextInput id="b-code" value={f.code} onChange={set('code')} disabled={editing} invalid={!!err('code')} maxLength={40} />
                </Field>
                <Field label={t('org.branch.opened')} id="b-opened_on" hint={t('org.form.optional')}><TextInput id="b-opened_on" type="date" value={f.opened_on} onChange={set('opened_on')} /></Field>
                <Field label={t('org.form.phone')} id="b-phone" error={err('phone')}><TextInput id="b-phone" type="tel" value={f.phone} onChange={set('phone')} invalid={!!err('phone')} /></Field>
                <Field label={t('org.form.email')} id="b-email" error={err('email')}><TextInput id="b-email" type="email" value={f.email} onChange={set('email')} invalid={!!err('email')} /></Field>
                <div className="sm:col-span-2"><Field label={t('org.form.address')} id="b-address" error={err('address')}><TextArea id="b-address" value={f.address} onChange={set('address')} maxLength={500} /></Field></div>
                {canThreshold && (
                    <Field label={t('org.branch.threshold')} id="b-threshold" error={err('threshold')} hint={t('org.branch.thresholdHint')}>
                        <TextInput id="b-threshold" inputMode="decimal" value={f.threshold} onChange={set('threshold')} invalid={!!err('threshold')} placeholder={t('org.inherit')} />
                    </Field>
                )}
                <div className="flex items-center gap-2 sm:col-span-2">
                    <input id="b-primary" type="checkbox" className="h-4 w-4" checked={f.is_primary_unit} onChange={(e) => setF((s) => ({ ...s, is_primary_unit: e.target.checked }))} />
                    <label htmlFor="b-primary" className="text-sm">{t('org.branch.primary')}</label>
                </div>
            </div>
        </FormDialog>
    );
}
