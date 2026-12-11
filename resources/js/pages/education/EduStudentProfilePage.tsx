import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, Field, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Dialog, Taka, today } from '../accounts/shared';
import type { MessageKey } from '@/i18n';
import { apiFail, nm } from './kit';
import { StudentExams } from './StudentExams';
import { StudentCertificates } from './StudentCertificates';
import { PhotoPicker, photoUrl, type StudentDetail } from './studentKit';

type Opts = { data: { accounts: { id: string; name: string; name_bn: string | null; branch_id: string | null }[]; batches: { start_date?: string | null; branch_name?: string; id: string; name: string; name_bn: string | null; course_id: string; branch_id: string }[] } };
const METHODS = ['cash', 'bank', 'bkash', 'nagad', 'rocket', 'other'];

function Row({ k, v }: { k: string; v: React.ReactNode }) {
    return <div className="flex gap-3 border-b border-border py-1.5 text-sm last:border-0"><dt className="w-40 shrink-0 text-muted">{k}</dt><dd className="min-w-0 flex-1 break-words font-medium">{v || '—'}</dd></div>;
}

export default function EduStudentProfilePage() {
    const { id = '' } = useParams();
    const { t, locale, toast } = useApp();
    const st = useFetch<{ data: StudentDetail }>(id ? `/education/students/${id}` : null, [id]);
    const s = st.data?.data;
    const [pay, setPay] = useState<{ amount: string; paid_on: string; account_id: string; payment_method: string; note: string } | null>(null);
    const [edit, setEdit] = useState<Record<string, string> | null>(null);
    const [photo, setPhoto] = useState<File | null>(null);
    const [err, setErr] = useState(''); const [busy, setBusy] = useState(false);
    const [pickBatch, setPickBatch] = useState('');
    const opts = useFetch<Opts>(s ? `/education/students/options?company=${s.company}` : null, [s?.id]);

    if (st.error && !st.data) return <ErrorState onRetry={st.reload} title={t('edu.loadError')} />;
    if (!s) return <Skeleton className="h-64 w-full" />;
    const L = (k: string) => t(k as MessageKey);
    const due = parseFloat(s.due) > 0;
    const accounts = (opts.data?.data.accounts ?? []).filter((a) => !a.branch_id || a.branch_id === s.branch?.id);
    const batches = (opts.data?.data.batches ?? []).filter((b) => b.course_id === s.course?.id && b.branch_id === s.branch?.id);

    const otherBatches = (opts.data?.data.batches ?? []).filter((b) => b.course_id === s.course?.id && b.branch_id !== s.branch?.id);
    const setStatus = async (to: 'completed' | 'active') => {
        if (!window.confirm(t(to === 'completed' ? 'stu.confirmComplete' : 'stu.confirmReopen'))) return;
        setBusy(true); setErr('');
        try { const f = new FormData(); f.append('status', to); await api('POST', `/education/students/${s.id}`, f); toast('success', t('stu.saved')); st.reload(); } catch (x) { setErr(apiFail(x, t('edu.failed'))); toast('error', apiFail(x, t('edu.failed'))); } finally { setBusy(false); }
    };
    const giveBatch = async () => {
        if (!pickBatch) return; setBusy(true); setErr('');
        try { const f = new FormData(); f.append('batch', pickBatch); await api('POST', `/education/students/${s.id}`, f); toast('success', t('stu.saved')); setPickBatch(''); st.reload(); } catch (x) { setErr(apiFail(x, t('edu.failed'))); } finally { setBusy(false); }
    };
    const savePay = async () => {
        if (!pay) return; setBusy(true); setErr('');
        try { await api('POST', `/education/students/${s.id}/payments`, pay); toast('success', t('stu.paymentSaved')); setPay(null); st.reload(); } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const saveEdit = async () => {
        if (!edit) return; setBusy(true); setErr('');
        try {
            const f = new FormData(); Object.entries(edit).forEach(([k, x]) => f.append(k, x)); if (photo) f.append('photo', photo);
            await api('POST', `/education/students/${s.id}`, f); toast('success', t('stu.saved')); setEdit(null); setPhoto(null); st.reload();
        } catch (e) { setErr(apiFail(e, t('edu.failed'))); } finally { setBusy(false); }
    };
    const openEdit = () => { setErr(''); setPhoto(null); setEdit({ name: s.name, father_name: s.father_name ?? '', mother_name: s.mother_name ?? '', address: s.address ?? '', date_of_birth: s.date_of_birth ?? '', gender: s.gender ?? '', religion: s.religion ?? '',
        guardian_mobile: s.guardian_mobile ?? '', email: s.email ?? '', education: s.education ?? '', st_batch: s.st_batch ?? '', batch: s.batch?.id ?? '', next_payment_date: s.next_payment_date ?? '', status: s.status }); };
    const e = (k: string, x: string) => setEdit((p) => (p ? { ...p, [k]: x } : p));

    return (
        <div className="mx-auto max-w-4xl space-y-4" data-testid="student-profile">
            <div className="flex flex-wrap items-center justify-between gap-2 print:hidden">
                <Link to="/education/students" className="text-sm text-link hover:underline">← {t('stu.back')}</Link>
                <div className="flex gap-2"><Button variant="secondary" onClick={() => window.print()}>{t('stu.print')}</Button><Button variant="secondary" onClick={openEdit} data-testid="stu-edit">{t('stu.edit')}</Button>{s.status === 'active' && <Button variant="secondary" loading={busy} onClick={() => setStatus('completed')} data-testid="stu-complete">{t('stu.a.complete')}</Button>}{s.status === 'completed' && <Button variant="secondary" loading={busy} onClick={() => setStatus('active')} data-testid="stu-reopen">{t('stu.a.reopen')}</Button>}{due && <Button onClick={() => { setErr(''); setPay({ amount: '', paid_on: today(), account_id: '', payment_method: 'cash', note: '' }); }} data-testid="stu-collect">{t('stu.collect')}</Button>}</div>
            </div>

            {!s.batch && s.status === 'active' && (
                <Card className="border-l-4 !border-l-amber-500 bg-amber-500/5 print:hidden" data-testid="stu-nobatch-banner">
                    <p className="mb-2 text-sm font-medium">{t('stu.noBatchNote')}</p>
                    <div className="flex flex-wrap items-center gap-2">
                        <SelectInput value={pickBatch} onChange={(x) => setPickBatch(x.target.value)} className="max-w-xs" data-testid="stu-give-batch-select"><option value="">{batches.length ? t('adm.noBatch') : t('adm.noBatchForCourse')}</option>{batches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}{b.start_date ? ` · ${b.start_date}` : ''}</option>)}{otherBatches.length > 0 && <optgroup label={t('adm.otherBranchBatches')}>{otherBatches.map((b) => <option key={b.id} value={b.id} disabled>{nm(b, locale)} — {b.branch_name}</option>)}</optgroup>}</SelectInput>
                        <Button onClick={giveBatch} disabled={!pickBatch} loading={busy} data-testid="stu-give-batch">{t('stu.a.giveBatch')}</Button>
                    </div>
                    {err && <p role="alert" className="mt-2 text-sm text-danger-fg">{err}</p>}
                </Card>
            )}

            <Card className="overflow-hidden !p-0">
                <div className="flex flex-wrap items-center gap-5 bg-primary/10 p-5">
                    {s.has_photo ? <img src={photoUrl(s.id)} alt="" className="h-28 w-28 rounded-xl border-2 border-surface object-cover shadow" data-testid="stu-photo" /> : <div className="flex h-28 w-28 items-center justify-center rounded-xl border border-border bg-surface text-xs text-muted">{t('stu.noPhoto')}</div>}
                    <div className="min-w-0 flex-1">
                        <h1 className="text-xl font-semibold" data-testid="stu-name">{nm(s, locale)}</h1>
                        <p className="text-sm text-muted">{s.course ? nm(s.course, locale) : ''}{s.batch ? ` · ${nm(s.batch, locale)}` : ''}</p>
                        <p className="mt-1 flex flex-wrap items-center gap-2 text-sm"><span className="rounded bg-surface px-2 py-0.5 font-mono text-xs" data-testid="stu-code">{s.student_code}</span>
                            <StatusBadge tone={s.status === 'active' ? 'success' : s.status === 'completed' ? 'info' : 'neutral'}>{L(`stu.status.${s.status}`)}</StatusBadge></p>
                        <p className="mt-1 text-sm">{s.mobile}{s.email ? ` · ${s.email}` : ''}</p>
                    </div>
                </div>
                <div className="grid grid-cols-3 divide-x divide-border border-t border-border text-center">
                    {[['stu.col.fee', s.fee, ''], ['stu.col.paid', s.paid, 'text-success-fg'], ['stu.col.due', s.due, due ? 'text-warning-fg' : '']].map(([k, v, c]) => (
                        <div key={k} className="p-3"><p className="text-xs text-muted">{L(k)}</p><p className={`text-lg font-semibold ${c}`} data-testid={`stu-${k.split('.')[2]}`}><Taka v={v} /></p></div>))}
                </div>
            </Card>

            <div className="grid gap-4 md:grid-cols-2">
                <Card title={t('stu.personal')}><dl>
                    <Row k={t('stu.fatherL')} v={s.father_name} /><Row k={t('stu.motherL')} v={s.mother_name} /><Row k={t('adm.dob')} v={s.date_of_birth} /><Row k={t('adm.gender')} v={s.gender ? L(`adm.${s.gender === 'other' ? 'otherG' : s.gender}`) : ''} />
                    <Row k={t('adm.religion')} v={s.religion} /><Row k={t('adm.guardian')} v={s.guardian_mobile} /><Row k={t('adm.education')} v={s.education} /><Row k={t('adm.address')} v={s.address} />
                </dl></Card>
                <Card title={t('stu.admission')}><dl>
                    <Row k={t('adm.date')} v={s.admission_date} /><Row k={t('adm.course')} v={s.course ? nm(s.course, locale) : ''} /><Row k={t('adm.batch')} v={s.batch ? nm(s.batch, locale) : ''} /><Row k={t('adm.stBatch')} v={s.st_batch} />
                    <Row k={t('adm.branch')} v={s.branch ? nm(s.branch, locale) : ''} /><Row k={t('adm.source')} v={s.source ? nm(s.source, locale) : ''} />
                    <Row k={t('stu.invoice')} v={s.invoice?.number} /><Row k={t('stu.dueNote')} v={s.next_payment_date} />
                </dl></Card>
            </div>

            <Card title={t('stu.history')}>
                {s.payments.length === 0 ? <p className="text-sm text-muted">{t('stu.noPay')}</p> : (
                    <table className="w-full text-sm" data-testid="stu-payments"><tbody>{s.payments.map((p) => (
                        <tr key={p.id} className="border-b border-border last:border-0"><td className="py-1.5">{p.paid_on}</td><td>{p.method ? L(`fin.method.${p.method}`) : ''}</td><td className="text-muted">{p.note}</td><td className="text-right"><Taka v={p.amount} /></td></tr>))}</tbody></table>)}
            </Card>

            <Dialog open={!!pay} title={t('stu.collect')} onClose={() => setPay(null)}>
                {pay && (<form className="space-y-3" onSubmit={(ev) => { ev.preventDefault(); void savePay(); }}>
                    <Field label={`${t('stu.amount')} (${t('stu.col.due')}: ${s.due})`} id="p-a"><TextInput id="p-a" required inputMode="decimal" value={pay.amount} onChange={(x) => setPay({ ...pay, amount: x.target.value.replace(/[^\d.]/g, '') })} data-testid="pay-amount" /></Field>
                    <Field label={t('stu.paidOn')} id="p-d"><TextInput id="p-d" type="date" max={today()} value={pay.paid_on} onChange={(x) => setPay({ ...pay, paid_on: x.target.value })} /></Field>
                    <Field label={t('adm.account')} id="p-ac"><SelectInput id="p-ac" required value={pay.account_id} onChange={(x) => setPay({ ...pay, account_id: x.target.value })} data-testid="pay-account"><option value="">{t('adm.pickAccount')}</option>{accounts.map((a) => <option key={a.id} value={a.id}>{nm(a, locale)}</option>)}</SelectInput></Field>
                    <Field label={t('adm.method')} id="p-m"><SelectInput id="p-m" value={pay.payment_method} onChange={(x) => setPay({ ...pay, payment_method: x.target.value })}>{METHODS.map((m) => <option key={m} value={m}>{L(`fin.method.${m}`)}</option>)}</SelectInput></Field>
                    <Field label={t('stu.note')} id="p-n"><TextInput id="p-n" value={pay.note} onChange={(x) => setPay({ ...pay, note: x.target.value })} /></Field>
                    {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                    <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setPay(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="pay-save">{t('common.save')}</Button></div>
                </form>)}
            </Dialog>

            <Dialog open={!!edit} title={t('stu.edit')} onClose={() => setEdit(null)}>
                {edit && (<form className="space-y-3" onSubmit={(ev) => { ev.preventDefault(); void saveEdit(); }}>
                    <PhotoPicker file={photo} onChange={setPhoto} existing={s.has_photo ? photoUrl(s.id) : undefined} />
                    {([['name', 'adm.name'], ['father_name', 'adm.father'], ['mother_name', 'adm.mother'], ['guardian_mobile', 'adm.guardian'], ['email', 'stu.emailL'], ['education', 'adm.education'], ['st_batch', 'adm.stBatch']] as const).map(([k, l]) => (
                        <Field key={k} label={L(l)} id={`e-${k}`}><TextInput id={`e-${k}`} value={edit[k]} onChange={(x) => e(k, x.target.value)} /></Field>))}
                    <Field label={t('adm.dob')} id="e-dob"><TextInput id="e-dob" type="date" max={today()} value={edit.date_of_birth} onChange={(x) => e('date_of_birth', x.target.value)} /></Field>
                    <Field label={t('adm.address')} id="e-ad"><TextArea id="e-ad" rows={2} value={edit.address} onChange={(x) => e('address', x.target.value)} /></Field>
                    <Field label={t('adm.batch')} id="e-b"><SelectInput id="e-b" value={edit.batch} onChange={(x) => e('batch', x.target.value)}><option value="">{t('adm.noBatch')}</option>{batches.map((b) => <option key={b.id} value={b.id}>{nm(b, locale)}</option>)}{otherBatches.length > 0 && <optgroup label={t('adm.otherBranchBatches')}>{otherBatches.map((b) => <option key={b.id} value={b.id} disabled>{nm(b, locale)} — {b.branch_name}</option>)}</optgroup>}</SelectInput></Field>
                    <Field label={t('adm.next')} id="e-n"><TextInput id="e-n" type="date" value={edit.next_payment_date} onChange={(x) => e('next_payment_date', x.target.value)} /></Field>
                    <Field label={t('stu.statusL')} id="e-s"><SelectInput id="e-s" value={edit.status} onChange={(x) => e('status', x.target.value)}>{['active', 'completed', 'dropped'].map((x) => <option key={x} value={x}>{L(`stu.status.${x}`)}</option>)}</SelectInput></Field>
                    {err && <p role="alert" className="text-sm text-danger-fg">{err}</p>}
                    <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => setEdit(null)}>{t('common.cancel')}</Button><Button type="submit" loading={busy} data-testid="edit-save">{t('common.save')}</Button></div>
                </form>)}
            </Dialog>
            <StudentExams id={s.id} />
            <StudentCertificates id={s.id} code={s.student_code ?? ''} />
        </div>
    );
}
