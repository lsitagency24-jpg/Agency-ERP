import { Button, Card, StatusBadge } from '@/components/ui';
import { basePath } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import type { MessageKey } from '@/i18n';
import { Link } from 'react-router-dom';

type R = { data: { eligibility: { eligible: boolean; reason: string | null; missing: string[] }; certificates: { id: string; code: string | null; status: string; issue_date: string | null; course: string | null; downloadable: boolean }[] } };
const k = (s: string) => s as MessageKey;

/** "Certificates" section of the student profile. Hidden when the user has no certificate permission (the API answers 403). */
export function StudentCertificates({ id, code }: { id: string; code: string }) {
    const { t } = useApp();
    const d = useFetch<R>(`/education/certificates/student/${id}`, [id]);
    if (!d.data) return null;
    const x = d.data.data;
    return (
        <Card title={t('cert.profile.title')} actions={x.eligibility.eligible ? <Link className="text-sm text-link hover:underline" to={`/education/certificates?tab=generate&student=${encodeURIComponent(code)}`}>{t('cert.a.generate')}</Link> : undefined}>
            <p className="mb-2 text-xs text-muted" data-testid="stu-cert-elig">{x.eligibility.eligible ? t('cert.eligible') : t(k(`cert.r.${x.eligibility.reason}`))}{x.eligibility.missing.length > 0 && ` (${x.eligibility.missing.join(', ')})`}</p>
            {x.certificates.length === 0 ? <p className="text-sm text-muted">{t('cert.profile.none')}</p> : (
                <ul className="divide-y divide-border text-sm" data-testid="stu-certs">{x.certificates.map((c) => <li key={c.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5"><span>{c.code ?? '—'} · {c.course} · {c.issue_date ?? ''}</span>
                    <span className="flex items-center gap-2"><StatusBadge tone={c.status === 'issued' ? 'success' : c.status === 'revoked' ? 'danger' : 'neutral'}>{t(k(`cert.s.${c.status}`))}</StatusBadge>
                        {c.downloadable && <Button variant="secondary" onClick={() => { window.location.href = `${basePath()}/api/v1/education/certificates/${c.id}/download`; }}>{t('cert.a.download')}</Button>}</span></li>)}</ul>)}
        </Card>
    );
}
