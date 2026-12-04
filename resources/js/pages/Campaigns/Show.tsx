import { useState, type FormEvent } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { useInboxPolling } from '../../hooks/useInboxPolling';
import { formatWibTime, type SharedProps } from '../../types';

interface CampaignDetail {
    id: number;
    name: string;
    status: string;
    content_type: 'text' | 'image';
    body_snapshot: string | null;
    media_url: string | null;
    account_label: string;
    account_can_send: boolean;
    total_recipients: number;
    scheduled_at: string | null;
    expires_at: string | null;
    confirmed_at: string | null;
    started_at: string | null;
    next_dispatch_at: string | null;
    finished_at: string | null;
    paused_reason: string | null;
    pacing_status_note: string | null;
}

interface RecipientRow {
    id: number;
    contact_id: number;
    contact_name: string;
    phone_e164: string | null;
    target_chat_id_snapshot: string;
    status: string;
    skip_or_fail_reason: string | null;
    provider_message_id: string | null;
    ack_level: number | null;
    attempt_count: number;
    claimed_at: string | null;
    submitted_at: string | null;
    confirmed_at: string | null;
    last_error: string | null;
}

interface ShowCampaignProps {
    campaign: CampaignDetail;
    statusCounts: Record<string, number>;
    recipients: RecipientRow[];
    statusFilter: string;
}

const CAMPAIGN_STATUS_LABELS: Record<string, string> = {
    draft: 'Draf',
    scheduled: 'Terjadwal',
    queued: 'Antre',
    running: 'Sedang Berjalan',
    paused: 'Dijeda',
    completed: 'Selesai',
    completed_with_errors: 'Selesai (Ada Error)',
    cancelled: 'Dibatalkan',
    expired: 'Kedaluwarsa',
};

const RECIPIENT_STATUS_META: Record<string, { label: string; cls: string }> = {
    pending: { label: 'Menunggu', cls: 'bg-slate-100 text-slate-700' },
    paused: { label: 'Dijeda', cls: 'bg-amber-100 text-amber-800' },
    processing: { label: 'Mengirim', cls: 'bg-sky-100 text-sky-800' },
    submitted: { label: 'Terkirim WAHA', cls: 'bg-indigo-100 text-indigo-800' },
    confirmed: { label: 'Terkonfirmasi (✓✓)', cls: 'bg-emerald-100 text-emerald-800' },
    failed: { label: 'Gagal', cls: 'bg-rose-100 text-rose-800' },
    needs_review: { label: 'Perlu Tinjauan', cls: 'bg-orange-100 text-orange-800' },
    skipped_or_cancelled: { label: 'Dilewati/Batal', cls: 'bg-slate-200 text-slate-600' },
};

export default function CampaignsShow({
    campaign,
    statusCounts,
    recipients,
    statusFilter,
}: ShowCampaignProps) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [resolveNotes, setResolveNotes] = useState<Record<number, string>>({});
    const [retryExpiresWib, setRetryExpiresWib] = useState('');
    const [confirmSendMode, setConfirmSendMode] = useState<'now' | 'scheduled'>('now');
    const [confirmScheduledWib, setConfirmScheduledWib] = useState('');
    const [confirmExpiresWib, setConfirmExpiresWib] = useState('');
    const [busy, setBusy] = useState(false);

    const postAction = (url: string, data?: Record<string, unknown>) => {
        router.post(url, data as never, {
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    };

    const shouldPoll = ['running', 'queued'].includes(campaign.status);
    useInboxPolling(['campaign', 'statusCounts', 'recipients'], 5000, !shouldPoll || busy);

    const filterByStatus = (st: string) => {
        router.get(
            `/campaigns/${campaign.id}`,
            { status: st || undefined },
            { preserveState: true, replace: true },
        );
    };

    const submitDraftConfirm = (e: FormEvent) => {
        e.preventDefault();
        postAction(`/campaigns/${campaign.id}/confirm`, {
            send_mode: confirmSendMode,
            scheduled_at_wib: confirmScheduledWib || null,
            expires_at_wib: confirmExpiresWib || null,
        });
    };

    const handleManualResolve = (recipientId: number, decision: 'mark_sent' | 'retry') => {
        const note = (resolveNotes[recipientId] ?? '').trim();
        if (!note) {
            window.alert('Catatan audit wajib diisi sebelum menyelesaikan status Perlu Tinjauan.');
            return;
        }
        postAction(`/campaigns/${campaign.id}/recipients/${recipientId}/resolve`, {
            decision,
            note,
        });
    };

    const errorList = Object.values(pageErrors).filter(Boolean);

    return (
        <AppLayout title={`Kampanye: ${campaign.name}`}>
            <Head title={`Kampanye — ${campaign.name}`} />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
                <Link href="/campaigns" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Daftar Kampanye
                </Link>
                <div className="flex flex-wrap items-center gap-2">
                    {['queued', 'running'].includes(campaign.status) && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/campaigns/${campaign.id}/pause`)}
                            className="royale-btn-gold py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-pause" aria-hidden="true" />
                            Jeda Kampanye
                        </button>
                    )}
                    {campaign.status === 'paused' && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/campaigns/${campaign.id}/resume`)}
                            className="royale-btn-emerald py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-play" aria-hidden="true" />
                            Lanjutkan Kampanye
                        </button>
                    )}
                    {['draft', 'scheduled', 'queued', 'running', 'paused'].includes(campaign.status) && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                if (window.confirm('Batalkan kampanye ini? Penerima yang belum terkirim akan dibatalkan.')) {
                                    postAction(`/campaigns/${campaign.id}/cancel`);
                                }
                            }}
                            className="royale-btn-danger py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-ban" aria-hidden="true" />
                            Batalkan Kampanye
                        </button>
                    )}
                </div>
            </div>

            {errorList.length > 0 && (
                <div className="mb-4 rounded-xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-700 space-y-1">
                    {errorList.map((err, idx) => (
                        <div key={idx}>{err}</div>
                    ))}
                </div>
            )}

            {/* Campaign Header & Snapshot */}
            <section className="royale-card-lg p-5 mb-5 grid grid-cols-1 lg:grid-cols-12 gap-4">
                <div className="lg:col-span-7 space-y-2 text-xs">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="px-2.5 py-0.5 rounded-full bg-slate-900 text-white font-semibold">
                            {CAMPAIGN_STATUS_LABELS[campaign.status] ?? campaign.status}
                        </span>
                        <span className="text-slate-600">
                            Pengirim: <strong>{campaign.account_label}</strong>
                        </span>
                        <span className="text-slate-400">·</span>
                        <span className="text-slate-600">
                            Total Snapshot: <strong>{campaign.total_recipients}</strong> penerima
                        </span>
                    </div>
                    {!campaign.account_can_send && ['scheduled', 'queued', 'paused'].includes(campaign.status) && (
                        <div className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-amber-800">
                            Nomor pengirim belum siap kirim (pastikan sesi <strong>Working</strong> &amp; terverifikasi) agar kampanye dapat berjalan.
                        </div>
                    )}
                    {campaign.status === 'running' && (campaign.pacing_status_note || campaign.next_dispatch_at) && (
                        <div className="rounded-lg bg-sky-50 border border-sky-200 px-3 py-2 text-sky-900">
                            <strong>Status Pacing:</strong> {campaign.pacing_status_note ?? 'Menunggu jadwal pengiriman berikutnya.'}
                            {campaign.next_dispatch_at && (
                                <span className="ml-1 text-sky-700">
                                    (Lanjut: {formatWibTime(campaign.next_dispatch_at)} WIB)
                                </span>
                            )}
                        </div>
                    )}
                    {campaign.paused_reason && campaign.status === 'paused' && (
                        <div className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-amber-800 space-y-0.5">
                            <div>
                                Alasan jeda: <strong>{campaign.paused_reason}</strong>
                            </div>
                            {campaign.pacing_status_note && (
                                <div className="text-[11px] text-amber-900">{campaign.pacing_status_note}</div>
                            )}
                        </div>
                    )}
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-2 text-[11px] text-slate-600">
                        <div>
                            <div className="text-slate-400">Jadwal (WIB)</div>
                            <div className="font-medium">{campaign.scheduled_at ? formatWibTime(campaign.scheduled_at) : 'Langsung'}</div>
                        </div>
                        <div>
                            <div className="text-slate-400">Kedaluwarsa (WIB)</div>
                            <div className="font-medium">{formatWibTime(campaign.expires_at)}</div>
                        </div>
                        <div>
                            <div className="text-slate-400">Mulai (WIB)</div>
                            <div className="font-medium">{formatWibTime(campaign.started_at)}</div>
                        </div>
                        <div>
                            <div className="text-slate-400">Selesai (WIB)</div>
                            <div className="font-medium">{formatWibTime(campaign.finished_at)}</div>
                        </div>
                    </div>
                </div>

                <div className="lg:col-span-5 bg-slate-50 rounded-lg border border-slate-200 p-3 text-xs space-y-2">
                    <div className="font-semibold text-slate-700">Konten Snapshot Imutabel</div>
                    {campaign.media_url && (
                        <img
                            src={campaign.media_url}
                            alt="Media kampanye"
                            className="max-h-32 rounded border border-slate-200 object-contain"
                        />
                    )}
                    <p className="whitespace-pre-wrap text-slate-800">{campaign.body_snapshot || '(Tanpa teks)'}</p>
                </div>
            </section>

            {/* Draft confirmation panel */}
            {campaign.status === 'draft' && (
                <form onSubmit={submitDraftConfirm} className="bg-white rounded-xl border border-emerald-200 p-5 mb-5 space-y-3">
                    <h2 className="text-sm font-semibold text-slate-900">Konfirmasi Draf & Bekukan Penerima</h2>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                        <div>
                            <label className="block text-slate-600 mb-1">Mode Kirim</label>
                            <select
                                value={confirmSendMode}
                                onChange={(e) => setConfirmSendMode(e.target.value as 'now' | 'scheduled')}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                            >
                                <option value="now">Kirim Sekarang</option>
                                <option value="scheduled">Jadwalkan (WIB)</option>
                            </select>
                        </div>
                        {confirmSendMode === 'scheduled' && (
                            <div>
                                <label className="block text-slate-600 mb-1">Waktu Jadwal (WIB)</label>
                                <input
                                    type="datetime-local"
                                    required
                                    value={confirmScheduledWib}
                                    onChange={(e) => setConfirmScheduledWib(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2"
                                />
                            </div>
                        )}
                        <div>
                            <label className="block text-slate-600 mb-1">Kedaluwarsa WIB (Opsional, default +24 jam)</label>
                            <input
                                type="datetime-local"
                                value={confirmExpiresWib}
                                onChange={(e) => setConfirmExpiresWib(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                            />
                        </div>
                    </div>
                    <button
                        type="submit"
                        className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700"
                    >
                        Konfirmasi Snapshot Sekarang
                    </button>
                </form>
            )}

            {/* Selective retry for completed_with_errors */}
            {campaign.status === 'completed_with_errors' && (statusCounts.failed ?? 0) > 0 && (
                <div className="bg-rose-50 border border-rose-200 rounded-xl p-4 mb-5 flex flex-wrap items-end justify-between gap-3 text-xs">
                    <div>
                        <div className="font-semibold text-rose-900">
                            Terdapat {statusCounts.failed} penerima Gagal (pasti belum terkirim)
                        </div>
                        <p className="text-rose-700 mt-0.5">
                            Ulangi selektif hanya mereset penerima berstatus <strong>Gagal</strong> — penerima{' '}
                            <strong>Perlu Tinjauan</strong> tetap aman untuk direkonsiliasi terpisah.
                        </p>
                    </div>
                    <div className="flex items-end gap-2">
                        <div>
                            <label className="block text-[11px] text-rose-800 mb-1">Perpanjang expires_at WIB (jika perlu)</label>
                            <input
                                type="datetime-local"
                                value={retryExpiresWib}
                                onChange={(e) => setRetryExpiresWib(e.target.value)}
                                className="rounded-lg border border-rose-300 bg-white px-2.5 py-1.5 text-xs"
                            />
                        </div>
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() =>
                                postAction(`/campaigns/${campaign.id}/retry-failed`, {
                                    expires_at_wib: retryExpiresWib || null,
                                })
                            }
                            className="px-3.5 py-2 rounded-lg bg-rose-600 text-white font-semibold hover:bg-rose-700 disabled:opacity-50"
                        >
                            Ulangi Penerima Gagal
                        </button>
                    </div>
                </div>
            )}

            {/* 8-Status Counters */}
            <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-2 mb-5">
                {Object.entries(RECIPIENT_STATUS_META).map(([key, meta]) => {
                    const active = statusFilter === key;
                    return (
                        <button
                            key={key}
                            type="button"
                            onClick={() => filterByStatus(active ? '' : key)}
                            className={`rounded-xl border p-3 text-left transition-colors ${
                                active
                                    ? 'border-emerald-600 ring-2 ring-emerald-200 bg-white'
                                    : 'border-slate-200 bg-white hover:bg-slate-50'
                            }`}
                        >
                            <div className="text-[11px] text-slate-500">{meta.label}</div>
                            <div className="text-lg font-bold text-slate-900 mt-0.5">{statusCounts[key] ?? 0}</div>
                        </button>
                    );
                })}
            </div>

            {/* Recipients Table + needs_review Reconciliation */}
            <div className="royale-card-lg overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-3">Penerima</th>
                            <th className="px-4 py-3">Status</th>
                            <th className="px-4 py-3">Detail / Error</th>
                            <th className="px-4 py-3">Waktu (WIB)</th>
                            <th className="px-4 py-3 text-right">Rekonsiliasi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {recipients.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="px-4 py-8 text-center text-slate-400">
                                    Tidak ada penerima untuk filter ini.
                                </td>
                            </tr>
                        ) : (
                            recipients.map((r) => {
                                const meta = RECIPIENT_STATUS_META[r.status] ?? {
                                    label: r.status,
                                    cls: 'bg-slate-100 text-slate-700',
                                };
                                return (
                                    <tr key={r.id} className="align-top">
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-slate-900">{r.contact_name}</div>
                                            <div className="font-mono text-[11px] text-slate-500">{r.target_chat_id_snapshot}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${meta.cls}`}>
                                                {meta.label}
                                            </span>
                                            <div className="text-[10px] text-slate-400 mt-0.5">Percobaan: {r.attempt_count}</div>
                                        </td>
                                        <td className="px-4 py-3 text-slate-600 max-w-xs">
                                            {r.skip_or_fail_reason && (
                                                <div className="font-mono text-[11px] text-slate-700">{r.skip_or_fail_reason}</div>
                                            )}
                                            {r.last_error && <div className="text-rose-600 text-[11px]">{r.last_error}</div>}
                                            {r.provider_message_id && (
                                                <div className="font-mono text-[10px] text-slate-400 truncate">
                                                    ID: {r.provider_message_id}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-[11px] text-slate-500 whitespace-nowrap">
                                            {r.confirmed_at
                                                ? `Konfirmasi: ${formatWibTime(r.confirmed_at)}`
                                                : r.submitted_at
                                                  ? `Kirim: ${formatWibTime(r.submitted_at)}`
                                                  : r.claimed_at
                                                    ? `Klaim: ${formatWibTime(r.claimed_at)}`
                                                    : '-'}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            {r.status === 'needs_review' ? (
                                                <div className="space-y-1.5 text-left max-w-xs ml-auto">
                                                    <button
                                                        type="button"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            postAction(`/campaigns/${campaign.id}/recipients/${r.id}/check-waha`)
                                                        }
                                                        className="w-full px-2.5 py-1 rounded bg-sky-600 text-white text-[11px] font-semibold hover:bg-sky-700 disabled:opacity-50"
                                                    >
                                                        Cek Status di WAHA
                                                    </button>
                                                    <input
                                                        type="text"
                                                        value={resolveNotes[r.id] ?? ''}
                                                        onChange={(e) =>
                                                            setResolveNotes({ ...resolveNotes, [r.id]: e.target.value })
                                                        }
                                                        placeholder="Catatan audit wajib (hasil cek HP CS)..."
                                                        className="w-full rounded border border-slate-300 px-2 py-1 text-[11px]"
                                                    />
                                                    <div className="flex gap-1.5">
                                                        <button
                                                            type="button"
                                                            disabled={busy}
                                                            onClick={() => handleManualResolve(r.id, 'mark_sent')}
                                                            className="flex-1 px-2 py-1 rounded bg-emerald-600 text-white text-[11px] font-medium hover:bg-emerald-700 disabled:opacity-50"
                                                        >
                                                            Tandai Terkirim
                                                        </button>
                                                        {!['cancelled', 'expired'].includes(campaign.status) && (
                                                            <button
                                                                type="button"
                                                                disabled={busy}
                                                                onClick={() => handleManualResolve(r.id, 'retry')}
                                                                className="flex-1 px-2 py-1 rounded bg-amber-600 text-white text-[11px] font-medium hover:bg-amber-700 disabled:opacity-50"
                                                            >
                                                                Ulangi Kirim
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>
                                            ) : (
                                                <span className="text-slate-300">-</span>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
