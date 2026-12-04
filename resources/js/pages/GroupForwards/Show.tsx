import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { useInboxPolling } from '../../hooks/useInboxPolling';
import { formatWibTime, type SharedProps } from '../../types';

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
    target_groups_count: number;
    created_at: string | null;
}

interface RunRow {
    id: number;
    status: string;
    scheduled_at: string | null;
    expires_at: string | null;
    next_dispatch_at: string | null;
    pacing_status_note: string | null;
    paused_reason: string | null;
    total_groups: number;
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
    group_jid: string;
    group_subject_snapshot: string;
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

export default function GroupForwardsShow({ job, runs, selectedRunId, deliveries }: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [busy, setBusy] = useState(false);
    const [resolveNotes, setResolveNotes] = useState<Record<number, string>>({});

    const hasActivePolling = runs.some((r) => ['running', 'queued'].includes(r.status));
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
        <AppLayout title={`Forward Grup: ${job.name}`}>
            <Head title={`Forward Grup — ${job.name}`} />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
                <Link href="/group-forwards" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Forward Grup
                </Link>
                <div className="flex flex-wrap gap-2">
                    {job.status === 'active' && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/group-forwards/${job.id}/pause`)}
                            className="royale-btn-gold py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-pause" aria-hidden="true" />
                            Jeda Semua Jadwal
                        </button>
                    )}
                    {job.status === 'paused' && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/group-forwards/${job.id}/resume`)}
                            className="royale-btn-emerald py-1.5 px-3.5 text-xs"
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
                                if (window.confirm('Batalkan seluruh jadwal pada tugas forward ini?')) {
                                    postAction(`/group-forwards/${job.id}/cancel`);
                                }
                            }}
                            className="royale-btn-danger py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-ban" aria-hidden="true" />
                            Batalkan Semua
                        </button>
                    )}
                </div>
            </div>

            {errorList.length > 0 && (
                <div className="mb-4 rounded-xl bg-rose-50 border border-rose-200 p-3 text-xs text-rose-700 space-y-1">
                    {errorList.map((e, i) => (
                        <div key={i}>{e}</div>
                    ))}
                </div>
            )}

            {/* Job Summary */}
            <section className="royale-card-lg p-5 mb-5 grid grid-cols-1 lg:grid-cols-12 gap-4 text-xs">
                <div className="lg:col-span-7 space-y-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="px-2.5 py-0.5 rounded-full bg-slate-900 text-white font-semibold uppercase">
                            {job.status}
                        </span>
                        <span>
                            Pengirim: <strong>{job.account_label}</strong>
                        </span>
                        <span className="text-slate-400">·</span>
                        <span>
                            Target: <strong>{job.target_groups_count}</strong> grup · <strong>{runs.length}</strong> jadwal
                        </span>
                    </div>
                    {!job.account_can_send && (
                        <div className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-amber-800">
                            Nomor pengirim sedang tidak aktif / belum terverifikasi.
                        </div>
                    )}
                </div>
                <div className="lg:col-span-5 bg-slate-50 border border-slate-200 rounded-lg p-3">
                    <div className="font-semibold text-slate-700 mb-1">
                        Pesan Sumber ({job.source_sender_label ?? job.source_type})
                    </div>
                    <p className="text-slate-700 whitespace-pre-wrap line-clamp-4">
                        {job.source_has_media ? '[Media] ' : ''}
                        {job.source_preview || '(Pesan media tanpa teks)'}
                    </p>
                </div>
            </section>

            {/* Runs Schedule List */}
            <section className="royale-card-lg overflow-x-auto mb-5">
                <div className="px-5 py-3 border-b border-slate-200 font-semibold text-sm text-slate-900">
                    Daftar Jadwal Eksekusi ({runs.length})
                </div>
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-2.5">Jadwal (WIB)</th>
                            <th className="px-4 py-2.5">Status &amp; Pacing</th>
                            <th className="px-4 py-2.5">Ringkasan Grup</th>
                            <th className="px-4 py-2.5 text-right">Kontrol</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {runs.map((r) => {
                            const badge = RUN_STATUS_LABELS[r.status] ?? { label: r.status, cls: 'bg-slate-100 text-slate-700' };
                            const isSelected = r.id === selectedRunId;
                            return (
                                <tr
                                    key={r.id}
                                    onClick={() => router.get(`/group-forwards/${job.id}`, { run_id: r.id }, { preserveState: true, replace: true })}
                                    className={`cursor-pointer ${isSelected ? 'bg-emerald-50/50' : 'hover:bg-slate-50'}`}
                                >
                                    <td className="px-4 py-2.5 whitespace-nowrap font-medium text-slate-900">
                                        {r.scheduled_at ? formatWibTime(r.scheduled_at) : 'Langsung (Sekarang)'}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}>
                                            {badge.label}
                                        </span>
                                        {r.pacing_status_note && (
                                            <div className="text-[11px] text-sky-700 mt-0.5">{r.pacing_status_note}</div>
                                        )}
                                        {r.paused_reason && r.status === 'paused' && (
                                            <div className="text-[11px] text-amber-800 mt-0.5">Alasan: {r.paused_reason}</div>
                                        )}
                                    </td>
                                    <td className="px-4 py-2.5 text-slate-600">
                                        ✓✓ <strong>{r.confirmed_count}</strong> · Terkirim <strong>{r.submitted_count}</strong> · Menunggu{' '}
                                        <strong>{r.pending_count}</strong>
                                        {r.paused_count > 0 && (
                                            <>
                                                {' '}
                                                · Dijeda <strong className="text-amber-700">{r.paused_count}</strong>
                                            </>
                                        )}{' '}
                                        · Gagal <strong className="text-rose-600">{r.failed_count}</strong> · Tinjau{' '}
                                        <strong className="text-orange-600">{r.needs_review_count}</strong> · Lewati{' '}
                                        <strong>{r.skipped_count}</strong>
                                    </td>
                                    <td
                                        className="px-4 py-2.5 text-right space-x-2 whitespace-nowrap"
                                        onClick={(e) => e.stopPropagation()}
                                    >
                                        {['scheduled', 'queued', 'running'].includes(r.status) && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/group-forwards/${job.id}/runs/${r.id}/pause`)}
                                                className="text-amber-700 hover:underline"
                                            >
                                                Jeda
                                            </button>
                                        )}
                                        {r.status === 'paused' && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/group-forwards/${job.id}/runs/${r.id}/resume`)}
                                                className="text-emerald-700 font-medium hover:underline"
                                            >
                                                Lanjutkan
                                            </button>
                                        )}
                                        {r.status === 'completed_with_errors' && r.failed_count > 0 && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/group-forwards/${job.id}/runs/${r.id}/retry-failed`)}
                                                className="text-sky-700 font-medium hover:underline"
                                            >
                                                Ulangi Gagal
                                            </button>
                                        )}
                                        {['scheduled', 'queued', 'running', 'paused'].includes(r.status) && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => postAction(`/group-forwards/${job.id}/runs/${r.id}/cancel`)}
                                                className="text-rose-600 hover:underline"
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

            {/* Selected Run Deliveries */}
            {selectedRun && (
                <section className="royale-card-lg overflow-x-auto">
                    <div className="px-5 py-3 border-b border-slate-200 flex items-center justify-between">
                        <h3 className="text-sm font-semibold text-slate-900">
                            Log Pengiriman Per Grup — Jadwal{' '}
                            {selectedRun.scheduled_at ? formatWibTime(selectedRun.scheduled_at) : 'Langsung'}
                        </h3>
                        <span className="text-xs text-slate-500">{deliveries.length} grup</span>
                    </div>
                    <table className="w-full text-left text-xs">
                        <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                            <tr>
                                <th className="px-4 py-2.5">Grup Tujuan</th>
                                <th className="px-4 py-2.5">Status</th>
                                <th className="px-4 py-2.5">Waktu Kirim (WIB)</th>
                                <th className="px-4 py-2.5">Catatan / Aksi Tinjauan</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {deliveries.length === 0 ? (
                                <tr>
                                    <td colSpan={4} className="px-4 py-6 text-center text-slate-400">
                                        Daftar grup akan dimuat otomatis saat jadwal ini mulai masuk antrean.
                                    </td>
                                </tr>
                            ) : (
                                deliveries.map((d) => {
                                    const meta = DELIVERY_STATUS_META[d.status] ?? DELIVERY_STATUS_META.pending;
                                    return (
                                        <tr key={d.id}>
                                            <td className="px-4 py-2.5">
                                                <div className="font-medium text-slate-900">{d.group_subject_snapshot}</div>
                                                <div className="font-mono text-[10px] text-slate-400">{d.group_jid}</div>
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${meta.cls}`}>
                                                    {meta.label}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-slate-600">{formatWibTime(d.submitted_at)}</td>
                                            <td className="px-4 py-2.5">
                                                {d.skip_or_fail_reason && (
                                                    <div className="text-[11px] text-slate-600">
                                                        Kode: <code className="font-mono">{d.skip_or_fail_reason}</code>
                                                    </div>
                                                )}
                                                {d.last_error && <div className="text-[11px] text-rose-600">{d.last_error}</div>}
                                                {d.status === 'needs_review' && (
                                                    <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                                                        <input
                                                            type="text"
                                                            value={resolveNotes[d.id] ?? ''}
                                                            onChange={(e) =>
                                                                setResolveNotes({ ...resolveNotes, [d.id]: e.target.value })
                                                            }
                                                            placeholder="Catatan pengecekan WA..."
                                                            className="rounded border border-slate-300 px-2 py-1 text-[11px] w-48"
                                                        />
                                                        <button
                                                            type="button"
                                                            disabled={busy || !(resolveNotes[d.id] ?? '').trim()}
                                                            onClick={() =>
                                                                postAction(`/group-forwards/${job.id}/deliveries/${d.id}/resolve`, {
                                                                    decision: 'mark_sent',
                                                                    note: resolveNotes[d.id],
                                                                })
                                                            }
                                                            className="px-2 py-1 rounded bg-emerald-600 text-white text-[11px] disabled:opacity-40"
                                                        >
                                                            Tandai Terkirim
                                                        </button>
                                                        <button
                                                            type="button"
                                                            disabled={busy || !(resolveNotes[d.id] ?? '').trim()}
                                                            onClick={() =>
                                                                postAction(`/group-forwards/${job.id}/deliveries/${d.id}/resolve`, {
                                                                    decision: 'mark_failed',
                                                                    note: resolveNotes[d.id],
                                                                })
                                                            }
                                                            className="px-2 py-1 rounded bg-rose-600 text-white text-[11px] disabled:opacity-40"
                                                        >
                                                            Tandai Gagal
                                                        </button>
                                                    </div>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </section>
            )}
        </AppLayout>
    );
}
