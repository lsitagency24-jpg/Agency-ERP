import { StatusBadge } from '@/components/ui';
import type { MessageKey } from '@/i18n';
import { useApp } from '@/state/AppContext';

export type Ref = { id: string; name: string; name_bn: string | null };
export type Comp = { id: string | number; name: string; kind?: string; max: string; pass: string | null; required: boolean };
export type Exam = {
    id: string; code: string; name: string; status: string; result_status: string; exam_date: string; start_time: string | null; end_time: string | null; venue: string | null;
    branch: Ref | null; course: Ref | null; batch: { id: string; name: string; code: string } | null; category: Ref | null; examiner: Ref | null; pass_percent: string; total_max: string | null;
    attempt_type: string; attempt_no: number; version: number; students: number;
};
export type ExamOpts = { data: {
    can: Record<'manage' | 'settings' | 'marks' | 'review' | 'approve' | 'publish' | 'correct' | 'correct_approve' | 'export', boolean>; branches: Ref[]; courses: Ref[];
    batches: { id: string; name: string; code: string; status: string; branch_id: string | null; course_id: string | null }[];
    categories: (Ref & { defaults?: { components?: { name: string; kind?: string; max_marks: number | string }[]; pass_percent?: number | string } | null })[]; policies: { id: string; name: string; is_default: boolean }[]; examiners: Ref[]; kinds: string[];
} };
export type Report = { data: { type: string; columns: string[]; rows: Record<string, string | number | null>[]; meta: { total: number; page: number; last_page: number }; summary: Record<string, string | number | null> | null } };

type Tone = 'success' | 'warning' | 'danger' | 'neutral';
export const tone = (s: string): Tone => (['published', 'approved', 'pass', 'completed', 'present'].includes(s) ? 'success' : ['fail', 'absent', 'returned', 'cancelled'].includes(s) ? 'danger' : ['submitted', 'review', 'entry', 'in_progress', 'incomplete', 'draft'].includes(s) ? 'warning' : 'neutral');

export function ExamStatus({ s, kind }: { s: string; kind: 'st' | 'rs' | 'o' }) {
    const { t } = useApp();
    return <StatusBadge tone={tone(s)}>{t(`ex.${kind}.${s}` as MessageKey)}</StatusBadge>;
}

export const fmtTime = (e: { start_time: string | null; end_time: string | null }) => (e.start_time ? `${e.start_time}${e.end_time ? '–' + e.end_time : ''}` : '—');
export const pctText = (v: string | number | null | undefined) => (v == null || v === '' ? '—' : `${v}%`);
export const k = (s: string) => s as MessageKey;
