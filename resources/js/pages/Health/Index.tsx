import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { useInboxPolling } from '../../hooks/useInboxPolling';
import { formatWibTime } from '../../types';

interface HealthSnapshot {
    scheduler: {
        status: 'healthy' | 'stale' | 'missing';
        last_beat_at: string | null;
        age_seconds: number | null;
    };
    queues: {
        failed_jobs: number;
        webhook_failed_24h: number;
        webhook_deferred_ack: number;
        recent_webhook_errors: Array<{
            id: number;
            waha_session_name: string;
            event_type: string;
            error_message: string | null;
            received_at: string | null;
        }>;
    };
    accounts: Array<{
        id: number;
        label: string;
        waha_session_name: string;
        expected_phone_e164: string | null;
        connected_phone_e164: string | null;
        connection_status: string;
        requires_manual_verification: boolean;
        can_send_outbound: boolean;
        has_published_config: boolean;
        last_seen_at: string | null;
    }>;
    campaigns: {
        running_campaigns: number;
        queued_campaigns: number;
        paused_campaigns: number;
        error_campaigns: number;
        needs_review_recipients: number;
    };
    retention: {
        webhook_events_days: number;
        media_assets_days: number;
        messages_days: number;
        webhook_events_count: number;
        media_assets_count: number;
        messages_count: number;
        consent_histories_count: number;
        audit_logs_count: number;
    };
}

const SESSION_BADGES: Record<string, { label: string; cls: string; icon: string }> = {
    working: { label: 'Working', cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200', icon: 'fa-solid fa-circle-check' },
    scan_qr: { label: 'Scan QR', cls: 'bg-amber-50 text-amber-800 border border-amber-200', icon: 'fa-solid fa-qrcode' },
    starting: { label: 'Starting', cls: 'bg-indigo-50 text-indigo-700', icon: 'fa-solid fa-spinner fa-spin' },
    disconnected: { label: 'Terputus', cls: 'bg-slate-100 text-slate-600', icon: 'fa-solid fa-plug-circle-xmark' },
    identity_mismatch: { label: 'Identity Mismatch', cls: 'bg-rose-50 text-rose-700', icon: 'fa-solid fa-triangle-exclamation' },
    failed: { label: 'Failed', cls: 'bg-rose-50 text-rose-700', icon: 'fa-solid fa-circle-xmark' },
};

export default function HealthIndex({ health }: { health: HealthSnapshot }) {
    const [syncing, setSyncing] = useState(false);

    useInboxPolling(['health'], 15000, syncing);

    const triggerSync = () => {
        router.post(
            '/health/sync-sessions',
            {},
            {
                onStart: () => setSyncing(true),
                onFinish: () => setSyncing(false),
            },
        );
    };

    const schedHealthy = health.scheduler.status === 'healthy';

    return (
        <AppLayout
            title="Kesehatan Sistem & Operasional"
            subtitle="Pantau detak jantung scheduler, antrean queue, koneksi WAHA, serta kebijakan retensi data."
        >
            <Head title="Kesehatan Sistem" />

            {/* Scheduler Heartbeat Banner */}
            <section
                className={`rounded-[20px] border p-5 mb-6 flex flex-wrap items-center justify-between gap-4 shadow-xs ${
                    schedHealthy
                        ? 'bg-gradient-to-r from-emerald-50 to-white border-emerald-200 text-emerald-950'
                        : 'bg-gradient-to-r from-rose-50 to-white border-rose-200 text-rose-950'
                }`}
            >
                <div className="flex items-start gap-3.5">
                    <span
                        className={`royale-icon-tile ${
                            schedHealthy ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white'
                        }`}
                    >
                        <i
                            className={schedHealthy ? 'fa-solid fa-heart-pulse' : 'fa-solid fa-triangle-exclamation'}
                            aria-hidden="true"
                        />
                    </span>
                    <div className="space-y-0.5">
                        <div className="font-display text-sm sm:text-base font-bold">
                            {schedHealthy
                                ? 'Scheduler Aktif & Sehat'
                                : health.scheduler.status === 'stale'
                                  ? 'Peringatan: Detak Jantung Scheduler Terlambat (> 2 Menit)'
                                  : 'Peringatan: Belum Ada Detak Jantung Scheduler'}
                        </div>
                        <div className="text-xs opacity-85">
                            {health.scheduler.last_beat_at
                                ? `Detak terakhir: ${formatWibTime(health.scheduler.last_beat_at)} WIB (${health.scheduler.age_seconds ?? 0} detik lalu)`
                                : 'Pastikan container scheduler (`php artisan schedule:work`) sedang berjalan.'}
                        </div>
                    </div>
                </div>
                <button
                    type="button"
                    disabled={syncing}
                    onClick={triggerSync}
                    className="royale-btn-primary text-xs"
                >
                    <i
                        className={syncing ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-arrows-rotate'}
                        aria-hidden="true"
                    />
                    <span>{syncing ? 'Menyinkronkan...' : 'Sinkronkan Semua Sesi WAHA'}</span>
                </button>
            </section>

            {/* Summary KPI Grid */}
            <div className="grid grid-cols-2 md:grid-cols-5 gap-3.5 mb-6">
                <div className="royale-card-lg p-4">
                    <div className="flex items-center justify-between text-xs text-[#7C82A1]">
                        <span>Failed Jobs</span>
                        <i className="fa-solid fa-bug text-rose-500" aria-hidden="true" />
                    </div>
                    <div
                        className={`font-display text-2xl font-extrabold mt-2 ${
                            health.queues.failed_jobs > 0 ? 'text-rose-600' : 'text-[#14162E]'
                        }`}
                    >
                        {health.queues.failed_jobs}
                    </div>
                </div>
                <div className="royale-card-lg p-4">
                    <div className="flex items-center justify-between text-xs text-[#7C82A1]">
                        <span>Error Webhook (24j)</span>
                        <i className="fa-solid fa-bolt text-amber-500" aria-hidden="true" />
                    </div>
                    <div
                        className={`font-display text-2xl font-extrabold mt-2 ${
                            health.queues.webhook_failed_24h > 0 ? 'text-rose-600' : 'text-[#14162E]'
                        }`}
                    >
                        {health.queues.webhook_failed_24h}
                    </div>
                </div>
                <div className="royale-card-lg p-4">
                    <div className="flex items-center justify-between text-xs text-[#7C82A1]">
                        <span>ACK Tertunda</span>
                        <i className="fa-solid fa-check-double text-indigo-500" aria-hidden="true" />
                    </div>
                    <div className="font-display text-2xl font-extrabold text-[#14162E] mt-2">
                        {health.queues.webhook_deferred_ack}
                    </div>
                </div>
                <div className="royale-card-lg p-4">
                    <div className="flex items-center justify-between text-xs text-[#7C82A1]">
                        <span>Kampanye Aktif/Jeda/Err</span>
                        <i className="fa-solid fa-bullhorn text-indigo-500" aria-hidden="true" />
                    </div>
                    <div
                        className={`font-display text-xl font-extrabold mt-2 ${
                            health.campaigns.paused_campaigns + health.campaigns.error_campaigns > 0
                                ? 'text-amber-600'
                                : 'text-[#14162E]'
                        }`}
                    >
                        {health.campaigns.running_campaigns + health.campaigns.queued_campaigns} /{' '}
                        {health.campaigns.paused_campaigns} / {health.campaigns.error_campaigns}
                    </div>
                    <div className="text-[11px] text-[#7C82A1] mt-0.5">
                        Berjalan: {health.campaigns.running_campaigns} · Antre: {health.campaigns.queued_campaigns}
                    </div>
                </div>
                <Link
                    href="/campaigns"
                    className="royale-card-lg p-4 hover:border-indigo-300 transition-colors"
                >
                    <div className="flex items-center justify-between text-xs text-[#7C82A1]">
                        <span>Perlu Tinjauan</span>
                        <i className="fa-solid fa-magnifying-glass text-orange-500" aria-hidden="true" />
                    </div>
                    <div
                        className={`font-display text-2xl font-extrabold mt-2 ${
                            health.campaigns.needs_review_recipients > 0 ? 'text-orange-600' : 'text-[#14162E]'
                        }`}
                    >
                        {health.campaigns.needs_review_recipients}
                    </div>
                </Link>
            </div>

            {/* Per-Account WAHA Status */}
            <section className="royale-card-lg p-5 mb-6">
                <div className="flex items-center justify-between mb-4">
                    <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 text-xs">
                            <i className="fa-brands fa-whatsapp" aria-hidden="true" />
                        </span>
                        Status Sesi WAHA Per Nomor
                    </h2>
                    <Link href="/accounts" className="royale-btn-soft py-1.5 px-3 text-xs">
                        Kelola Nomor &amp; QR <i className="fa-solid fa-arrow-right" aria-hidden="true" />
                    </Link>
                </div>

                {health.accounts.length === 0 ? (
                    <p className="text-xs text-[#7C82A1]">Belum ada nomor WhatsApp terdaftar.</p>
                ) : (
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                        {health.accounts.map((acc) => {
                            const badge = SESSION_BADGES[acc.connection_status] ?? SESSION_BADGES.disconnected;
                            return (
                                <div
                                    key={acc.id}
                                    className="rounded-2xl border border-[#E2E7F5] bg-[#FAFBFD] p-4 text-xs space-y-2"
                                >
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="font-bold text-[#14162E]">
                                            {acc.label}{' '}
                                            <span className="font-mono text-[11px] font-normal text-[#7C82A1]">
                                                ({acc.waha_session_name})
                                            </span>
                                        </div>
                                        <span className={`royale-badge ${badge.cls}`}>
                                            <i className={badge.icon} aria-hidden="true" />
                                            {badge.label}
                                        </span>
                                    </div>
                                    <div className="text-[#515678]">
                                        Nomor tersambung:{' '}
                                        <span className="font-mono font-semibold text-[#14162E]">
                                            {acc.connected_phone_e164 ?? '-'}
                                        </span>{' '}
                                        · Diharapkan:{' '}
                                        <span className="font-mono">{acc.expected_phone_e164 ?? '-'}</span>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2 pt-1">
                                        {acc.requires_manual_verification && (
                                            <span className="royale-badge bg-amber-100 text-amber-800 text-[10px]">
                                                <i className="fa-solid fa-lock" aria-hidden="true" />
                                                Perlu Verifikasi Pemilik
                                            </span>
                                        )}
                                        {!acc.has_published_config && (
                                            <span className="royale-badge bg-slate-100 text-slate-600 text-[10px]">
                                                Bot Belum Diterbitkan
                                            </span>
                                        )}
                                        <span className="text-[11px] text-[#7C82A1] ml-auto">
                                            <i className="fa-regular fa-clock mr-1" aria-hidden="true" />
                                            {acc.last_seen_at ? `${formatWibTime(acc.last_seen_at)} WIB` : 'Belum pernah'}
                                        </span>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </section>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
                {/* Recent Webhook Errors */}
                <section className="royale-card-lg p-5">
                    <h2 className="font-display text-sm font-bold text-[#14162E] mb-3 flex items-center gap-2">
                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-rose-50 text-rose-600 text-xs">
                            <i className="fa-solid fa-triangle-exclamation" aria-hidden="true" />
                        </span>
                        Error Webhook Terbaru
                    </h2>
                    {health.queues.recent_webhook_errors.length === 0 ? (
                        <p className="text-xs text-[#7C82A1]">Tidak ada error webhook tercatat.</p>
                    ) : (
                        <div className="divide-y divide-[#F1F4FB] text-xs">
                            {health.queues.recent_webhook_errors.map((err) => (
                                <div key={err.id} className="py-2.5 space-y-0.5">
                                    <div className="flex items-center justify-between">
                                        <span className="font-mono font-semibold text-[#14162E]">
                                            {err.waha_session_name} · {err.event_type}
                                        </span>
                                        <span className="text-[11px] text-[#7C82A1]">
                                            {formatWibTime(err.received_at)} WIB
                                        </span>
                                    </div>
                                    <div className="text-rose-600">{err.error_message ?? 'Error tidak diketahui'}</div>
                                </div>
                            ))}
                        </div>
                    )}
                </section>

                {/* Retention Policy Summary */}
                <section className="royale-card-lg p-5">
                    <h2 className="font-display text-sm font-bold text-[#14162E] mb-3 flex items-center gap-2">
                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                            <i className="fa-solid fa-database" aria-hidden="true" />
                        </span>
                        Kebijakan Retensi &amp; Volume Data
                    </h2>
                    <dl className="space-y-2 text-xs">
                        <div className="flex justify-between py-1.5 border-b border-[#F1F4FB]">
                            <dt className="text-[#515678]">
                                Webhook Events (Retensi {health.retention.webhook_events_days} hari)
                            </dt>
                            <dd className="font-bold text-[#14162E]">{health.retention.webhook_events_count}</dd>
                        </div>
                        <div className="flex justify-between py-1.5 border-b border-[#F1F4FB]">
                            <dt className="text-[#515678]">
                                Media Privat (Retensi {health.retention.media_assets_days} hari)
                            </dt>
                            <dd className="font-bold text-[#14162E]">{health.retention.media_assets_count}</dd>
                        </div>
                        <div className="flex justify-between py-1.5 border-b border-[#F1F4FB]">
                            <dt className="text-[#515678]">Pesan Chat (Retensi {health.retention.messages_days} hari)</dt>
                            <dd className="font-bold text-[#14162E]">{health.retention.messages_count}</dd>
                        </div>
                        <div className="flex justify-between py-1.5 border-b border-[#F1F4FB]">
                            <dt className="text-[#515678]">Riwayat Persetujuan Opt-In/Out (Permanen)</dt>
                            <dd className="font-bold text-emerald-700">{health.retention.consent_histories_count}</dd>
                        </div>
                        <div className="flex justify-between py-1.5">
                            <dt className="text-[#515678]">Audit Log Operasional (Permanen)</dt>
                            <dd className="font-bold text-emerald-700">{health.retention.audit_logs_count}</dd>
                        </div>
                    </dl>
                </section>
            </div>
        </AppLayout>
    );
}
