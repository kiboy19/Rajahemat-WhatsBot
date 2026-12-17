import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { useInboxPolling } from '../../hooks/useInboxPolling';
import { type SharedProps } from '../../types';

interface JobDetail {
    id: number;
    name: string;
    status: string;
    account_label: string;
    account_can_send: boolean;
    source_type: string;
    source_sender_label: string | null;
    source_preview: string | null;
    source_has_media: boolean;
    schedule_mode: string;
    schedule_config: Record<string, unknown> | null;
    target_contacts_count: number;
    created_at: string | null;
}

interface RunRow {
    id: number;
    session_number: number;
    status: string;
    scheduled_at: string | null;
    expires_at: string | null;
    next_dispatch_at: string | null;
    pacing_status_note: string | null;
    paused_reason: string | null;
    total_contacts: number;
    started_at: string | null;
    finished_at: string | null;
    pending_count: number;
    paused_count: number;
    submitted_count: number;
    confirmed_count: number;
    failed_count: number;
    needs_review_count: number;
    skipped_count: number;
}

interface DeliveryRow {
    id: number;
    chat_id: string;
    contact_name_snapshot: string;
    phone_snapshot: string | null;
    scheduled_at: string | null;
    status: string;
    provider_message_id: string | null;
    ack_level: number | null;
    attempt_count: number;
    submitted_at: string | null;
    confirmed_at: string | null;
    skip_or_fail_reason: string | null;
    last_error: string | null;
}

interface Props {
    job: JobDetail;
    runs: RunRow[];
    selectedRunId: number | null;
    deliveries: DeliveryRow[];
}

const RUN_STATUS_LABELS: Record<string, { label: string; cls: string }> = {
    scheduled: { label: 'Terjadwal', cls: 'bg-sky-100 text-sky-800' },
    queued: { label: 'Antre', cls: 'bg-indigo-100 text-indigo-800' },
    running: { label: 'Berjalan', cls: 'bg-emerald-100 text-emerald-800' },
    paused: { label: 'Dijeda', cls: 'bg-amber-100 text-amber-800' },
    completed: { label: 'Selesai', cls: 'bg-slate-200 text-slate-700' },
    completed_with_errors: { label: 'Selesai (Ada Error)', cls: 'bg-orange-100 text-orange-800' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-rose-100 text-rose-800' },
    expired: { label: 'Kedaluwarsa', cls: 'bg-slate-200 text-slate-600' },
};

const DELIVERY_STATUS_META: Record<string, { label: string; cls: string }> = {
    pending: { label: 'Menunggu', cls: 'bg-slate-100 text-slate-700' },
    paused: { label: 'Dijeda', cls: 'bg-amber-100 text-amber-800' },
    processing: { label: 'Mengirim', cls: 'bg-sky-100 text-sky-800' },
    submitted: { label: 'Terkirim WAHA', cls: 'bg-indigo-100 text-indigo-800' },
    confirmed: { label: 'Terkonfirmasi (✓✓)', cls: 'bg-emerald-100 text-emerald-800' },
    failed: { label: 'Gagal', cls: 'bg-rose-100 text-rose-800' },
    needs_review: { label: 'Perlu Tinjauan', cls: 'bg-orange-100 text-orange-800' },
    skipped: { label: 'Dilewati', cls: 'bg-slate-200 text-slate-600' },
};

function formatWibExact(iso: string | null): string {
    if (!iso) return '-';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '-';
    return new Intl.DateTimeFormat('id-ID', {
        timeZone: 'Asia/Jakarta',
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hourCycle: 'h23',
    }).format(d);
}

export default function ContactForwardsShow({ job, runs, selectedRunId, deliveries }: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [busy, setBusy] = useState(false);
    const [resolveNotes, setResolveNotes] = useState<Record<number, string>>({});

    const hasActivePolling = runs.some((r) => ['running', 'queued', 'scheduled'].includes(r.status));
    useInboxPolling(['job', 'runs', 'deliveries'], 5000, !hasActivePolling || busy);

    const postAction = (url: string, data?: Record<string, unknown>) => {
        router.post(url, data as never, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    };

    const selectedRun = runs.find((r) => r.id === selectedRunId) ?? null;
    const errorList = Object.values(pageErrors).filter(Boolean);

    return (
        <AppLayout title={`Forward Kontak: ${job.name}`}>
            <Head title={`Forward Kontak — ${job.name}`} />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
                <Link href="/contact-forwards?tab=jobs" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Forward Kontak
                </Link>
                <div className="flex flex-wrap gap-2">
                    {job.status === 'active' && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/contact-forwards/${job.id}/pause`)}
                            className="royale-btn-gold py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-pause" aria-hidden="true" />
                            Jeda Semua Sesi
                        </button>
                    )}
                    {job.status === 'paused' && (
                        <button
                            type="button"
                            disabled={busy || !job.account_can_send}
                            onClick={() => postAction(`/contact-forwards/${job.id}/resume`)}
                            className="royale-btn-emerald py-1.5 px-3.5 text-xs disabled:opacity-50"
                        >
                            <i className="fa-solid fa-play" aria-hidden="true" />
                            Lanjutkan Tugas
                        </button>
                    )}
                    {['active', 'paused'].includes(job.status) && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                if (window.confirm('Batalkan seluruh sesi forward kontak yang belum selesai?')) {
                                    postAction(`/contact-forwards/${job.id}/cancel`);
                                }
                            }}
                            className="royale-btn-danger py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-ban" aria-hidden="true" />
                            Batalkan Tugas
                        </button>
                    )}
                </div>
            </div>

            {errorList.length > 0 && (
                <div className="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-700">
                    {errorList.join(' · ')}
                </div>
            )}

            {/* Summary Header Card */}
            <section className="royale-card-lg p-5 mb-5 flex flex-wrap items-start justify-between gap-4 text-xs">
                <div className="space-y-1.5">
                    <div className="flex items-center gap-2 flex-wrap">
                        <span className="px-2.5 py-0.5 rounded-full bg-slate-900 text-white text-[10px] font-bold uppercase">
                            {job.status}
                        </span>
                        <span className="text-[#515678]">
                            Pengirim: <strong className="text-[#14162E]">{job.account_label}</strong>
                        </span>
                        <span className="text-[#515678]">
                            · Target: <strong>{job.target_contacts_count} kontak unik</strong> ·{' '}
                            <strong>{runs.length} sesi</strong>
                        </span>
                    </div>
                    {job.schedule_config && (
                        <div className="text-[11px] text-[#7C82A1]">
                            Sebar Acak:{' '}
                            <strong className="font-mono text-[#14162E]">
                                {String(job.schedule_config.delay_min_sec ?? 30)}–
                                {String(job.schedule_config.delay_max_sec ?? 100)} detik
                            </strong>{' '}
                            · Mode:{' '}
                            <strong>
                                {job.schedule_mode === 'multi_session_random' ? 'Multi-Sesi Acak' : '1x Kirim Acak'}
                            </strong>
                        </div>
                    )}
                </div>

                <div className="rounded-xl bg-[#F8FAFE] border border-[#E2E7F5] p-3 max-w-md w-full">
                    <div className="font-bold text-[#14162E] mb-0.5">
                        Pesan Sumber ({job.source_sender_label || job.source_type})
                    </div>
                    <div className="text-[#515678] whitespace-pre-wrap line-clamp-3">
                        {job.source_has_media ? '[Media/Banner] ' : ''}
                        {job.source_preview || '(Pesan media)'}
                    </div>
                </div>
            </section>

            {/* Sessions Table */}
            <section className="royale-card-lg overflow-x-auto mb-5">
                <div className="px-5 py-3 border-b border-[#E2E7F5] font-display font-bold text-sm text-[#14162E]">
                    Daftar Sesi Eksekusi ({runs.length})
                </div>
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-2.5">Sesi &amp; Mulai (WIB)</th>
                            <th className="px-4 py-2.5">Status &amp; Pacing</th>
                            <th className="px-4 py-2.5">Ringkasan Kontak</th>
                            <th className="px-4 py-2.5 text-right">Kontrol</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {runs.map((r) => {
                            const meta = RUN_STATUS_LABELS[r.status] ?? RUN_STATUS_LABELS.scheduled;
                            const isSelected = r.id === selectedRunId;
                            return (
                                <tr
                                    key={r.id}
                                    onClick={() =>
                                        router.get(
                                            `/contact-forwards/${job.id}`,
                                            { run_id: r.id },
                                            { preserveScroll: true, preserveState: true },
                                        )
                                    }
                                    className={`cursor-pointer transition-colors ${
                                        isSelected ? 'bg-indigo-50/70' : 'hover:bg-slate-50'
                                    }`}
                                >
                                    <td className="px-4 py-2.5 font-semibold text-slate-900">
                                        <div>Sesi #{r.session_number}</div>
                                        <div className="font-mono text-[11px] text-slate-500">
                                            {formatWibExact(r.scheduled_at)}
                                        </div>
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${meta.cls}`}>
                                            {meta.label}
                                        </span>
                                        {r.pacing_status_note && (
                                            <div className="text-[11px] text-sky-700 mt-0.5">{r.pacing_status_note}</div>
                                        )}
                                    </td>
                                    <td className="px-4 py-2.5 text-[11px] text-slate-700">
                                        ✓✓ <strong className="text-emerald-700">{r.confirmed_count}</strong> · Terkirim{' '}
                                        <strong>{r.submitted_count}</strong> · Menunggu{' '}
                                        <strong>{r.pending_count}</strong> · Gagal{' '}
                                        <strong className="text-rose-600">{r.failed_count}</strong> · Tinjau{' '}
                                        <strong className="text-orange-600">{r.needs_review_count}</strong> · Lewati{' '}
                                        <strong>{r.skipped_count}</strong>
                                    </td>
                                    <td
                                        className="px-4 py-2.5 text-right space-x-2"
                                        onClick={(e) => e.stopPropagation()}
                                    >
                                        {['scheduled', 'queued', 'running'].includes(r.status) && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/contact-forwards/runs/${r.id}/pause`)}
                                                className="text-amber-700 font-semibold hover:underline"
                                            >
                                                Jeda
                                            </button>
                                        )}
                                        {r.status === 'paused' && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/contact-forwards/runs/${r.id}/resume`)}
                                                className="text-emerald-700 font-semibold hover:underline"
                                            >
                                                Lanjut
                                            </button>
                                        )}
                                        {r.status === 'completed_with_errors' && r.failed_count > 0 && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/contact-forwards/runs/${r.id}/retry-failed`)}
                                                className="text-indigo-700 font-semibold hover:underline"
                                            >
                                                Ulangi Gagal
                                            </button>
                                        )}
                                        {['scheduled', 'queued', 'running', 'paused'].includes(r.status) && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/contact-forwards/runs/${r.id}/cancel`)}
                                                className="text-rose-600 font-semibold hover:underline"
                                            >
                                                Batal
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </section>

            {/* Per-Contact Deliveries Table with Exact HH:MM:SS */}
            <section className="royale-card-lg overflow-x-auto">
                <div className="px-5 py-3 border-b border-[#E2E7F5] font-display font-bold text-sm text-[#14162E]">
                    Log Pengiriman Per Kontak {selectedRun ? `— Sesi #${selectedRun.session_number}` : ''} (
                    {deliveries.length})
                </div>
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-2.5">#</th>
                            <th className="px-4 py-2.5">Kontak Pelanggan</th>
                            <th className="px-4 py-2.5">Jadwal Eksak (WIB)</th>
                            <th className="px-4 py-2.5">Status</th>
                            <th className="px-4 py-2.5">Waktu Kirim / Catatan</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {deliveries.map((d, idx) => {
                            const meta = DELIVERY_STATUS_META[d.status] ?? DELIVERY_STATUS_META.pending;
                            return (
                                <tr key={d.id} className="hover:bg-slate-50/70">
                                    <td className="px-4 py-2.5 text-slate-400 font-mono">{idx + 1}</td>
                                    <td className="px-4 py-2.5">
                                        <div className="font-bold text-slate-900">{d.contact_name_snapshot}</div>
                                        <div className="font-mono text-[11px] text-slate-400">
                                            {d.phone_snapshot || d.chat_id}
                                        </div>
                                    </td>
                                    <td className="px-4 py-2.5 font-mono font-semibold text-indigo-700">
                                        {formatWibExact(d.scheduled_at)}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${meta.cls}`}>
                                            {meta.label}
                                        </span>
                                    </td>
                                    <td className="px-4 py-2.5 text-slate-600">
                                        {d.submitted_at && (
                                            <div className="font-mono text-[11px] text-emerald-700">
                                                Dikirim: {formatWibExact(d.submitted_at)}
                                            </div>
                                        )}
                                        {d.last_error && (
                                            <div className="text-[11px] text-rose-600">{d.last_error}</div>
                                        )}
                                        {d.status === 'needs_review' && (
                                            <div className="mt-1.5 flex flex-wrap gap-1.5 items-center">
                                                <input
                                                    type="text"
                                                    value={resolveNotes[d.id] ?? ''}
                                                    onChange={(e) =>
                                                        setResolveNotes((prev) => ({ ...prev, [d.id]: e.target.value }))
                                                    }
                                                    placeholder="Catatan cek HP..."
                                                    className="rounded border border-slate-300 px-2 py-1 text-[11px]"
                                                />
                                                <button
                                                    type="button"
                                                    disabled={busy || !(resolveNotes[d.id] ?? '').trim()}
                                                    onClick={() =>
                                                        postAction(`/contact-forwards/deliveries/${d.id}/resolve`, {
                                                            decision: 'mark_sent',
                                                            note: resolveNotes[d.id],
                                                        })
                                                    }
                                                    className="px-2 py-1 rounded bg-emerald-600 text-white text-[10px] font-bold disabled:opacity-40"
                                                >
                                                    Tandai Terkirim
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={busy || !(resolveNotes[d.id] ?? '').trim()}
                                                    onClick={() =>
                                                        postAction(`/contact-forwards/deliveries/${d.id}/resolve`, {
                                                            decision: 'mark_failed',
                                                            note: resolveNotes[d.id],
                                                        })
                                                    }
                                                    className="px-2 py-1 rounded bg-rose-600 text-white text-[10px] font-bold disabled:opacity-40"
                                                >
                                                    Tandai Gagal
                                                </button>
                                            </div>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </section>
        </AppLayout>
    );
}
