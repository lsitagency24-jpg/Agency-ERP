import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { Link, useParams } from 'react-router-dom';
import { k, pctText } from './examKit';

type M = { data: { status: string; reference: string | null; revision: number | null; published_at: string | null; institute: { name: string; name_bn: string | null; branch: string | null; branch_bn: string | null };
    student: { code: string; name: string; name_bn: string | null; admission_date: string | null }; course: string | null; course_bn: string | null; batch: string | null;
    exam: { name: string; code: string; date: string; attempt: string; attempt_no: number }; attendance: string | null; components: { name: string; max: string; marks: string | null; counted: boolean; attendance: string | null }[];
    total: { obtained: string | null; maximum: string | null; percent: string | null; grade: string | null; outcome: string; missing: unknown[] }; examiner: string | null; approved_by: string | null; published_by: string | null } };

export default function EduMarksheetPage() {
    const { id = '', student = '' } = useParams();
    const { t, locale } = useApp();
    const d = useFetch<M>(`/education/exams/${id}/marksheet/${student}`, [id, student]);
    if (d.error && !d.data) return <ErrorState onRetry={d.reload} title={t('edu.loadError')} />;
    if (!d.data) return <Skeleton className="h-48" />;
    const m = d.data.data; const bn = locale === 'bn';
    return (
        <div className="space-y-4" data-testid="ex-marksheet">
            <div className="flex gap-2 print:hidden"><Link className="text-sm text-link hover:underline" to={`/education/exams/${id}`}>{t('ex.a.back')}</Link><Button onClick={() => window.print()} data-testid="ex-print">{t('ex.a.print')}</Button></div>
            <Card className="mx-auto max-w-3xl print:border-0 print:shadow-none">
                {m.status !== 'published' && <p className="mb-3 rounded border border-warning-fg p-2 text-center text-sm font-semibold text-warning-fg" data-testid="ex-draft-label">{t('ex.draftLabel')}</p>}
                <h1 className="text-center text-lg font-semibold">{bn && m.institute.name_bn ? m.institute.name_bn : m.institute.name}</h1>
                <p className="text-center text-sm text-muted">{bn && m.institute.branch_bn ? m.institute.branch_bn : m.institute.branch}</p>
                <h2 className="my-3 text-center font-semibold">{t('ex.marksheet.title')}</h2>
                <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                    <dt className="text-muted">{t('ex.col.student')}</dt><dd>{bn && m.student.name_bn ? m.student.name_bn : m.student.name} ({m.student.code})</dd>
                    <dt className="text-muted">{t('ex.f.course')}</dt><dd>{bn && m.course_bn ? m.course_bn : m.course}</dd>
                    <dt className="text-muted">{t('ex.f.batch')}</dt><dd>{m.batch}</dd>
                    <dt className="text-muted">{t('ex.col.exam')}</dt><dd>{m.exam.name} ({m.exam.code}) · {m.exam.date}</dd>
                    {m.reference && <><dt className="text-muted">{t('ex.ref')}</dt><dd data-testid="ex-ref">{m.reference}</dd></>}
                </dl>
                <table className="mt-4 w-full text-sm"><thead><tr className="text-left text-muted"><th>{t('ex.comp.name')}</th><th className="text-right">{t('ex.comp.max')}</th><th className="text-right">{t('ex.col.total')}</th></tr></thead><tbody>
                    {m.components.map((c) => <tr key={c.name} className="border-t border-border"><td className="py-1">{c.name}</td><td className="text-right">{c.max}</td><td className="text-right">{c.marks ?? (c.attendance ? t(k(`ex.at.${c.attendance}`)) : '—')}</td></tr>)}
                    <tr className="border-t border-border font-semibold"><td className="py-1">{t('ex.col.total')}</td><td className="text-right">{m.total.maximum ?? '—'}</td><td className="text-right">{m.total.obtained ?? '—'}</td></tr></tbody></table>
                <p className="mt-3 text-sm">{t('ex.col.percent')}: {pctText(m.total.percent)} · {t('ex.col.grade')}: {m.total.grade ?? '—'} · {t('ex.col.result')}: <strong>{t(k(`ex.o.${m.total.outcome}`))}</strong></p>
                <p className="mt-4 text-xs text-muted">{m.examiner ?? ''}{m.approved_by ? ` · ${m.approved_by}` : ''}{m.published_at ? ` · ${m.published_at.slice(0, 10)}` : ''}</p>
            </Card>
        </div>
    );
}
