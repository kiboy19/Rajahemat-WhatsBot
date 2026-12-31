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

const STATUS_BADGE: Record<string, { cls: string; icon: string }> = {
    working: { cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200', icon: 'fa-solid fa-circle-check' },
    scan_qr: { cls: 'bg-amber-50 text-amber-800 border border-amber-200', icon: 'fa-solid fa-qrcode' },
    starting: { cls: 'bg-indigo-50 text-indigo-700 border border-indigo-200', icon: 'fa-solid fa-spinner fa-spin' },
    identity_mismatch: { cls: 'bg-rose-50 text-rose-700 border border-rose-200', icon: 'fa-solid fa-triangle-exclamation' },
    failed: { cls: 'bg-rose-50 text-rose-700 border border-rose-200', icon: 'fa-solid fa-circle-xmark' },
    disconnected: { cls: 'bg-slate-100 text-slate-600 border border-slate-200', icon: 'fa-solid fa-plug-circle-xmark' },
};

export default function AccountsIndex({ accounts, admins }: AccountsPageProps) {
    const createForm = useForm({
        label: '',
        waha_session_name: '',
        expected_phone_e164: '',
    });

    const [qrModal, setQrModal] = useState<{ account: WhatsappAccountItem; label: string; dataUri: string | null; error: string | null } | null>(null);
    const [pacingAccount, setPacingAccount] = useState<WhatsappAccountItem | null>(null);

    const workingCount = accounts.filter((a) => a.connection_status === 'working' && !a.requires_manual_verification).length;
    const pendingVerifyCount = accounts.filter((a) => a.requires_manual_verification).length;

    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        createForm.post('/accounts', {
            onSuccess: () => createForm.reset(),
        });
    };

    const openQr = async (account: WhatsappAccountItem) => {
        setQrModal({ account, label: account.label, dataUri: null, error: null });
        try {
            const resp = await fetch(`/accounts/${account.id}/qr`, { headers: { Accept: 'application/json' } });
            const json = await resp.json();
            if (!resp.ok) {
                setQrModal({ account, label: account.label, dataUri: null, error: json.message ?? 'Gagal memuat QR.' });
                return;
            }
            setQrModal({
                account,
                label: account.label,
                dataUri: `data:${json.mime_type};base64,${json.base64_data}`,
                error: null,
            });
        } catch {
            setQrModal({ account, label: account.label, dataUri: null, error: 'Gagal menghubungi server.' });
        }
    };

    const toggleAdminAssignment = (account: WhatsappAccountItem, adminId: number) => {
        const current = account.assigned_admin_ids ?? [];
        const next = current.includes(adminId) ? current.filter((id) => id !== adminId) : [...current, adminId];
        router.put(`/accounts/${account.id}/admins`, { admin_ids: next }, { preserveScroll: true });
    };

    return (
        <AppLayout
            title="Nomor WhatsApp, QR & Pacing 5 Lapis"
            subtitle="Kelola koneksi WAHA, verifikasi perangkat, profil kecepatan aman, dan penugasan admin CS."
        >
            <Head title="Nomor WhatsApp" />

            {/* Bento Hero Summary */}
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 mb-6">
                <div className="lg:col-span-6 rounded-[20px] bg-gradient-to-br from-[#27236B] via-[#3730A3] to-[#4F46E5] text-white p-6 flex flex-col justify-between gap-4 shadow-[0_8px_24px_rgba(67,56,202,0.22)]">
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                        <span className="royale-badge bg-white/15 text-amber-200">
                            <i className="fa-solid fa-shield-halved" aria-hidden="true" />
                            Pacing 5 Lapis Aktif
                        </span>
                        <span className="text-xs text-indigo-200">
                            <i className="fa-brands fa-whatsapp mr-1" aria-hidden="true" />
                            Multi-Session WAHA
                        </span>
                    </div>
                    <div>
                        <h2 className="font-display text-xl font-extrabold leading-snug">
                            Nomor Bisnis Anda Terlindungi Otomatis.
                        </h2>
                        <p className="text-xs sm:text-sm text-indigo-100/90 mt-1">
                            Jeda acak natural, istirahat batch, kuota gabungan per jam/hari, jam kirim WIB, serta rem
                            darurat berlaku serentak untuk Broadcast &amp; Forward Grup.
                        </p>
                    </div>
                </div>

                <div className="lg:col-span-3 royale-card-lg p-5 flex flex-col justify-between">
                    <div className="flex items-center justify-between">
                        <span className="royale-icon-tile bg-emerald-50 text-emerald-600">
                            <i className="fa-brands fa-whatsapp" aria-hidden="true" />
                        </span>
                        <span className="royale-badge bg-emerald-50 text-emerald-700">Siap Kirim</span>
                    </div>
                    <div className="mt-4">
                        <div className="font-display text-3xl font-extrabold text-[#14162E]">
                            {workingCount} / {accounts.length}
                        </div>
                        <div className="text-xs text-[#515678] mt-0.5">Nomor Working &amp; Terverifikasi</div>
                    </div>
                </div>

                <div className="lg:col-span-3 royale-card-lg p-5 flex flex-col justify-between">
                    <div className="flex items-center justify-between">
                        <span className="royale-icon-tile bg-amber-50 text-amber-600">
                            <i className="fa-solid fa-user-shield" aria-hidden="true" />
                        </span>
                        <span className="royale-badge bg-amber-50 text-amber-800">
                            {pendingVerifyCount > 0 ? 'Perlu Cek' : 'Aman'}
                        </span>
                    </div>
                    <div className="mt-4">
                        <div className="font-display text-3xl font-extrabold text-[#14162E]">{admins.length}</div>
                        <div className="text-xs text-[#515678] mt-0.5">
                            Admin Inbox · {pendingVerifyCount} akun perlu verifikasi
                        </div>
                    </div>
                </div>
            </div>

            {/* Add Account Form */}
            <section className="royale-card-lg p-5 mb-6">
                <h2 className="font-display text-sm font-bold text-[#14162E] mb-3.5 flex items-center gap-2">
                    <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                        <i className="fa-solid fa-plus" aria-hidden="true" />
                    </span>
                    Tambah Nomor WhatsApp Bisnis
                </h2>
                <form onSubmit={submitCreate} className="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Label Bisnis</label>
                        <input
                            type="text"
                            placeholder="Contoh: CS Rajahemat Utama"
                            value={createForm.data.label}
                            onChange={(e) => createForm.setData('label', e.target.value)}
                            required
                            className="royale-input w-full"
                        />
                        {createForm.errors.label && (
                            <p className="text-xs text-rose-600 mt-1">{createForm.errors.label}</p>
                        )}
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Nama Sesi WAHA (slug)</label>
                        <input
                            type="text"
                            placeholder="rajahemat_cs_1"
                            value={createForm.data.waha_session_name}
                            onChange={(e) => createForm.setData('waha_session_name', e.target.value)}
                            required
                            className="royale-input w-full font-mono"
                        />
                        {createForm.errors.waha_session_name && (
                            <p className="text-xs text-rose-600 mt-1">{createForm.errors.waha_session_name}</p>
                        )}
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-[#515678] mb-1">Nomor E.164 (Opsional)</label>
                        <input
                            type="text"
                            placeholder="+6281234567890"
                            value={createForm.data.expected_phone_e164}
                            onChange={(e) => createForm.setData('expected_phone_e164', e.target.value)}
                            className="royale-input w-full font-mono"
                        />
                        {createForm.errors.expected_phone_e164 && (
                            <p className="text-xs text-rose-600 mt-1">{createForm.errors.expected_phone_e164}</p>
                        )}
                    </div>
                    <button type="submit" disabled={createForm.processing} className="royale-btn-primary py-2.5">
                        <i className="fa-brands fa-whatsapp" aria-hidden="true" />
                        <span>Buat Sesi WAHA</span>
                    </button>
                </form>
            </section>

            {/* Account Cards */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                {accounts.map((account) => {
                    const st = STATUS_BADGE[account.connection_status] ?? STATUS_BADGE.disconnected;
                    return (
                        <div key={account.id} className="royale-card-lg p-5 flex flex-col gap-4">
                            <div className="flex items-start justify-between gap-2">
                                <div className="flex items-center gap-3">
                                    <span className="royale-icon-tile bg-indigo-50 text-indigo-700">
                                        <i className="fa-solid fa-sim-card" aria-hidden="true" />
                                    </span>
                                    <div>
                                        <h3 className="font-display font-bold text-base text-[#14162E]">
                                            {account.label}
                                        </h3>
                                        <p className="text-xs font-mono text-[#7C82A1]">
                                            sesi: {account.waha_session_name}
                                        </p>
                                    </div>
                                </div>
                                <div className="flex flex-wrap gap-1.5 justify-end">
                                    <span className={`royale-badge ${st.cls}`}>
                                        <i className={st.icon} aria-hidden="true" />
                                        {account.connection_status.toUpperCase()}
                                    </span>
                                    {account.requires_manual_verification && (
                                        <span className="royale-badge bg-amber-100 text-amber-800">
                                            <i className="fa-solid fa-lock" aria-hidden="true" />
                                            PERLU VERIFIKASI
                                        </span>
                                    )}
                                </div>
                            </div>

                            <dl className="grid grid-cols-2 gap-2.5 text-xs text-[#515678] bg-[#F3F5FB] rounded-2xl p-3.5">
                                <div>
                                    <dt className="text-[#7C82A1]">Nomor Terdaftar</dt>
                                    <dd className="font-mono font-semibold text-[#14162E] mt-0.5">
                                        {account.expected_phone_e164 ?? 'Belum dikunci'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-[#7C82A1]">Nomor Tersambung</dt>
                                    <dd className="font-mono font-semibold text-[#14162E] mt-0.5">
                                        {account.connected_phone_e164 ?? '-'}
                                    </dd>
                                </div>
                                <div className="col-span-2">
                                    <dt className="text-[#7C82A1]">Sinkronisasi Terakhir (WIB)</dt>
                                    <dd className="font-medium text-[#14162E] mt-0.5">
                                        <i className="fa-regular fa-clock mr-1 text-indigo-500" aria-hidden="true" />
                                        {formatWibTime(account.last_seen_at)}
                                    </dd>
                                </div>
                                <div className="col-span-2 border-t border-[#E2E7F5] pt-2.5 mt-0.5">
                                    <dt className="text-[#7C82A1] font-semibold flex items-center gap-1.5">
                                        <i className="fa-solid fa-shield-halved text-indigo-600" aria-hidden="true" />
                                        Pacing &amp; Kuota Gabungan
                                    </dt>
                                    <dd className="text-[#14162E] mt-1 leading-relaxed">
                                        Jeda {account.broadcast_delay_min_sec ?? 30}&ndash;
                                        {account.broadcast_delay_max_sec ?? 60} dtk · Istirahat{' '}
                                        {Math.round((account.broadcast_batch_cooldown_min_sec ?? 600) / 60)}&ndash;
                                        {Math.round((account.broadcast_batch_cooldown_max_sec ?? 900) / 60)} mnt /{' '}
                                        {account.broadcast_batch_size ?? 15} pesan · Kuota{' '}
                                        <strong>
                                            {account.broadcast_hourly_limit ?? 30}/jam · Tanpa batas harian
                                        </strong>{' '}
                                        ({account.broadcast_window_start ?? '08:00'}&ndash;
                                        {account.broadcast_window_end ?? '20:30'} WIB)
                                    </dd>
                                </div>
                            </dl>

                            <div className="flex flex-wrap gap-2">
                                {['disconnected', 'failed', 'identity_mismatch'].includes(account.connection_status) && (
                                    <button
                                        type="button"
                                        onClick={() => router.post(`/accounts/${account.id}/start`)}
                                        className="royale-btn-primary py-1.5 px-3 text-xs"
                                    >
                                        <i className="fa-solid fa-play" aria-hidden="true" />
                                        Mulai Sesi
                                    </button>
                                )}
                                <button
                                    type="button"
                                    onClick={() => openQr(account)}
                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-[#14162E] text-white text-xs font-semibold hover:bg-[#23264D] transition-colors"
                                >
                                    <i className="fa-solid fa-qrcode" aria-hidden="true" />
                                    Tampilkan QR
                                </button>
                                <button
                                    type="button"
                                    onClick={() => router.post(`/accounts/${account.id}/sync`)}
                                    className="royale-btn-soft py-1.5 px-3 text-xs"
                                >
                                    <i className="fa-solid fa-arrows-rotate text-indigo-600" aria-hidden="true" />
                                    Sinkron Status
                                </button>
                                {account.connection_status === 'working' && account.requires_manual_verification && (
                                    <button
                                        type="button"
                                        onClick={() => router.post(`/accounts/${account.id}/verify`)}
                                        className="royale-btn-emerald py-1.5 px-3 text-xs"
                                    >
                                        <i className="fa-solid fa-circle-check" aria-hidden="true" />
                                        Konfirmasi &amp; Aktifkan
                                    </button>
                                )}
                                <Link
                                    href={`/accounts/${account.id}/bot-config`}
                                    className="royale-btn-soft py-1.5 px-3 text-xs text-indigo-700 border-indigo-200 bg-indigo-50/70"
                                >
                                    <i className="fa-solid fa-robot" aria-hidden="true" />
                                    Atur Bot &amp; Menu
                                </Link>
                                <Link
                                    href={`/accounts/${account.id}/catalog`}
                                    className="royale-btn-soft py-1.5 px-3 text-xs"
                                >
                                    <i className="fa-solid fa-store text-amber-600" aria-hidden="true" />
                                    Katalog Produk
                                </Link>
                                <button
                                    type="button"
                                    onClick={() => setPacingAccount(account)}
                                    className="royale-btn-gold py-1.5 px-3 text-xs"
                                >
                                    <i className="fa-solid fa-sliders" aria-hidden="true" />
                                    Atur Pacing &amp; Kuota
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (
                                            window.confirm(
                                                `Reset sesi WAHA untuk "${account.label}" dan buat QR baru?\n\nSesi perangkat lama akan dihapus dari WAHA agar bisa scan ulang di HP yang benar. Data bot, katalog, kontak & jadwal tetap aman.`,
                                            )
                                        ) {
                                            router.post(`/accounts/${account.id}/reset`);
                                        }
                                    }}
                                    className="royale-btn-soft py-1.5 px-3 text-xs text-amber-800 border-amber-200 bg-amber-50/80"
                                >
                                    <i className="fa-solid fa-rotate-right" aria-hidden="true" />
                                    Reset &amp; QR Baru
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (
                                            window.confirm(
                                                `Putuskan dan hapus sesi WhatsApp di WAHA untuk "${account.label}"?`,
                                            )
                                        ) {
                                            router.post(`/accounts/${account.id}/logout`);
                                        }
                                    }}
                                    className="royale-btn-danger py-1.5 px-3 text-xs"
                                >
                                    <i className="fa-solid fa-right-from-bracket" aria-hidden="true" />
                                    Putuskan
                                </button>
                            </div>

                            <div className="border-t border-[#E2E7F5] pt-3">
                                <p className="text-xs font-bold text-[#515678] mb-2 flex items-center gap-1.5">
                                    <i className="fa-solid fa-headset text-indigo-500" aria-hidden="true" />
                                    Admin Inbox yang Ditugaskan:
                                </p>
                                {admins.length === 0 ? (
                                    <p className="text-xs text-[#7C82A1]">
                                        Belum ada akun admin. Tambahkan di menu Sistem &rarr; Pengguna &amp; Tim.
                                    </p>
                                ) : (
                                    <div className="flex flex-wrap gap-2">
                                        {admins.map((admin) => {
                                            const checked = (account.assigned_admin_ids ?? []).includes(admin.id);
                                            return (
                                                <label
                                                    key={admin.id}
                                                    className={`inline-flex items-center gap-1.5 px-3 py-1 rounded-full border text-xs font-semibold cursor-pointer transition-colors ${
                                                        checked
                                                            ? 'bg-indigo-50 border-indigo-300 text-indigo-800'
                                                            : 'bg-white border-[#E2E7F5] text-[#515678] hover:bg-[#F3F5FB]'
                                                    }`}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        checked={checked}
                                                        onChange={() => toggleAdminAssignment(account, admin.id)}
                                                        className="rounded border-slate-300 text-indigo-600"
                                                    />
                                                    {admin.name}
                                                </label>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>

            {qrModal && (
                <div className="fixed inset-0 z-50 bg-[#14162E]/50 backdrop-blur-xs flex items-center justify-center p-4">
                    <div className="bg-white rounded-[22px] border border-[#E2E7F5] max-w-sm w-full p-6 shadow-2xl">
                        <div className="flex items-center justify-between mb-4">
                            <h3 className="font-display font-bold text-[#14162E] flex items-center gap-2">
                                <i className="fa-solid fa-qrcode text-indigo-600" aria-hidden="true" />
                                QR — {qrModal.label}
                            </h3>
                            <button
                                type="button"
                                onClick={() => setQrModal(null)}
                                aria-label="Tutup QR"
                                className="inline-flex h-8 w-8 items-center justify-center rounded-xl text-[#7C82A1] hover:bg-[#F3F5FB]"
                            >
                                <i className="fa-solid fa-xmark" aria-hidden="true" />
                            </button>
                        </div>
                        {qrModal.error ? (
                            <div className="space-y-3">
                                <p className="text-xs text-rose-700 bg-rose-50 border border-rose-200 p-3.5 rounded-xl flex items-center gap-2">
                                    <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                                    {qrModal.error}
                                </p>
                                <div className="flex items-center justify-end gap-2">
                                    <button
                                        type="button"
                                        onClick={() => openQr(qrModal.account)}
                                        className="royale-btn-soft py-1.5 px-3 text-xs"
                                    >
                                        <i className="fa-solid fa-arrows-rotate text-indigo-600" aria-hidden="true" />
                                        Muat Ulang QR
                                    </button>
                                </div>
                            </div>
                        ) : qrModal.dataUri ? (
                            <div className="space-y-3">
                                <img
                                    src={qrModal.dataUri}
                                    alt="QR WhatsApp"
                                    className="w-64 h-64 mx-auto border border-[#E2E7F5] rounded-2xl p-2 bg-white shadow-xs"
                                />
                                <div className="flex justify-center">
                                    <button
                                        type="button"
                                        onClick={() => openQr(qrModal.account)}
                                        className="royale-btn-soft py-1.5 px-3 text-xs"
                                    >
                                        <i className="fa-solid fa-arrows-rotate text-indigo-600" aria-hidden="true" />
                                        Perbarui QR
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <p className="text-xs text-[#7C82A1] text-center py-12">
                                <i className="fa-solid fa-spinner fa-spin mr-1.5 text-indigo-600" aria-hidden="true" />
                                Memuat QR dari WAHA...
                            </p>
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
