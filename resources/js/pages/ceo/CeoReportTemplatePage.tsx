import { ErrorState, Skeleton } from '@/components/States';
import { Button, Card, PageHeader, SelectInput, TextInput } from '@/components/ui';
import { api } from '@/lib/api';
import { useFetch } from '@/lib/useFetch';
import { useApp } from '@/state/AppContext';
import { useEffect, useState } from 'react';
import { apiFail, CompanyPicker, useEduScope } from '../education/kit';
import { k, type Col, type Decl, type Sec, type Structure } from '../education/monthlyKit';

type Tpl = { data: { template: { deadline_day: number | null }; versions: { version: number; status: string; created_at: string; structure: Structure }[] } };
type RowT = { key: string; label_bn: string; label_en: string; kind?: string; cells?: Record<string, unknown> };
type SecT = Sec & { rows: RowT[]; rows_from?: string };
const TYPES = ['text', 'long_text', 'integer', 'decimal', 'currency', 'percentage', 'date', 'dropdown', 'staff', 'course', 'calculated'];
const NUM = ['integer', 'decimal', 'currency', 'percentage'];
const rid = (p: string) => p + Math.random().toString(36).slice(2, 8);
const clone = <T,>(x: T): T => JSON.parse(JSON.stringify(x));

export default function CeoReportTemplatePage() {
    const { t } = useApp();
    const sc = useEduScope();
    const co = sc.company?.id ?? '';
    if (sc.error) return <ErrorState onRetry={sc.reload} title={t('edu.loadError')} />;
    return (
        <div className="ceo-glass space-y-4" data-testid="tpl-page">
            <PageHeader title={t('tpl.title')} description={t('tpl.sub')} />
            <div className="ov-bar"><div className="ov-bar-row"><CompanyPicker companies={sc.companies} value={co} onChange={sc.setCompany} /></div></div>
            {co ? <Builder key={co} co={co} /> : !sc.loading && <Card><p className="text-sm text-muted">{t('edu.noWorkspace')}</p></Card>}
        </div>
    );
}

function Builder({ co }: { co: string }) {
    const { t, locale, toast } = useApp();
    const q = useFetch<Tpl>(`/ceo/report-templates?company=${co}`, [co]);
    const [secs, setSecs] = useState<SecT[] | null>(null);
    const [decls, setDecls] = useState<Decl[]>([]);
    const [dirty, setDirty] = useState(false); const [err, setErr] = useState(''); const [busy, setBusy] = useState(''); const [ok, setOk] = useState(false);
    const [deadline, setDeadline] = useState('');
    const latest = q.data?.data.versions[0];
    useEffect(() => { if (latest) { setSecs(clone(latest.structure.sections) as SecT[]); setDecls(clone(latest.structure.declarations ?? [])); setDirty(false); setDeadline(q.data?.data.template.deadline_day ? String(q.data.data.template.deadline_day) : ''); } }, [q.data]); // eslint-disable-line react-hooks/exhaustive-deps
    useEffect(() => { const h = (e: BeforeUnloadEvent) => { if (dirty) e.preventDefault(); }; window.addEventListener('beforeunload', h); return () => window.removeEventListener('beforeunload', h); }, [dirty]);
    if (q.error && !q.data) return <Card><ErrorState onRetry={q.reload} title={t('edu.loadError')} /></Card>;
    if (!secs) return <Skeleton className="h-64" />;
    const edit = (fn: (s: SecT[]) => void) => { const n = clone(secs); fn(n); setSecs(n); setDirty(true); setOk(false); };
    const move = (i: number, d: number) => edit((s) => { const j = i + d; if (j >= 0 && j < s.length) [s[i], s[j]] = [s[j], s[i]]; });
    const body = { company: co, structure: { declarations: decls, sections: secs } };
    const editDecl = (fn: (x: Decl[]) => void) => { const n = clone(decls); fn(n); setDecls(n); setDirty(true); setOk(false); };
    const check = async () => { setBusy('check'); setErr(''); try { await api('POST', '/ceo/report-templates/preview', body); setOk(true); toast('success', t('tpl.valid')); } catch (e) { setErr(apiFail(e, t('rep.err.generic'))); } finally { setBusy(''); } };
    const publish = async () => {
        if (!window.confirm(t('tpl.publishAsk'))) return;
        setBusy('publish'); setErr('');
        try { await api('POST', '/ceo/report-templates', body); toast('success', t('tpl.published')); setDirty(false); q.reload(); } catch (e) { setErr(apiFail(e, t('rep.err.generic'))); } finally { setBusy(''); }
    };
    const saveDeadline = async () => { setBusy('dl'); setErr(''); try { await api('PUT', '/ceo/report-templates/deadline', { company: co, deadline_day: deadline === '' ? null : Number(deadline) }); toast('success', t('tpl.deadlineSaved')); q.reload(); } catch (e) { setErr(apiFail(e, t('rep.err.generic'))); } finally { setBusy(''); } };
    const num = (s: SecT) => s.columns.filter((c) => NUM.includes(c.type));
    return (
        <div className="space-y-4">
            <Card title={`${t('tpl.current')}: v${latest?.version}`}>
                <p className="text-sm text-muted">{t('tpl.immutable')}</p>
                <div className="mt-3 flex flex-wrap items-end gap-2">
                    <label className="text-sm">{t('tpl.deadline')}<TextInput className="w-24" value={deadline} onChange={(e) => setDeadline(e.target.value)} inputMode="numeric" placeholder="1–28" data-testid="tpl-deadline" /></label>
                    <Button variant="secondary" loading={busy === 'dl'} onClick={saveDeadline} data-testid="tpl-deadline-save">{t('tpl.deadlineSave')}</Button>
                    <span className="text-xs text-muted">{t('tpl.deadlineHint')}</span>
                </div>
            </Card>
            {secs.map((s, i) => (
                <section key={s.key} className="overflow-hidden rounded-lg border border-border" data-testid={`tpl-sec-${s.key}`}>
                    <div className="flex flex-wrap items-center gap-2 px-3 py-2 text-white" style={{ background: s.color }}>
                        <b>{i + 1}.</b>
                        <TextInput className="max-w-xs" aria-label={t('tpl.titleBn')} value={s.title_bn} onChange={(e) => edit((x) => { x[i].title_bn = e.target.value; })} />
                        <TextInput className="max-w-xs" aria-label={t('tpl.titleEn')} value={s.title_en} onChange={(e) => edit((x) => { x[i].title_en = e.target.value; })} />
                        <input type="color" aria-label={t('tpl.color')} value={s.color} onChange={(e) => edit((x) => { x[i].color = e.target.value.toUpperCase(); })} />
                        <Button variant="secondary" onClick={() => move(i, -1)} disabled={i === 0} aria-label={t('tpl.up')}>↑</Button>
                        <Button variant="secondary" onClick={() => move(i, 1)} disabled={i === secs.length - 1} aria-label={t('tpl.down')}>↓</Button>
                        <Button variant="secondary" onClick={() => edit((x) => { x.splice(i, 1); })}>{t('tpl.removeSection')}</Button>
                    </div>
                    <div className="space-y-2 p-3 text-sm">
                        <p className="font-medium">{t('tpl.columns')}</p>
                        {s.columns.map((c: Col & { calc?: { op: string; cols: string[] } }, ci) => (
                            <div key={c.key} className="flex flex-wrap items-center gap-2">
                                <TextInput className="max-w-[10rem]" aria-label={t('tpl.titleBn')} value={c.title_bn} onChange={(e) => edit((x) => { x[i].columns[ci].title_bn = e.target.value; })} />
                                <TextInput className="max-w-[10rem]" aria-label={t('tpl.titleEn')} value={c.title_en} onChange={(e) => edit((x) => { x[i].columns[ci].title_en = e.target.value; })} />
                                <SelectInput value={c.type} aria-label={t('tpl.type')} onChange={(e) => edit((x) => { const col = x[i].columns[ci] as typeof c; col.type = e.target.value; if (e.target.value === 'calculated' && !col.calc) col.calc = { op: 'add', cols: num(s).slice(0, 2).map((n) => n.key) }; if (e.target.value === 'dropdown' && !col.options) col.options = ['Yes', 'No']; })}>{TYPES.map((ty) => <option key={ty} value={ty}>{t(k(`tpl.ty.${ty}`))}</option>)}</SelectInput>
                                <label className="flex items-center gap-1"><input type="checkbox" checked={!!c.required} onChange={(e) => edit((x) => { x[i].columns[ci].required = e.target.checked; })} />{t('tpl.required')}</label>
                                {c.type === 'dropdown' && <TextInput className="max-w-[12rem]" aria-label={t('tpl.options')} placeholder={t('tpl.optionsHint')} value={(c.options ?? []).join(', ')} onChange={(e) => edit((x) => { x[i].columns[ci].options = e.target.value.split(',').map((o) => o.trim()).filter(Boolean); })} />}
                                {c.type === 'calculated' && <>
                                    <SelectInput aria-label={t('tpl.op')} value={c.calc?.op ?? 'add'} onChange={(e) => edit((x) => { (x[i].columns[ci] as typeof c).calc = { op: e.target.value as 'add' | 'sub', cols: c.calc?.cols ?? [] }; })}><option value="add">{t('tpl.op.add')}</option><option value="sub">{t('tpl.op.sub')}</option></SelectInput>
                                    {[0, 1].map((n) => <SelectInput key={n} aria-label={t('tpl.operand')} value={c.calc?.cols?.[n] ?? ''} onChange={(e) => edit((x) => { const col = x[i].columns[ci] as typeof c; const cols = [...(col.calc?.cols ?? ['', ''])]; cols[n] = e.target.value; col.calc = { op: col.calc?.op ?? 'add', cols }; })}><option value="" />{num(s).filter((o) => o.key !== c.key).map((o) => <option key={o.key} value={o.key}>{locale === 'bn' ? o.title_bn : o.title_en}</option>)}</SelectInput>)}</>}
                                <Button variant="secondary" disabled={s.columns.length <= 1} onClick={() => edit((x) => { x[i].columns.splice(ci, 1); })} aria-label={t('tpl.removeColumn')}>×</Button>
                            </div>
                        ))}
                        <Button variant="secondary" onClick={() => edit((x) => { x[i].columns.push({ key: rid('c'), title_bn: 'নতুন কলাম', title_en: 'New column', type: 'integer' }); })} data-testid={`tpl-addcol-${s.key}`}>+ {t('tpl.addColumn')}</Button>
                        <p className="pt-2 font-medium">{t('tpl.rows')}{s.rows_from ? ` (${t('tpl.rowsAuto')})` : ''}</p>
                        {s.rows.map((r, ri) => (
                            <div key={r.key} className="flex flex-wrap items-center gap-2">
                                <TextInput className="max-w-[12rem]" aria-label={t('tpl.titleBn')} value={r.label_bn} onChange={(e) => edit((x) => { x[i].rows[ri].label_bn = e.target.value; })} />
                                <TextInput className="max-w-[12rem]" aria-label={t('tpl.titleEn')} value={r.label_en} onChange={(e) => edit((x) => { x[i].rows[ri].label_en = e.target.value; })} />
                                {r.kind === 'total' && <span className="text-xs text-muted">{t('tpl.totalRow')}</span>}
                                <Button variant="secondary" onClick={() => edit((x) => { x[i].rows.splice(ri, 1); })} aria-label={t('tpl.removeRow')}>×</Button>
                            </div>
                        ))}
                        <div className="flex flex-wrap items-center gap-3">
                            <Button variant="secondary" onClick={() => edit((x) => { x[i].rows.push({ key: rid('r'), label_bn: 'নতুন সারি', label_en: 'New row', cells: {} }); })} data-testid={`tpl-addrow-${s.key}`}>+ {t('tpl.addRow')}</Button>
                            <label className="flex items-center gap-1"><input type="checkbox" checked={!!s.allow_add_rows} onChange={(e) => edit((x) => { x[i].allow_add_rows = e.target.checked; })} />{t('tpl.allowRows')}</label>
                        </div>
                    </div>
                </section>
            ))}
            <Button variant="secondary" onClick={() => edit((x) => { x.push({ key: rid('s'), title_bn: 'নতুন অংশ', title_en: 'New section', color: '#1D4ED8', allow_add_rows: true, columns: [{ key: 'label', title_bn: 'বিবরণ', title_en: 'Description', type: 'text', role: 'label' }, { key: rid('c'), title_bn: 'সংখ্যা', title_en: 'Number', type: 'integer' }], rows: [] }); })} data-testid="tpl-addsec">+ {t('tpl.addSection')}</Button>
            <Card title={t('tpl.decl')}>
                <p className="mb-2 text-xs text-muted">{t('tpl.declHint')}</p>
                {decls.map((x, i) => (
                    <div key={x.key} className="mb-2 flex flex-wrap items-center gap-2" data-testid={`tpl-decl-${x.key}`}>
                        <TextInput className="min-w-[14rem] flex-1" aria-label={t('tpl.titleBn')} value={x.text_bn} onChange={(e) => editDecl((n) => { n[i].text_bn = e.target.value; })} />
                        <TextInput className="min-w-[14rem] flex-1" aria-label={t('tpl.titleEn')} value={x.text_en} onChange={(e) => editDecl((n) => { n[i].text_en = e.target.value; })} />
                        <Button variant="secondary" onClick={() => editDecl((n) => { n.splice(i, 1); })} aria-label={t('tpl.removeRow')}>×</Button>
                    </div>
                ))}
                <Button variant="secondary" onClick={() => editDecl((n) => { n.push({ key: rid('d'), text_bn: '', text_en: '' }); })} data-testid="tpl-adddecl">+ {t('tpl.addDecl')}</Button>
            </Card>
            <Card>
                {err && <p className="mb-2 text-sm text-danger" role="alert" data-testid="tpl-error">{err}</p>}
                <div className="flex flex-wrap gap-2">
                    <Button variant="secondary" loading={busy === 'check'} onClick={check} data-testid="tpl-check">{t('tpl.check')}</Button>
                    <Button loading={busy === 'publish'} disabled={!dirty || !ok} onClick={publish} data-testid="tpl-publish">{t('tpl.publish')}</Button>
                    {dirty && <span className="self-center text-xs text-warning">{t('rep.unsavedShort')}</span>}
                </div>
                <p className="mt-2 text-xs text-muted">{t('tpl.publishNote')}</p>
            </Card>
            {q.data && q.data.data.versions.length > 0 && <Card title={t('tpl.versions')}><ul className="text-sm" data-testid="tpl-versions">{q.data.data.versions.map((v) => <li key={v.version} className="border-t border-border py-1 first:border-0">v{v.version} · {new Date(v.created_at).toLocaleDateString(locale === 'bn' ? 'bn-BD' : 'en-GB')}</li>)}</ul></Card>}
        </div>
    );
}
