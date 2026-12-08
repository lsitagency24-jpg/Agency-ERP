import { DataTable, type Column } from '@/components/DataTable';
import { ConfirmDialog } from '@/components/ConfirmDialog';
import { ErrorState, Notice, Skeleton } from '@/components/States';
import { Button, Card, DateInput, Field, LinkButton, PageHeader, StatusBadge } from '@/components/ui';
import { api } from '@/lib/api';
import { formatDateTime, localName } from '@/lib/format';
import { todayDhaka } from '@/lib/money';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { errMsg, Money, numCell, ReasonDialog } from './shared';
import { statusTone } from './JournalsPage';

type L = { account: { uuid: string; code: string; name: string; name_bn: string | null }; branch: string | null; debit: string; credit: string; description: string | null };
type D = { uuid: string; number: string | null; status: string; entry_date: string; posted_at: string | null; reference: string | null; description: string | null; source_module: string; financial_period: string | null; correction_reason: string | null; created_by: string | null; posted_by: string | null; is_opening: boolean;
    totals: { debit: string; credit: string; balanced: boolean }; reversal: { uuid: string; number: string } | null; reverses: { uuid: string; number: string } | null; lines: L[]; book: { uuid: string } };

export default function JournalDetailPage() {
    const { id } = useParams();
    const { t, locale, can, toast } = useApp();
    const res = useFetch<{ data: D }>(`/accounting/journals/${id}`, [id]);
    const j = res.data?.data;
    const [dlg, setDlg] = useState<'post' | 'reverse' | 'cancel' | null>(null);
    const [busy, setBusy] = useState(false);
    const [revDate, setRevDate] = useState(todayDhaka());
    const [err, setErr] = useState<string | undefined>();

    const act = async (kind: 'post' | 'reverse' | 'cancel', reason?: string) => {
        setBusy(true);
        setErr(undefined);
        try {
            const body = kind === 'post' ? {} : kind === 'reverse' ? { reason, date: revDate } : { reason };
            const r = await api<{ replayed?: boolean }>('POST', `/accounting/journals/${id}/${kind}`, body);
            toast(r.replayed ? 'info' : 'success', t(r.replayed ? 'acc.detail.replayed' : kind === 'post' ? 'acc.detail.posted' : kind === 'reverse' ? 'acc.detail.reversed' : 'acc.detail.cancelled'));
            setDlg(null);
            res.reload();
        } catch (e) {
            const m = errMsg(e, t('acc.err.generic'));
            setErr(m);
            toast('error', m);
        } finally {
            setBusy(false);
        }
    };

    const cols: Column<L>[] = [
        { key: 'a', header: t('acc.form.account'), render: (l) => <span><code>{l.account.code}</code> {localName(l.account, locale)}</span> },
        { key: 'b', header: t('acc.detail.branch'), render: (l) => l.branch ?? '—' },
        { key: 'x', header: t('acc.form.lineDesc'), render: (l) => l.description ?? '—' },
        { key: 'd', header: t('acc.form.debit'), className: numCell, render: (l) => <Money value={l.debit} dashZero /> },
        { key: 'c', header: t('acc.form.credit'), className: numCell, render: (l) => <Money value={l.credit} dashZero /> },
    ];

    if (res.error) return <ErrorState onRetry={res.reload} />;
    return (
        <>
            <PageHeader title={j ? (j.number ?? t('acc.journal.draftNo')) : t('acc.journal.title')} description={j?.description ?? undefined}
                actions={<div className="flex flex-wrap gap-2"><LinkButton to="/accounting/journals" variant="secondary">{t('acc.detail.back')}</LinkButton>
                    {j?.status === 'draft' && can('accounting.journal.draft') && <LinkButton to={`/accounting/journals/${j.uuid}/edit`} variant="secondary">{t('acc.detail.edit')}</LinkButton>}
                    {j?.status === 'draft' && can('accounting.journal.draft') && <Button variant="secondary" onClick={() => setDlg('cancel')}>{t('acc.detail.cancel')}</Button>}
                    {j?.status === 'draft' && can('accounting.journal.post') && <Button onClick={() => setDlg('post')}>{t('acc.detail.post')}</Button>}
                    {j?.status === 'posted' && can('accounting.journal.reverse') && <Button variant="danger" onClick={() => setDlg('reverse')}>{t('acc.detail.reverse')}</Button>}</div>} />
            {res.loading || !j ? <Skeleton className="h-64" /> : (
                <div className="space-y-4">
                    {j.reversal && <Notice tone="info">{t('acc.detail.reversedBy')}: <Link className="underline" to={`/accounting/journals/${j.reversal.uuid}`}>{j.reversal.number}</Link></Notice>}
                    {j.reverses && <Notice tone="info">{t('acc.detail.reverses')}: <Link className="underline" to={`/accounting/journals/${j.reverses.uuid}`}>{j.reverses.number}</Link></Notice>}
                    <Card>
                        <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                            <div><dt className="text-muted">{t('acc.journal.status')}</dt><dd><StatusBadge tone={statusTone(j.status)}>{t(`acc.status.${j.status}` as never)}</StatusBadge></dd></div>
                            <div><dt className="text-muted">{t('acc.journal.date')}</dt><dd>{j.entry_date}</dd></div>
                            <div><dt className="text-muted">{t('acc.journal.reference')}</dt><dd>{j.reference ?? '—'}</dd></div>
                            <div><dt className="text-muted">{t('acc.journal.source')}</dt><dd>{j.source_module}</dd></div>
                            <div><dt className="text-muted">{t('acc.detail.period')}</dt><dd>{j.financial_period ?? '—'}</dd></div>
                            <div><dt className="text-muted">{t('acc.journal.createdBy')}</dt><dd>{j.created_by ?? '—'}</dd></div>
                            <div><dt className="text-muted">{t('acc.journal.postedBy')}</dt><dd>{j.posted_by ?? '—'}</dd></div>
                            <div><dt className="text-muted">{t('acc.detail.postedAt')}</dt><dd>{j.posted_at ? formatDateTime(j.posted_at, locale) : '—'}</dd></div>
                            {j.correction_reason && <div className="sm:col-span-2"><dt className="text-muted">{t('acc.detail.correction')}</dt><dd>{j.correction_reason}</dd></div>}
                        </dl>
                    </Card>
                    <Card title={t('acc.detail.lines')} flush>
                        <DataTable caption={t('acc.detail.lines')} columns={cols} rows={j.lines} rowKey={(l) => `${l.account.uuid}-${l.debit}-${l.credit}-${l.description}`} pageSize={200} />
                        <div className="flex justify-end gap-6 border-t border-line px-4 py-3 text-sm font-medium"><span>{t('acc.detail.totals')}</span><Money value={j.totals.debit} /><Money value={j.totals.credit} /></div>
                    </Card>
                </div>
            )}
            <ConfirmDialog open={dlg === 'post'} title={t('acc.detail.post')} body={`${t('acc.detail.postBody')}${err ? ` — ${err}` : ''}`} confirmLabel={t('acc.detail.post')} busy={busy} onConfirm={() => act('post')} onCancel={() => { setDlg(null); setErr(undefined); }} />
            <ReasonDialog open={dlg === 'reverse'} title={t('acc.detail.reverse')} body={t('acc.detail.reverseBody')} confirmLabel={t('acc.detail.reverse')} minLength={5} busy={busy} error={err} danger onClose={() => setDlg(null)} onConfirm={(r) => act('reverse', r)}>
                <div className="mb-3"><Field label={t('acc.detail.reverseDate')} id="rv-date"><DateInput id="rv-date" value={revDate} onChange={(e) => setRevDate(e.target.value)} /></Field></div>
            </ReasonDialog>
            <ReasonDialog open={dlg === 'cancel'} title={t('acc.detail.cancel')} body={t('acc.detail.cancelBody')} confirmLabel={t('acc.detail.cancel')} minLength={3} busy={busy} error={err} onClose={() => setDlg(null)} onConfirm={(r) => act('cancel', r)} />
        </>
    );
}
