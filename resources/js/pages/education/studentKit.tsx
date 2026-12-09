import { Button } from '@/components/ui';
import { basePath } from '@/lib/api';
import { useApp } from '@/state/AppContext';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Dialog } from '../accounts/shared';
import type { Ref } from './kit';

export type StudentRow = {
    id: string; student_code: string; name: string; name_bn: string | null; mobile: string; status: string; admission_date: string; course: Ref | null; batch: Ref | null; source: Ref | null;
    fee: string; paid: string; due: string; next_payment_date: string | null; has_photo: boolean;
};
export type StudentDetail = StudentRow & {
    company: string; branch: Ref | null; father_name: string | null; mother_name: string | null; address: string | null; date_of_birth: string | null; gender: string | null; religion: string | null; guardian_mobile: string | null;
    email: string | null; education: string | null; st_batch: string | null; lead: { id: string; lead_no: string } | null; invoice: { id: string; number: string } | null;
    payments: { id: string; paid_on: string; amount: string; method: string | null; note: string | null }[];
};

export const photoUrl = (id: string) => `${basePath()}/api/v1/education/students/${id}/photo`;

/** Photo box: choose a file or take a picture with the device camera (opened only when the user presses the button). */
export function PhotoPicker({ file, onChange, existing }: { file: File | null; onChange: (f: File | null) => void; existing?: string }) {
    const { t, toast } = useApp();
    const input = useRef<HTMLInputElement>(null);
    const video = useRef<HTMLVideoElement>(null);
    const stream = useRef<MediaStream | null>(null);
    const [cam, setCam] = useState(false);
    const preview = useMemo(() => (file ? URL.createObjectURL(file) : existing ?? ''), [file, existing]);
    useEffect(() => () => { if (file && preview) URL.revokeObjectURL(preview); }, [file, preview]);

    const stop = () => { stream.current?.getTracks().forEach((x) => x.stop()); stream.current = null; };
    const closeCam = () => { stop(); setCam(false); };
    useEffect(() => stop, []);
    const openCam = async () => {
        try {
            const s = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false });
            stream.current = s; setCam(true);
            setTimeout(() => { if (video.current) { video.current.srcObject = s; void video.current.play(); } }, 50);
        } catch { toast('error', t('adm.cameraError')); }
    };
    const snap = () => {
        const v = video.current; if (!v || !v.videoWidth) return;
        const w = Math.min(800, v.videoWidth); const h = Math.round((v.videoHeight / v.videoWidth) * w);
        const c = document.createElement('canvas'); c.width = w; c.height = h;
        c.getContext('2d')?.drawImage(v, 0, 0, w, h);
        c.toBlob((b) => { if (b) { onChange(new File([b], `photo-${Date.now()}.jpg`, { type: 'image/jpeg' })); closeCam(); } }, 'image/jpeg', 0.9);
    };

    return (
        <div className="flex items-center gap-3" data-testid="photo-picker">
            <div className="flex h-20 w-20 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-border bg-surface-2 text-xs text-muted">
                {preview ? <img src={preview} alt="" className="h-full w-full object-cover" data-testid="photo-preview" /> : t('stu.noPhoto')}
            </div>
            <div className="flex flex-wrap gap-2">
                <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" data-testid="photo-file" onChange={(e) => onChange(e.target.files?.[0] ?? null)} />
                <Button type="button" variant="secondary" onClick={() => input.current?.click()}>{t('adm.choose')}</Button>
                <Button type="button" variant="secondary" onClick={() => void openCam()} data-testid="photo-camera">{t('adm.camera')}</Button>
                {file && <Button type="button" variant="secondary" onClick={() => onChange(null)}>{t('adm.remove')}</Button>}
            </div>
            <Dialog open={cam} title={t('adm.camera')} onClose={closeCam}>
                <video ref={video} playsInline muted className="w-full rounded-lg bg-black" data-testid="photo-video" />
                <div className="mt-3 flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={closeCam}>{t('adm.retake')}</Button>
                    <Button type="button" onClick={snap} data-testid="photo-snap">{t('adm.capture')}</Button>
                </div>
            </Dialog>
        </div>
    );
}
