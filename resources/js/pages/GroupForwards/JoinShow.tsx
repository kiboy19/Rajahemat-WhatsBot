import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { useInboxPolling } from '../../hooks/useInboxPolling';
import { formatWibTime, type SharedProps } from '../../types';

interface BatchDetail {
    id: number;
    name: string;
    status: string;
    account_label: string;
    account_can_send: boolean;
    auto_tags: string[];
    delay_min_sec: number;
    delay_max_sec: number;
    batch_size: number;
    batch_cooldown_min_sec: number;
    batch_cooldown_max_sec: number;
    total_links: number;
    next_dispatch_at: string | null;
    status_note: string | null;
    paused_reason: string | null;
    started_at: string | null;
    finished_at: string | null;
    created_at: string | null;
}

interface JoinItemRow {
    id: number;
    invite_code: string;
    invite_url: string;
    status: string;
    joined_group_jid: string | null;
    group_subject: string | null;
    attempt_count: number;
    processed_at: string | null;
    error_message: string | null;
}

interface Props {
    batch: BatchDetail;
    counts: {
        pending: number;
        paused: number;
        joined: number;
        pending_approval: number;
        already_member: number;
        invalid_or_expired: number;
        failed: number;
        cancelled: number;
    };
    items: JoinItemRow[];
}

const ITEM_STATUS_META: Record<string, { label: string; cls: string; icon: string }> = {
    pending: { label: 'Menunggu', cls: 'bg-slate-100 text-slate-700', icon: 'fa-regular fa-clock' },
    processing: { label: 'Memproses...', cls: 'bg-indigo-100 text-indigo-800', icon: 'fa-solid fa-spinner fa-spin' },
    paused: { label: 'Dijeda', cls: 'bg-amber-50 text-amber-800', icon: 'fa-solid fa-pause' },
    joined: { label: 'Berhasil Join', cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200', icon: 'fa-solid fa-circle-check' },
    pending_approval: { label: 'Menunggu Admin Grup', cls: 'bg-sky-50 text-sky-800 border border-sky-200', icon: 'fa-solid fa-user-clock' },
    already_member: { label: 'Sudah Bergabung', cls: 'bg-indigo-50 text-indigo-700', icon: 'fa-solid fa-check-double' },
    invalid_or_expired: { label: 'Link Tidak Valid / Penuh', cls: 'bg-amber-50 text-amber-900', icon: 'fa-solid fa-link-slash' },
    failed: { label: 'Gagal', cls: 'bg-rose-50 text-rose-700', icon: 'fa-solid fa-circle-xmark' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-slate-100 text-slate-500', icon: 'fa-solid fa-ban' },
};

export default function GroupForwardsJoinShow({ batch, counts, items }: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [busy, setBusy] = useState(false);

    const shouldPoll = ['queued', 'running'].includes(batch.status);
    useInboxPolling(['batch', 'counts', 'items'], 5000, !shouldPoll || busy);

    const postAction = (url: string) => {
        router.post(url, {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    };

    const errorList = Object.values(pageErrors).filter(Boolean);

    return (
        <AppLayout
            title={`Auto Join Grup: ${batch.name}`}
            subtitle={`Nomor pengirim: ${batch.account_label} · Total ${batch.total_links} link grup unik`}
        >
            <Head title={`Auto Join — ${batch.name}`} />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 text-xs">
                <Link href="/group-forwards/join" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Daftar Auto Join
                </Link>
                <div className="flex flex-wrap gap-2">
                    {['queued', 'running'].includes(batch.status) && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/group-forwards/join/${batch.id}/pause`)}
                            className="royale-btn-gold py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-pause" aria-hidden="true" />
                            Jeda Antrean
                        </button>
                    )}
                    {batch.status === 'paused' && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/group-forwards/join/${batch.id}/resume`)}
                            className="royale-btn-emerald py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-play" aria-hidden="true" />
                            Lanjutkan
                        </button>
                    )}
                    {['completed_with_errors', 'paused'].includes(batch.status) && counts.failed > 0 && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => postAction(`/group-forwards/join/${batch.id}/retry-failed`)}
                            className="royale-btn-primary py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-rotate-right" aria-hidden="true" />
                            Ulangi {counts.failed} Link Gagal
                        </button>
                    )}
                    {['queued', 'running', 'paused'].includes(batch.status) && (
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => {
                                if (window.confirm('Batalkan seluruh sisa antrean Auto Join ini?')) {
                                    postAction(`/group-forwards/join/${batch.id}/cancel`);
                                }
                            }}
                            className="royale-btn-danger py-1.5 px-3.5 text-xs"
                        >
                            <i className="fa-solid fa-ban" aria-hidden="true" />
                            Batalkan
                        </button>
                    )}
                </div>
            </div>

            {errorList.length > 0 && (
                <div className="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-3.5 text-xs text-rose-700 space-y-1">
                    {errorList.map((e, i) => (
                        <div key={i}>{e}</div>
                    ))}
                </div>
            )}

            {/* Status / Cooldown / Pause Banner */}
            {(batch.status_note || batch.paused_reason) && (
                <div
                    className={`mb-5 rounded-2xl border p-4 text-xs flex items-start gap-3 ${
                        batch.status === 'paused'
                            ? 'bg-amber-50 border-amber-200 text-amber-900'
                            : 'bg-indigo-50 border-indigo-200 text-indigo-950'
                    }`}
                >
                    <i
                        className={
                            batch.status === 'paused'
                                ? 'fa-solid fa-pause text-amber-600 mt-0.5 text-sm'
                                : 'fa-solid fa-hourglass-half text-indigo-600 mt-0.5 text-sm'
                        }
                        aria-hidden="true"
                    />
                    <div className="space-y-0.5">
                        {batch.status_note && <div className="font-semibold">{batch.status_note}</div>}
                        {batch.paused_reason && (
                            <div className="text-[11px] opacity-80">Alasan jeda: {batch.paused_reason}</div>
                        )}
                        {batch.next_dispatch_at && batch.status === 'running' && (
                            <div className="text-[11px] opacity-80">
                                Eksekusi berikutnya: {formatWibTime(batch.next_dispatch_at)} WIB
                            </div>
                        )}
                    </div>
                </div>
            )}

            {/* KPI Summary Cards */}
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-5">
                <div className="royale-card p-3.5">
                    <div className="text-[11px] text-[#7C82A1]">Berhasil Join</div>
                    <div className="font-display text-2xl font-extrabold text-emerald-700 mt-1">{counts.joined}</div>
                </div>
                <div className="royale-card p-3.5">
                    <div className="text-[11px] text-[#7C82A1]">Approval Admin</div>
                    <div className="font-display text-2xl font-extrabold text-sky-700 mt-1">
                        {counts.pending_approval}
                    </div>
                </div>
                <div className="royale-card p-3.5">
                    <div className="text-[11px] text-[#7C82A1]">Sudah Member</div>
                    <div className="font-display text-2xl font-extrabold text-indigo-700 mt-1">
                        {counts.already_member}
                    </div>
                </div>
                <div className="royale-card p-3.5">
                    <div className="text-[11px] text-[#7C82A1]">Menunggu / Dijeda</div>
                    <div className="font-display text-2xl font-extrabold text-[#14162E] mt-1">
                        {counts.pending + counts.paused}
                    </div>
                </div>
                <div className="royale-card p-3.5">
                    <div className="text-[11px] text-[#7C82A1]">Invalid / Penuh</div>
                    <div className="font-display text-2xl font-extrabold text-amber-700 mt-1">
                        {counts.invalid_or_expired}
                    </div>
                </div>
                <div className="royale-card p-3.5">
                    <div className="text-[11px] text-[#7C82A1]">Gagal</div>
                    <div className="font-display text-2xl font-extrabold text-rose-600 mt-1">{counts.failed}</div>
                </div>
            </div>

            {/* Metadata strip */}
            <div className="royale-card p-4 mb-5 flex flex-wrap items-center justify-between gap-3 text-xs text-[#515678]">
                <div className="flex flex-wrap items-center gap-3">
                    <span>
                        <i className="fa-solid fa-gauge-high text-indigo-500 mr-1" aria-hidden="true" />
                        Jeda: <strong>{batch.delay_min_sec}–{batch.delay_max_sec} dtk</strong>
                    </span>
                    <span>
                        <i className="fa-solid fa-mug-hot text-amber-500 mr-1" aria-hidden="true" />
                        Istirahat:{' '}
                        <strong>
                            {Math.round(batch.batch_cooldown_min_sec / 60)}–
                            {Math.round(batch.batch_cooldown_max_sec / 60)} mnt
                        </strong>{' '}
                        / {batch.batch_size} grup
                    </span>
                    {batch.auto_tags.length > 0 && (
                        <span>
                            <i className="fa-solid fa-tags text-indigo-500 mr-1" aria-hidden="true" />
                            Auto Label:{' '}
                            <strong className="text-indigo-700">
                                {batch.auto_tags.map((t) => `#${t}`).join(' ')}
                            </strong>
                        </span>
                    )}
                </div>
                <Link href="/group-forwards" className="text-indigo-700 font-semibold hover:underline">
                    Lihat Daftar Grup Tersimpan <i className="fa-solid fa-arrow-right" aria-hidden="true" />
                </Link>
            </div>

            {/* Per-Link Items Table */}
            <section className="royale-card-lg overflow-x-auto">
                <div className="px-5 py-3.5 border-b border-[#E2E7F5] flex items-center justify-between">
                    <h2 className="font-display text-sm font-bold text-[#14162E]">
                        Log Per Link Undangan ({items.length})
                    </h2>
                    {shouldPoll && (
                        <span className="royale-badge bg-emerald-50 text-emerald-700">
                            <i className="fa-solid fa-circle-dot" aria-hidden="true" />
                            Auto-refresh aktif (5 dtk)
                        </span>
                    )}
                </div>
                <table className="w-full text-left text-xs">
                    <thead className="bg-[#FAFBFD] border-b border-[#E2E7F5] text-[#7C82A1] font-bold">
                        <tr>
                            <th className="px-5 py-3">#</th>
                            <th className="px-4 py-3">Link Undangan &amp; Nama Grup</th>
                            <th className="px-4 py-3">Status</th>
                            <th className="px-4 py-3">Waktu (WIB)</th>
                            <th className="px-5 py-3">Catatan</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#F1F4FB]">
                        {items.map((item, index) => {
                            const meta = ITEM_STATUS_META[item.status] ?? ITEM_STATUS_META.pending;
                            return (
                                <tr key={item.id} className="hover:bg-[#FAFBFD]">
                                    <td className="px-5 py-3 font-mono text-[#7C82A1]">{index + 1}</td>
                                    <td className="px-4 py-3">
                                        {item.group_subject && (
                                            <div className="font-bold text-[#14162E]">{item.group_subject}</div>
                                        )}
                                        <a
                                            href={item.invite_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="font-mono text-[11px] text-indigo-600 hover:underline break-all"
                                        >
                                            {item.invite_url}
                                        </a>
                                        {item.joined_group_jid && (
                                            <div className="font-mono text-[10.5px] text-[#7C82A1]">
                                                {item.joined_group_jid}
                                            </div>
                                        )}
                                    </td>
                                    <td className="px-4 py-3">
                                        <span className={`royale-badge ${meta.cls}`}>
                                            <i className={meta.icon} aria-hidden="true" />
                                            {meta.label}
                                        </span>
                                    </td>
                                    <td className="px-4 py-3 text-[#515678] whitespace-nowrap">
                                        {item.processed_at ? formatWibTime(item.processed_at) : '-'}
                                    </td>
                                    <td className="px-5 py-3 text-[#515678] max-w-xs break-words">
                                        {item.error_message ?? (item.status === 'joined' ? 'Tersimpan ke daftar grup' : '-')}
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
