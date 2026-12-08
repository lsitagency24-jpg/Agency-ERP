import { Icon } from '@/components/Icons';
import { ErrorState, Notice, Skeleton } from '@/components/States';
import { Button, Card, DateInput, Field, PageHeader, SelectInput, TextArea, TextInput } from '@/components/ui';
import { api, ApiError } from '@/lib/api';
import { localName } from '@/lib/format';
import { minorToString, toMinor, todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useRef, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { BookSelect, errMsg, Money, NoBooks, useBook } from './shared';

type Acc = { uuid: string; code: string; name: string; name_bn: string | null; allow_posting: boolean; is_active: boolean };
type Line = { account: string; debit: string; credit: string; description: string };
const emptyLine = (): Line => ({ account: '', debit: '', credit: '', description: '' });

export default function JournalFormPage() {
    const { id } = useParams();
    const { t, locale, toast } = useApp();
    const nav = useNavigate();
    const { book, books, setBook, loading: bl, error: be, reload: br } = useBook();
    const existing = useFetch<{ data: { uuid: string; status: string; entry_date: string; reference: string | null; description: string | null; book: { uuid: string }; lines: { account: { uuid: string }; debit: string; credit: string; description: string | null }[] } }>(id ? `/accounting/journals/${id}` : null, [id]);
    const accounts = useFetch<{ data: Acc[] }>(book ? `/accounting/accounts?book=${book.uuid}` : null, [book?.uuid]);
    const [date, setDate] = useState(todayDhaka());
    const [reference, setReference] = useState('');
    const [description, setDescription] = useState('');
    const [lines, setLines] = useState<Line[]>([emptyLine(), emptyLine()]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const lock = useRef(false);

    useEffect(() => {
        const e = existing.data?.data;
        if (!e) return;
        setBook(e.book.uuid);
        setDate(e.entry_date);
        setReference(e.reference ?? '');
        setDescription(e.description ?? '');
        setLines(e.lines.map((l) => ({ account: l.account.uuid, debit: l.debit === '0.00' ? '' : l.debit, credit: l.credit === '0.00' ? '' : l.credit, description: l.description ?? '' })));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [existing.data]);

    const postable = (accounts.data?.data ?? []).filter((a) => a.allow_posting && a.is_active);
    // Live difference is only a convenience; the server re-validates everything.
    const parsed = lines.map((l) => ({ d: toMinor(l.debit), c: toMinor(l.credit) }));
    const invalid = parsed.some((p) => p.d === null || p.c === null);
    const sumD = parsed.reduce((n, p) => n + (p.d ?? 0n), 0n);
    const sumC = parsed.reduce((n, p) => n + (p.c ?? 0n), 0n);
    const diff = sumD - sumC;
    const bothSides = lines.some((_l, i) => (parsed[i].d ?? 0n) > 0n && (parsed[i].c ?? 0n) > 0n);
    const set = (i: number, patch: Partial<Line>) => setLines((ls) => ls.map((l, k) => (k === i ? { ...l, ...patch } : l)));

    const save = async () => {
        if (lock.current || !book) return;
        const e: Record<string, string> = {};
        if (!date) e.entry_date = t('err.fieldRequired');
        if (invalid) e.lines = t('acc.form.badAmount');
        else if (bothSides) e.lines = t('acc.form.bothSides');
        if (Object.keys(e).length) { setErrors(e); return; }
        lock.current = true;
        setSaving(true);
        setErrors({});
        const body = { entry_date: date, reference: reference.trim() || null, description: description.trim() || null,
            lines: lines.filter((l) => l.account || l.debit || l.credit).map((l) => ({ account: l.account, debit: l.debit.trim() || null, credit: l.credit.trim() || null, description: l.description.trim() || null })) };
        try {
            const r = id ? await api<{ data: { uuid: string } }>('PUT', `/accounting/journals/${id}`, body) : await api<{ data: { uuid: string } }>('POST', '/accounting/journals', { ...body, book: book.uuid });
            toast('success', t('acc.form.saved'));
            nav(`/accounting/journals/${r.data.uuid}`);
        } catch (er) {
            lock.current = false;
            setSaving(false);
            if (er instanceof ApiError && er.status === 422 && Object.keys(er.fieldErrors).length) {
                const m: Record<string, string> = {};
                for (const [k, v] of Object.entries(er.fieldErrors)) m[k.startsWith('lines') ? 'lines' : k] = v[0];
                setErrors(m);
            } else toast('error', errMsg(er, t('acc.err.generic')));
        }
    };

    if (id && existing.error) return <ErrorState onRetry={existing.reload} />;
    if (be) return <ErrorState onRetry={br} />;
    if (!bl && books.length === 0) return <NoBooks />;
    const notDraft = existing.data && existing.data.data.status !== 'draft';

    return (
        <>
            <PageHeader title={id ? t('acc.form.editTitle') : t('acc.form.newTitle')} />
            {id && existing.loading ? <Skeleton className="h-64" /> : notDraft ? <Notice tone="warning">{t('acc.open.readonly')}</Notice> : (
                <div className="space-y-4">
                    <Card>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Field label={t('acc.book')} id="jf-book"><BookSelect books={books} value={book?.uuid ?? ''} onChange={(u) => { if (!id) { setBook(u); setLines([emptyLine(), emptyLine()]); } }} /></Field>
                            <Field label={t('acc.journal.date')} id="jf-date" error={errors.entry_date}><DateInput id="jf-date" value={date} onChange={(e) => setDate(e.target.value)} invalid={!!errors.entry_date} /></Field>
                            <Field label={t('acc.journal.reference')} id="jf-ref" error={errors.reference}><TextInput id="jf-ref" value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /></Field>
                            <div className="sm:col-span-3"><Field label={t('acc.journal.description')} id="jf-desc" error={errors.description}><TextArea id="jf-desc" rows={2} value={description} onChange={(e) => setDescription(e.target.value)} /></Field></div>
                        </div>
                    </Card>
                    <Card title={t('acc.form.lines')}>
                        {accounts.loading ? <Skeleton className="h-32" /> : (
                            <div className="space-y-3">
                                <div className="hidden grid-cols-[2fr_1fr_1fr_2fr_auto] gap-2 text-xs font-medium text-muted md:grid"><span>{t('acc.form.account')}</span><span className="text-right">{t('acc.form.debit')}</span><span className="text-right">{t('acc.form.credit')}</span><span>{t('acc.form.lineDesc')}</span><span /></div>
                                {lines.map((l, i) => (
                                    <div key={i} className="grid gap-2 md:grid-cols-[2fr_1fr_1fr_2fr_auto]">
                                        <SelectInput aria-label={`${t('acc.form.account')} ${i + 1}`} value={l.account} onChange={(e) => set(i, { account: e.target.value })}>
                                            <option value="">{t('acc.form.chooseAccount')}</option>
                                            {postable.map((a) => <option key={a.uuid} value={a.uuid}>{a.code} {localName(a, locale)}</option>)}
                                        </SelectInput>
                                        <TextInput aria-label={`${t('acc.form.debit')} ${i + 1}`} inputMode="decimal" className="text-right tabular-nums" placeholder="0.00" value={l.debit} invalid={parsed[i].d === null} onChange={(e) => set(i, { debit: e.target.value })} />
                                        <TextInput aria-label={`${t('acc.form.credit')} ${i + 1}`} inputMode="decimal" className="text-right tabular-nums" placeholder="0.00" value={l.credit} invalid={parsed[i].c === null} onChange={(e) => set(i, { credit: e.target.value })} />
                                        <TextInput aria-label={`${t('acc.form.lineDesc')} ${i + 1}`} maxLength={255} value={l.description} onChange={(e) => set(i, { description: e.target.value })} />
                                        <Button variant="ghost" aria-label={t('acc.form.removeLine')} disabled={lines.length <= 2} onClick={() => setLines((ls) => ls.filter((_, k) => k !== i))}><Icon name="trash" size={16} /></Button>
                                    </div>
                                ))}
                                <Button variant="secondary" onClick={() => setLines((ls) => [...ls, emptyLine()])}><Icon name="plus" size={16} />{t('acc.form.addLine')}</Button>
                                {errors.lines && <p role="alert" className="text-sm text-danger-fg">{errors.lines}</p>}
                                <dl className="grid gap-2 border-t border-line pt-3 text-sm sm:grid-cols-3">
                                    <div><dt className="text-muted">{t('acc.form.totalDebit')}</dt><dd className="font-medium"><Money value={minorToString(sumD)} /></dd></div>
                                    <div><dt className="text-muted">{t('acc.form.totalCredit')}</dt><dd className="font-medium"><Money value={minorToString(sumC)} /></dd></div>
                                    <div><dt className="text-muted">{t('acc.form.difference')}</dt><dd className="font-medium"><Money value={minorToString(diff < 0n ? -diff : diff)} /></dd></div>
                                </dl>
                                <div aria-live="polite">{!invalid && (diff === 0n && sumD > 0n ? <Notice tone="success">{t('acc.form.balanced')}</Notice> : <Notice tone="warning">{t('acc.form.unbalanced')}</Notice>)}</div>
                                <p className="text-xs text-muted">{t('acc.form.hint')}</p>
                            </div>
                        )}
                    </Card>
                    <div className="flex gap-2"><Button loading={saving} onClick={save}>{t('acc.form.saveDraft')}</Button><Button variant="secondary" onClick={() => nav(id ? `/accounting/journals/${id}` : '/accounting/journals')}>{t('common.cancel')}</Button></div>
                </div>
            )}
        </>
    );
}
