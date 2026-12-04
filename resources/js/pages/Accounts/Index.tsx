import { useState, type FormEvent } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { PacingSettingsModal } from '../../components/PacingSettingsModal';
import { formatWibTime, type WhatsappAccountItem } from '../../types';

interface AdminOption {
    id: number;
    name: string;
    email: string;
    is_active: boolean;
}

interface AccountsPageProps {
    accounts: WhatsappAccountItem[];
    admins: AdminOption[];
}

const STATUS_BADGE: Record<string, string> = {
    working: 'bg-emerald-100 text-emerald-800',
    scan_qr: 'bg-amber-100 text-amber-800',
    starting: 'bg-sky-100 text-sky-800',
    identity_mismatch: 'bg-rose-100 text-rose-800',
    failed: 'bg-rose-100 text-rose-800',
    disconnected: 'bg-slate-200 text-slate-700',
};

export default function AccountsIndex({ accounts, admins }: AccountsPageProps) {
    const createForm = useForm({
        label: '',
        waha_session_name: '',
        expected_phone_e164: '',
    });

    const [qrModal, setQrModal] = useState<{ label: string; dataUri: string | null; error: string | null } | null>(null);
    const [pacingAccount, setPacingAccount] = useState<WhatsappAccountItem | null>(null);

    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        createForm.post('/accounts', {
            onSuccess: () => createForm.reset(),
        });
    };

    const openQr = async (account: WhatsappAccountItem) => {
        setQrModal({ label: account.label, dataUri: null, error: null });
        try {
            const resp = await fetch(`/accounts/${account.id}/qr`, { headers: { Accept: 'application/json' } });
            const json = await resp.json();
            if (!resp.ok) {
                setQrModal({ label: account.label, dataUri: null, error: json.message ?? 'Gagal memuat QR.' });
                return;
            }
            setQrModal({
                label: account.label,
                dataUri: `data:${json.mime_type};base64,${json.base64_data}`,
                error: null,
            });
        } catch {
            setQrModal({ label: account.label, dataUri: null, error: 'Gagal menghubungi server.' });
        }
    };

    const toggleAdminAssignment = (account: WhatsappAccountItem, adminId: number) => {
        const current = account.assigned_admin_ids ?? [];
        const next = current.includes(adminId)
            ? current.filter((id) => id !== adminId)
            : [...current, adminId];

        router.put(`/accounts/${account.id}/admins`, { admin_ids: next }, { preserveScroll: true });
    };

    return (
        <AppLayout title="Manajemen Nomor WhatsApp & QR">
            <Head title="Nomor WhatsApp" />

            <section className="bg-white rounded-xl border border-slate-200 p-5 mb-6">
                <h2 className="text-sm font-semibold text-slate-800 mb-3">Tambah Nomor WhatsApp Bisnis</h2>
                <form onSubmit={submitCreate} className="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Label Bisnis</label>
                        <input
                            type="text"
                            placeholder="Contoh: CS Rajahemat Utama"
                            value={createForm.data.label}
                            onChange={(e) => createForm.setData('label', e.target.value)}
                            required
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                        {createForm.errors.label && <p className="text-xs text-rose-600 mt-1">{createForm.errors.label}</p>}
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Nama Sesi WAHA (slug)</label>
                        <input
                            type="text"
                            placeholder="rajahemat_cs_1"
                            value={createForm.data.waha_session_name}
                            onChange={(e) => createForm.setData('waha_session_name', e.target.value)}
                            required
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono"
                        />
                        {createForm.errors.waha_session_name && (
                            <p className="text-xs text-rose-600 mt-1">{createForm.errors.waha_session_name}</p>
                        )}
                    </div>
                    <div>
                        <label className="block text-xs font-medium text-slate-600 mb-1">Nomor E.164 (Opsional)</label>
                        <input
                            type="text"
                            placeholder="+6281234567890"
                            value={createForm.data.expected_phone_e164}
                            onChange={(e) => createForm.setData('expected_phone_e164', e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono"
                        />
                        {createForm.errors.expected_phone_e164 && (
                            <p className="text-xs text-rose-600 mt-1">{createForm.errors.expected_phone_e164}</p>
                        )}
                    </div>
                    <button
                        type="submit"
                        disabled={createForm.processing}
                        className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-60"
                    >
                        Buat Sesi WAHA
                    </button>
                </form>
            </section>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                {accounts.map((account) => (
                    <div key={account.id} className="bg-white rounded-xl border border-slate-200 p-5 flex flex-col gap-4">
                        <div className="flex items-start justify-between gap-2">
                            <div>
                                <h3 className="font-semibold text-slate-900">{account.label}</h3>
                                <p className="text-xs font-mono text-slate-500">sesi: {account.waha_session_name}</p>
                            </div>
                            <div className="flex flex-wrap gap-1.5 justify-end">
                                <span
                                    className={`px-2.5 py-0.5 rounded-full text-xs font-medium ${
                                        STATUS_BADGE[account.connection_status] ?? 'bg-slate-100 text-slate-700'
                                    }`}
                                >
                                    {account.connection_status.toUpperCase()}
                                </span>
                                {account.requires_manual_verification && (
                                    <span className="px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                                        PERLU VERIFIKASI
                                    </span>
                                )}
                            </div>
                        </div>

                        <dl className="grid grid-cols-2 gap-2 text-xs text-slate-600 bg-slate-50 rounded-lg p-3">
                            <div>
                                <dt className="text-slate-400">Nomor Terdaftar</dt>
                                <dd className="font-mono text-slate-800">{account.expected_phone_e164 ?? 'Belum dikunci'}</dd>
                            </div>
                            <div>
                                <dt className="text-slate-400">Nomor Tersambung</dt>
                                <dd className="font-mono text-slate-800">{account.connected_phone_e164 ?? '-'}</dd>
                            </div>
                            <div className="col-span-2">
                                <dt className="text-slate-400">Sinkronisasi Terakhir (WIB)</dt>
                                <dd className="text-slate-800">{formatWibTime(account.last_seen_at)}</dd>
                            </div>
                            <div className="col-span-2 border-t border-slate-200/70 pt-2 mt-1">
                                <dt className="text-slate-400">Pacing &amp; Kuota Broadcast</dt>
                                <dd className="text-slate-800">
                                    Jeda {account.broadcast_delay_min_sec ?? 30}&ndash;{account.broadcast_delay_max_sec ?? 60} dtk · Istirahat{' '}
                                    {Math.round((account.broadcast_batch_cooldown_min_sec ?? 600) / 60)}&ndash;
                                    {Math.round((account.broadcast_batch_cooldown_max_sec ?? 900) / 60)} mnt / {account.broadcast_batch_size ?? 15} pesan · Kuota{' '}
                                    {account.broadcast_hourly_limit ?? 30}/jam, {account.broadcast_daily_limit ?? 100}/hari ({account.broadcast_window_start ?? '08:00'}&ndash;
                                    {account.broadcast_window_end ?? '20:30'} WIB)
                                </dd>
                            </div>
                        </dl>

                        <div className="flex flex-wrap gap-2">
                            {['disconnected', 'failed', 'identity_mismatch'].includes(account.connection_status) && (
                                <button
                                    type="button"
                                    onClick={() => router.post(`/accounts/${account.id}/start`)}
                                    className="px-3 py-1.5 rounded-lg bg-sky-600 text-white text-xs font-medium hover:bg-sky-700"
                                >
                                    Sambung Ulang / Mulai Sesi
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => openQr(account)}
                                className="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                            >
                                Tampilkan QR
                            </button>
                            <button
                                type="button"
                                onClick={() => router.post(`/accounts/${account.id}/sync`)}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 text-slate-700 text-xs font-medium hover:bg-slate-100"
                            >
                                Sinkronkan Status
                            </button>
                            {account.connection_status === 'working' && account.requires_manual_verification && (
                                <button
                                    type="button"
                                    onClick={() => router.post(`/accounts/${account.id}/verify`)}
                                    className="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-medium hover:bg-emerald-700"
                                >
                                    Konfirmasi & Aktifkan Nomor
                                </button>
                            )}
                            <Link
                                href={`/accounts/${account.id}/bot-config`}
                                className="px-3 py-1.5 rounded-lg border border-emerald-300 bg-emerald-50 text-emerald-800 text-xs font-medium hover:bg-emerald-100"
                            >
                                Atur Bot & Menu
                            </Link>
                            <Link
                                href={`/accounts/${account.id}/catalog`}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 text-slate-700 text-xs font-medium hover:bg-slate-100"
                            >
                                Katalog Produk
                            </Link>
                            <button
                                type="button"
                                onClick={() => setPacingAccount(account)}
                                className="px-3 py-1.5 rounded-lg border border-sky-300 bg-sky-50 text-sky-800 text-xs font-medium hover:bg-sky-100"
                            >
                                Atur Pacing &amp; Kuota
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    if (window.confirm(`Putuskan sesi WhatsApp untuk "${account.label}"?`)) {
                                        router.post(`/accounts/${account.id}/logout`);
                                    }
                                }}
                                className="px-3 py-1.5 rounded-lg border border-rose-200 text-rose-700 text-xs font-medium hover:bg-rose-50"
                            >
                                Putuskan Sesi
                            </button>
                        </div>

                        <div className="border-t border-slate-100 pt-3">
                            <p className="text-xs font-medium text-slate-600 mb-2">Admin Inbox yang Ditugaskan:</p>
                            {admins.length === 0 ? (
                                <p className="text-xs text-slate-400">Belum ada akun admin. Tambahkan di menu Pengguna.</p>
                            ) : (
                                <div className="flex flex-wrap gap-2">
                                    {admins.map((admin) => {
                                        const checked = (account.assigned_admin_ids ?? []).includes(admin.id);
                                        return (
                                            <label
                                                key={admin.id}
                                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border text-xs cursor-pointer ${
                                                    checked
                                                        ? 'bg-emerald-50 border-emerald-300 text-emerald-800'
                                                        : 'bg-white border-slate-200 text-slate-600'
                                                }`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={checked}
                                                    onChange={() => toggleAdminAssignment(account, admin.id)}
                                                    className="rounded border-slate-300 text-emerald-600"
                                                />
                                                {admin.name}
                                            </label>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    </div>
                ))}
            </div>

            {qrModal && (
                <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
                    <div className="bg-white rounded-xl max-w-sm w-full p-6 shadow-xl">
                        <div className="flex items-center justify-between mb-4">
                            <h3 className="font-semibold text-slate-900">QR Perangkat Tertaut — {qrModal.label}</h3>
                            <button
                                type="button"
                                onClick={() => setQrModal(null)}
                                className="text-slate-400 hover:text-slate-600 text-sm"
                            >
                                Tutup
                            </button>
                        </div>
                        {qrModal.error ? (
                            <p className="text-sm text-rose-600 bg-rose-50 p-3 rounded-lg">{qrModal.error}</p>
                        ) : qrModal.dataUri ? (
                            <img src={qrModal.dataUri} alt="QR WhatsApp" className="w-64 h-64 mx-auto border rounded-lg" />
                        ) : (
                            <p className="text-sm text-slate-500 text-center py-12">Memuat QR dari WAHA...</p>
                        )}
                    </div>
                </div>
            )}
            {pacingAccount && (
                <PacingSettingsModal
                    key={pacingAccount.id}
                    account={pacingAccount}
                    onClose={() => setPacingAccount(null)}
                />
            )}
        </AppLayout>
    );
}
