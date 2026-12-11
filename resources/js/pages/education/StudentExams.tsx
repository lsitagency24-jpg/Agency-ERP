import { Card } from '@/components/ui';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { Link } from 'react-router-dom';
import { k, pctText } from './examKit';

type R = { data: { summary: { attempts: number; passed: number; failed: number; absent: number; retakes: number };
    items: { exam: { id: string; name: string; code: string; date: string }; attempt_no: number; outcome: string; obtained: string; maximum: string; percent: string; grade: string | null; reference: string | null }[] } };

/** "Exams and Results" section of the student profile. Hidden when the user has no exam permission (the API answers 403). */
export function StudentExams({ id }: { id: string }) {
    const { t } = useApp();
    const d = useFetch<R>(`/education/students/${id}/results`, [id]);
    if (!d.data) return null;
    const x = d.data.data;
    return (
        <Card title={t('ex.tab.profile')}>
            <p className="mb-2 text-xs text-muted" data-testid="stu-exam-summary">{t('ex.o.pass')}: {x.summary.passed} · {t('ex.o.fail')}: {x.summary.failed} · {t('ex.o.absent')}: {x.summary.absent}</p>
            {x.items.length === 0 ? <p className="text-sm text-muted">{t('ex.none')}</p> : (
                <div className="overflow-x-auto"><table className="w-full text-sm" data-testid="stu-exams"><thead><tr className="text-left text-muted"><th>{t('ex.col.exam')}</th><th>{t('ex.f.date')}</th><th className="text-right">{t('ex.col.total')}</th><th className="text-right">{t('ex.col.percent')}</th><th>{t('ex.col.grade')}</th><th>{t('ex.col.result')}</th><th /></tr></thead><tbody>
                    {x.items.map((r) => <tr key={r.reference ?? r.exam.id} className="border-t border-border"><td className="py-1">{r.exam.name}{r.attempt_no > 1 ? ` #${r.attempt_no}` : ''}</td><td>{r.exam.date}</td><td className="text-right">{r.obtained}/{r.maximum}</td><td className="text-right">{pctText(r.percent)}</td><td>{r.grade}</td><td>{t(k(`ex.o.${r.outcome}`))}</td>
                        <td className="text-right"><Link className="text-link hover:underline" to={`/education/exams/${r.exam.id}/marksheet/${id}`}>{t('ex.a.marksheet')}</Link></td></tr>)}</tbody></table></div>
            )}
        </Card>
    );
}
