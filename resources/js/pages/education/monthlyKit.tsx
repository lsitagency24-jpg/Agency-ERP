import { Button, SelectInput, StatusBadge, TextArea, TextInput } from '@/components/ui';
import { basePath } from '@/lib/api';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';

export type Col = { key: string; title_bn: string; title_en: string; type: string; required?: boolean; options?: string[]; role?: string };
export type Sec = { key: string; title_bn: string; title_en: string; color: string; columns: Col[]; allow_add_rows?: boolean };
export type Row = { key: string; custom?: boolean; label_bn: string; label_en: string; kind: string | null; cells: Record<string, string | number | null>; ref?: string | null };
export type Decl = { key: string; text_bn: string; text_en: string };
export type Structure = { sections: Sec[]; declarations?: Decl[] };
export type Summary = { id: string; reference: string; company: { id: string; name: string; name_bn: string | null } | null; branch: { id: string; name: string; name_bn: string | null } | null; year: number; month: number;
    status: string; revision: number; locked: boolean; submitted_at: string | null; approved_at: string | null; responsible: string | null; prepared_by: string | null;
    totals: { income: number | null; expense: number | null; profit: number | null }; template_version: number; can_edit: boolean };
export type Detail = Summary & { structure: Structure; data: Record<string, { rows: Row[] }>; sources: Record<string, string>; lock_version: number; period: { from: string; to: string }; refreshed_at: string | null;
    check: { required_missing: { section: string; row: string; col: string }[]; unavailable: { section: string; row: string; col: string }[]; ready: boolean } | null;
    submitted_by: string | null; approved_by: string | null; declarations_accepted: string[]; original: { data: Detail['data']; submitted_at: string } | null;
    events: { action: string; by: string | null; note: string | null; at: string }[]; revisions: { revision: number; reason: string; changes: { path: string; old: unknown; new: unknown }[]; by: string | null; at: string }[];
    comments: { body: string; by: string | null; at: string }[]; assignees: { id: string; name: string }[];
    can: { edit: boolean; submit: boolean; refresh: boolean; rows: boolean; assign: boolean; download: boolean; revise: boolean; approve: boolean; ceo: boolean } };
export type Op = { op?: 'set' | 'add_row' | 'remove_row'; section: string; row?: string; col?: string; value?: string | null; override?: boolean; cells?: Record<string, string> };
export type Edits = Record<string, string>; // "section.row.col" -> typed text

export const k = (s: string) => s as MessageKey;
export const path = (s: string, r: string, c: string) => `${s}.${r}.${c}`;
export const tone = (s: string) => (s === 'approved' ? 'success' : s === 'draft' ? 'warning' : s === 'corrected' ? 'info' : 'neutral') as 'success' | 'warning' | 'neutral' | 'danger';
export const lbl = (x: { title_bn?: string; title_en?: string; label_bn?: string; label_en?: string }, locale: string) =>
    locale === 'bn' ? (x.title_bn ?? x.label_bn ?? x.title_en ?? x.label_en ?? '') : (x.title_en ?? x.label_en ?? x.title_bn ?? x.label_bn ?? '');
export const monthName = (m: number, locale: string) => new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB', { month: 'long' }).format(new Date(2000, m - 1, 1));
export const money = (minor: number | string | null | undefined) => (minor === null || minor === undefined || minor === '' ? '—' : (Number(minor) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
export const docUrl = (ceo: boolean, id: string, kind: 'pdf' | 'print', version?: 'original') =>
    `${basePath()}/api/v1/${ceo ? 'ceo' : 'education'}/monthly-reports/${id}/${kind}${version ? `?version=${version}` : ''}`;

/** Typed text -> the string the API wants (currency is typed in taka, stored in paisa). */
export function toApi(col: Col, text: string): string | null {
    const v = text.trim();
    if (v === '') return null;
    if (col.type === 'currency') { const n = Number(v.replace(/,/g, '')); return Number.isFinite(n) ? String(Math.round(n * 100)) : v; }
    return v;
}
const shown = (col: Col, v: string | number | null | undefined) => (v === null || v === undefined ? '' : col.type === 'currency' ? String(Number(v) / 100) : String(v));

export function opsFrom(d: Detail, edits: Edits, override: boolean): Op[] {
    const ops: Op[] = [];
    for (const [p, text] of Object.entries(edits)) {
        const [s, r, c] = p.split('.');
        const col = d.structure.sections.find((x) => x.key === s)?.columns.find((x) => x.key === c);
        if (col) ops.push({ op: 'set', section: s, row: r, col: c, value: toApi(col, text), override });
    }
    return ops;
}

const SRC: Record<string, string> = { system: 'rep.src.system', manual: 'rep.src.manual', ceo: 'rep.src.ceo', unavailable: 'rep.src.unavailable' };

export function ReportGrid({ d, edits, onEdit, editable, canRows, onAdd, onRemove }: {
    d: Detail; edits: Edits; onEdit?: (p: string, v: string) => void; editable: boolean; canRows: boolean; onAdd?: (s: string) => void; onRemove?: (s: string, r: string) => void;
}) {
    const { t, locale } = useApp();
    return (
        <div className="space-y-5" data-testid="rep-grid">
            {d.structure.sections.map((s, i) => {
                const rows = d.data[s.key]?.rows ?? [];
                return (
                    <section key={s.key} className="overflow-hidden rounded-lg border border-border" data-testid={`rep-sec-${s.key}`}>
                        <h3 className="px-3 py-2 text-sm font-semibold text-white" style={{ background: s.color }}>{i + 1}. {lbl(s, locale)}</h3>
                        <div className="overflow-x-auto"><table className="w-full text-sm">
                            <thead><tr className="text-left text-muted">{s.columns.map((c) => <th key={c.key} className="px-2 py-1 font-medium">{lbl(c, locale)}{c.required && <span className="text-danger"> *</span>}</th>)}{editable && canRows && s.allow_add_rows && <th />}</tr></thead>
                            <tbody>
                                {rows.length === 0 && <tr><td colSpan={s.columns.length + 1} className="px-2 py-2 text-muted">{t('rep.noRows')}</td></tr>}
                                {rows.map((row) => (
                                    <tr key={row.key} className={`border-t border-border ${row.kind === 'total' ? 'font-semibold' : ''}`}>
                                        {s.columns.map((c) => {
                                            const p = path(s.key, row.key, c.key);
                                            const src = d.sources[p];
                                            const val = row.cells[c.key];
                                            const isLabel = c.role === 'label' && !row.custom;
                                            const canType = editable && c.type !== 'calculated' && row.kind !== 'total' && !isLabel;
                                            if (isLabel) return <td key={c.key} className="px-2 py-1">{lbl(row, locale)}</td>;
                                            if (!canType) return <td key={c.key} className="px-2 py-1 tabular-nums" data-testid={`cell-${p}`}>{c.type === 'currency' || c.type === 'calculated' ? money(val as number | null) : (val ?? '—')}
                                                {src && src !== 'manual' && <span className="ml-1 text-xs text-muted">{t(k(SRC[src] ?? 'rep.src.manual'))}</span>}</td>;
                                            const cur = p in edits ? edits[p] : shown(c, val);
                                            const set = (v: string) => onEdit?.(p, v);
                                            return (
                                                <td key={c.key} className="px-2 py-1">
                                                    {c.type === 'dropdown' ? <SelectInput aria-label={lbl(c, locale)} value={cur} onChange={(e) => set(e.target.value)}><option value="" />{(c.options ?? []).map((o) => <option key={o}>{o}</option>)}</SelectInput>
                                                        : c.type === 'long_text' ? <TextArea aria-label={lbl(c, locale)} rows={2} value={cur} onChange={(e) => set(e.target.value)} data-testid={`in-${p}`} />
                                                            : <TextInput aria-label={lbl(c, locale)} type={c.type === 'date' ? 'date' : 'text'} inputMode={['integer', 'currency', 'decimal', 'percentage'].includes(c.type) ? 'decimal' : undefined} value={cur} onChange={(e) => set(e.target.value)} data-testid={`in-${p}`} />}
                                                    {src === 'system' && !(p in edits) && <span className="text-xs text-muted">{t('rep.src.system')}</span>}
                                                    {src === 'unavailable' && val == null && !(p in edits) && <span className="text-xs text-warning">{t('rep.src.unavailable')}</span>}
                                                </td>
                                            );
                                        })}
                                        {editable && canRows && s.allow_add_rows && <td className="px-2">{row.kind !== 'total' && <Button variant="secondary" onClick={() => onRemove?.(s.key, row.key)} aria-label={t('rep.removeRow')}>×</Button>}</td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table></div>
                        {editable && canRows && s.allow_add_rows && <div className="p-2"><Button variant="secondary" onClick={() => onAdd?.(s.key)} data-testid={`add-${s.key}`}>+ {t('rep.addRow')}</Button></div>}
                    </section>
                );
            })}
        </div>
    );
}

export const StatusChip = ({ s }: { s: string }) => { const { t } = useApp(); return <StatusBadge tone={tone(s)}>{t(k(`rep.s.${s}`))}</StatusBadge>; };

/** The tick-mark list on the last page. Editable (ticking) only before submit; afterwards it shows what the manager accepted. */
export function DeclarationList({ d, ticked, onTick }: { d: Detail; ticked: string[]; onTick?: (key: string, on: boolean) => void }) {
    const { t, locale } = useApp();
    const list = d.structure.declarations ?? [];
    if (list.length === 0) return null;
    const live = !!onTick;
    const done = live ? ticked : d.declarations_accepted;
    return (
        <section className="overflow-hidden rounded-lg border border-border" data-testid="rep-declarations">
            <h3 className="bg-slate-700 px-3 py-2 text-sm font-semibold text-white">{t('rep.decl.title')}</h3>
            <ul className="p-3 text-sm">
                {list.map((x) => (
                    <li key={x.key} className="py-1">
                        <label className="flex items-start gap-2">
                            <input type="checkbox" className="mt-1" checked={done.includes(x.key)} disabled={!live} onChange={(e) => onTick?.(x.key, e.target.checked)} data-testid={`decl-${x.key}`} />
                            <span>{locale === 'bn' ? x.text_bn || x.text_en : x.text_en || x.text_bn}</span>
                        </label>
                    </li>
                ))}
            </ul>
            {live && <p className="px-3 pb-3 text-xs text-muted">{t('rep.decl.hint')}</p>}
        </section>
    );
}
