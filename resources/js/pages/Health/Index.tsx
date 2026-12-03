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

const SESSION_BADGES: Record<string, { label: string; cls: string }> = {
    working: { label: 'Working', cls: 'bg-emerald-100 text-emerald-800' },
    scan_qr: { label: 'Scan QR', cls: 'bg-sky-100 text-sky-800' },
    starting: { label: 'Starting', cls: 'bg-indigo-100 text-indigo-800' },
    disconnected: { label: 'Terputus', cls: 'bg-slate-200 text-slate-700' },
    identity_mismatch: { label: 'Identity Mismatch', cls: 'bg-rose-100 text-rose-800' },
    failed: { label: 'Failed', cls: 'bg-rose-100 text-rose-800' },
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
        <AppLayout title="Kesehatan Sistem & Operasional">
            <Head title="Kesehatan Sistem" />

            {/* Scheduler Heartbeat Banner */}
            <section
                className={`rounded-xl border p-4 mb-5 flex flex-wrap items-center justify-between gap-3 ${
                    schedHealthy
                        ? 'bg-emerald-50 border-emerald-200 text-emerald-900'
                        : 'bg-rose-50 border-rose-200 text-rose-900'
                }`}
            >
                <div className="space-y-0.5">
                    <div className="text-sm font-semibold">
                        {schedHealthy
                            ? 'Scheduler Aktif & Sehat'
                            : health.scheduler.status === 'stale'
                              ? 'Peringatan: Detak Jantung Scheduler Terlambat (> 2 Menit)'
                              : 'Peringatan: Belum Ada Detak Jantung Scheduler'}
                    </div>
                    <div className="text-xs opacity-80">
                        {health.scheduler.last_beat_at
                            ? `Detak terakhir: ${formatWibTime(health.scheduler.last_beat_at)} WIB (${health.scheduler.age_seconds ?? 0} detik lalu)`
                            : 'Pastikan container scheduler (`php artisan schedule:work`) sedang berjalan.'}
                    </div>
                </div>
                <button
                    type="button"
                    disabled={syncing}
                    onClick={triggerSync}
                    className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold hover:bg-slate-800 disabled:opacity-50"
                >
                    {syncing ? 'Menyinkronkan...' : 'Sinkronkan Semua Sesi WAHA'}
                </button>
            </section>

            {/* Summary KPI Grid */}
            <div className="grid grid-cols-2 md:grid-cols-5 gap-3 mb-6">
                <div className="bg-white rounded-xl border border-slate-200 p-4">
                    <div className="text-xs text-slate-500">Failed Jobs (Queue)</div>
                    <div
                        className={`text-2xl font-bold mt-1 ${
                            health.queues.failed_jobs > 0 ? 'text-rose-600' : 'text-slate-900'
                        }`}
                    >
                        {health.queues.failed_jobs}
                    </div>
                </div>
                <div className="bg-white rounded-xl border border-slate-200 p-4">
                    <div className="text-xs text-slate-500">Error Webhook (24 Jam)</div>
                    <div
                        className={`text-2xl font-bold mt-1 ${
                            health.queues.webhook_failed_24h > 0 ? 'text-rose-600' : 'text-slate-900'
                        }`}
                    >
                        {health.queues.webhook_failed_24h}
                    </div>
                </div>
                <div className="bg-white rounded-xl border border-slate-200 p-4">
                    <div className="text-xs text-slate-500">ACK Tertunda</div>
                    <div className="text-2xl font-bold text-slate-900 mt-1">{health.queues.webhook_deferred_ack}</div>
                </div>
                <div className="bg-white rounded-xl border border-slate-200 p-4">
                    <div className="text-xs text-slate-500">Kampanye Aktif / Dijeda / Error</div>
                    <div
                        className={`text-xl font-bold mt-1 ${
                            health.campaigns.paused_campaigns + health.campaigns.error_campaigns > 0
                                ? 'text-amber-600'
                                : 'text-slate-900'
                        }`}
                    >
                        {health.campaigns.running_campaigns + health.campaigns.queued_campaigns} /{' '}
                        {health.campaigns.paused_campaigns} / {health.campaigns.error_campaigns}
                    </div>
                    <div className="text-[11px] text-slate-400 mt-0.5">
                        Berjalan: {health.campaigns.running_campaigns} · Antre: {health.campaigns.queued_campaigns}
                    </div>
                </div>
                <Link
                    href="/campaigns"
                    className="bg-white rounded-xl border border-slate-200 p-4 hover:border-orange-300 transition-colors"
                >
                    <div className="text-xs text-slate-500">Penerima Perlu Tinjauan</div>
                    <div
                        className={`text-2xl font-bold mt-1 ${
                            health.campaigns.needs_review_recipients > 0 ? 'text-orange-600' : 'text-slate-900'
                        }`}
                    >
                        {health.campaigns.needs_review_recipients}
                    </div>
                </Link>
            </div>

            {/* Per-Account WAHA Status */}
            <section className="bg-white rounded-xl border border-slate-200 p-5 mb-6">
                <div className="flex items-center justify-between mb-3">
                    <h2 className="text-sm font-semibold text-slate-900">Status Sesi WAHA Per Nomor</h2>
                    <Link href="/accounts" className="text-xs text-emerald-700 hover:underline">
                        Kelola Nomor &amp; QR &rarr;
                    </Link>
                </div>

                {health.accounts.length === 0 ? (
                    <p className="text-xs text-slate-400">Belum ada nomor WhatsApp terdaftar.</p>
                ) : (
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        {health.accounts.map((acc) => {
                            const badge = SESSION_BADGES[acc.connection_status] ?? SESSION_BADGES.disconnected;
                            return (
                                <div key={acc.id} className="rounded-lg border border-slate-200 p-3.5 text-xs space-y-1.5">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="font-semibold text-slate-900">
                                            {acc.label}{' '}
                                            <span className="font-mono text-[11px] text-slate-400">
                                                ({acc.waha_session_name})
                                            </span>
                                        </div>
                                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}>
                                            {badge.label}
                                        </span>
                                    </div>
                                    <div className="text-slate-600">
                                        Nomor tersambung:{' '}
                                        <span className="font-mono">{acc.connected_phone_e164 ?? '-'}</span> · Diharapkan:{' '}
                                        <span className="font-mono">{acc.expected_phone_e164 ?? '-'}</span>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2 pt-1">
                                        {acc.requires_manual_verification && (
                                            <span className="px-2 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold">
                                                Perlu Verifikasi Pemilik (Kiriman Terkunci)
                                            </span>
                                        )}
                                        {!acc.has_published_config && (
                                            <span className="px-2 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px]">
                                                Bot Belum Diterbitkan
                                            </span>
                                        )}
                                        <span className="text-[11px] text-slate-400 ml-auto">
                                            Terlihat: {acc.last_seen_at ? `${formatWibTime(acc.last_seen_at)} WIB` : 'Belum pernah'}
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
                <section className="bg-white rounded-xl border border-slate-200 p-5">
                    <h2 className="text-sm font-semibold text-slate-900 mb-3">Error Webhook Terbaru</h2>
                    {health.queues.recent_webhook_errors.length === 0 ? (
                        <p className="text-xs text-slate-400">Tidak ada error webhook tercatat.</p>
                    ) : (
                        <div className="divide-y divide-slate-100 text-xs">
                            {health.queues.recent_webhook_errors.map((err) => (
                                <div key={err.id} className="py-2.5 space-y-0.5">
                                    <div className="flex items-center justify-between">
                                        <span className="font-mono font-semibold text-slate-800">
                                            {err.waha_session_name} · {err.event_type}
                                        </span>
                                        <span className="text-[11px] text-slate-400">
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
                <section className="bg-white rounded-xl border border-slate-200 p-5">
                    <h2 className="text-sm font-semibold text-slate-900 mb-3">Kebijakan Retensi &amp; Volume Data</h2>
                    <dl className="space-y-2 text-xs">
                        <div className="flex justify-between py-1 border-b border-slate-100">
                            <dt className="text-slate-600">
                                Webhook Events (Retensi {health.retention.webhook_events_days} hari)
                            </dt>
                            <dd className="font-semibold text-slate-900">{health.retention.webhook_events_count}</dd>
                        </div>
                        <div className="flex justify-between py-1 border-b border-slate-100">
                            <dt className="text-slate-600">
                                Media Privat (Retensi {health.retention.media_assets_days} hari)
                            </dt>
                            <dd className="font-semibold text-slate-900">{health.retention.media_assets_count}</dd>
                        </div>
                        <div className="flex justify-between py-1 border-b border-slate-100">
                            <dt className="text-slate-600">
                                Pesan Chat (Retensi {health.retention.messages_days} hari)
                            </dt>
                            <dd className="font-semibold text-slate-900">{health.retention.messages_count}</dd>
                        </div>
                        <div className="flex justify-between py-1 border-b border-slate-100">
                            <dt className="text-slate-600">Riwayat Persetujuan Opt-In/Out (Permanen)</dt>
                            <dd className="font-semibold text-emerald-700">{health.retention.consent_histories_count}</dd>
                        </div>
                        <div className="flex justify-between py-1">
                            <dt className="text-slate-600">Audit Log Operasional (Permanen)</dt>
                            <dd className="font-semibold text-emerald-700">{health.retention.audit_logs_count}</dd>
                        </div>
                    </dl>
                </section>
            </div>
        </AppLayout>
    );
}
