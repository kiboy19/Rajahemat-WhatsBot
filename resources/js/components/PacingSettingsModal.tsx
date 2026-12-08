import { type FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import type { WhatsappAccountItem } from '../types';

interface PacingSettingsModalProps {
    account: WhatsappAccountItem;
    onClose: () => void;
}

const PRESET_RECOVERY = {
    broadcast_delay_min_sec: 45,
    broadcast_delay_max_sec: 90,
    broadcast_batch_size: 10,
    broadcast_batch_cooldown_min_sec: 900,
    broadcast_batch_cooldown_max_sec: 1200,
    broadcast_hourly_limit: 20,
    broadcast_daily_limit: 50,
    broadcast_window_start: '08:00',
    broadcast_window_end: '20:00',
    broadcast_circuit_breaker_threshold: 3,
};

const PRESET_NORMAL = {
    broadcast_delay_min_sec: 30,
    broadcast_delay_max_sec: 60,
    broadcast_batch_size: 15,
    broadcast_batch_cooldown_min_sec: 600,
    broadcast_batch_cooldown_max_sec: 900,
    broadcast_hourly_limit: 30,
    broadcast_daily_limit: 100,
    broadcast_window_start: '08:00',
    broadcast_window_end: '20:30',
    broadcast_circuit_breaker_threshold: 3,
};

export function PacingSettingsModal({ account, onClose }: PacingSettingsModalProps) {
    const form = useForm({
        broadcast_delay_min_sec: account.broadcast_delay_min_sec ?? 30,
        broadcast_delay_max_sec: account.broadcast_delay_max_sec ?? 60,
        broadcast_batch_size: account.broadcast_batch_size ?? 15,
        broadcast_batch_cooldown_min_sec: account.broadcast_batch_cooldown_min_sec ?? 600,
        broadcast_batch_cooldown_max_sec: account.broadcast_batch_cooldown_max_sec ?? 900,
        broadcast_hourly_limit: account.broadcast_hourly_limit ?? 30,
        broadcast_daily_limit: account.broadcast_daily_limit ?? 100,
        broadcast_window_start: (account.broadcast_window_start ?? '08:00').slice(0, 5),
        broadcast_window_end: (account.broadcast_window_end ?? '20:30').slice(0, 5),
        broadcast_circuit_breaker_threshold: account.broadcast_circuit_breaker_threshold ?? 3,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.patch(`/accounts/${account.id}/pacing`, {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    const allErrors = Object.values(form.errors).filter(Boolean);

    return (
        <div className="fixed inset-0 z-50 bg-[#14162E]/50 backdrop-blur-xs flex items-center justify-center p-4">
            <form
                onSubmit={submit}
                className="bg-white rounded-[22px] border border-[#E2E7F5] max-w-xl w-full max-h-[90vh] overflow-y-auto p-6 shadow-2xl space-y-4"
            >
                <div className="flex items-start justify-between gap-3 border-b border-[#E2E7F5] pb-4">
                    <div className="flex items-start gap-3">
                        <span className="royale-icon-tile bg-indigo-50 text-indigo-700">
                            <i className="fa-solid fa-shield-halved" aria-hidden="true" />
                        </span>
                        <div>
                            <h3 className="font-display text-base font-bold text-[#14162E]">
                                Pengaturan Pacing &amp; Kuota Aman — {account.label}
                            </h3>
                            <p className="text-xs text-[#515678] mt-0.5">
                                Berlaku gabungan untuk <strong>Broadcast Kontak</strong> dan{' '}
                                <strong>Forward Grup</strong> pada nomor ini.
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup modal"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-xl text-[#7C82A1] hover:bg-[#F3F5FB] hover:text-[#14162E]"
                    >
                        <i className="fa-solid fa-xmark" aria-hidden="true" />
                    </button>
                </div>

                {/* One-Click Presets */}
                <div className="space-y-2">
                    <div className="text-xs font-bold text-[#515678] flex items-center gap-1.5">
                        <i className="fa-solid fa-bolt text-amber-500" aria-hidden="true" />
                        <span>Preset Cepat 1-Klik:</span>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                        <button
                            type="button"
                            onClick={() => form.setData({ ...form.data, ...PRESET_RECOVERY })}
                            className="text-left rounded-2xl border border-amber-200 bg-amber-50/80 p-3.5 hover:bg-amber-100/70 transition-colors"
                        >
                            <div className="font-bold text-amber-900 flex items-center gap-1.5">
                                <i className="fa-solid fa-shield-heart text-amber-600" aria-hidden="true" />
                                <span>Pemulihan / Super Aman</span>
                            </div>
                            <div className="text-[11px] text-amber-800 mt-1 leading-relaxed">
                                Jeda 45–90 dtk · Istirahat 15–20 mnt / 10 pesan · 20/jam · 50/hari
                            </div>
                        </button>
                        <button
                            type="button"
                            onClick={() => form.setData({ ...form.data, ...PRESET_NORMAL })}
                            className="text-left rounded-2xl border border-indigo-200 bg-indigo-50/80 p-3.5 hover:bg-indigo-100/70 transition-colors"
                        >
                            <div className="font-bold text-indigo-900 flex items-center gap-1.5">
                                <i className="fa-solid fa-gauge-high text-indigo-600" aria-hidden="true" />
                                <span>Normal (Akun Matang)</span>
                            </div>
                            <div className="text-[11px] text-indigo-800 mt-1 leading-relaxed">
                                Jeda 30–60 dtk · Istirahat 10–15 mnt / 15 pesan · 30/jam · 100/hari
                            </div>
                        </button>
                    </div>
                </div>

                {allErrors.length > 0 && (
                    <div className="rounded-xl bg-rose-50 border border-rose-200 p-3 text-xs text-rose-700 space-y-1">
                        {allErrors.map((err, i) => (
                            <div key={i} className="flex items-center gap-1.5">
                                <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                                <span>{err}</span>
                            </div>
                        ))}
                    </div>
                )}

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Jeda Min. Antar-Pesan (detik, min 15)
                        </label>
                        <input
                            type="number"
                            min={15}
                            max={300}
                            value={form.data.broadcast_delay_min_sec}
                            onChange={(e) => form.setData('broadcast_delay_min_sec', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">Jeda Maks. Antar-Pesan (detik)</label>
                        <input
                            type="number"
                            min={15}
                            max={600}
                            value={form.data.broadcast_delay_max_sec}
                            onChange={(e) => form.setData('broadcast_delay_max_sec', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>

                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">Ukuran 1 Batch (pesan, 5–50)</label>
                        <input
                            type="number"
                            min={5}
                            max={50}
                            value={form.data.broadcast_batch_size}
                            onChange={(e) => form.setData('broadcast_batch_size', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Rem Darurat Error Beruntun (2–10)
                        </label>
                        <input
                            type="number"
                            min={2}
                            max={10}
                            value={form.data.broadcast_circuit_breaker_threshold}
                            onChange={(e) => form.setData('broadcast_circuit_breaker_threshold', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>

                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Istirahat Batch Min. (detik · {Math.round(form.data.broadcast_batch_cooldown_min_sec / 60)}{' '}
                            mnt)
                        </label>
                        <input
                            type="number"
                            min={180}
                            max={3600}
                            value={form.data.broadcast_batch_cooldown_min_sec}
                            onChange={(e) => form.setData('broadcast_batch_cooldown_min_sec', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Istirahat Batch Maks. (detik · {Math.round(form.data.broadcast_batch_cooldown_max_sec / 60)}{' '}
                            mnt)
                        </label>
                        <input
                            type="number"
                            min={180}
                            max={7200}
                            value={form.data.broadcast_batch_cooldown_max_sec}
                            onChange={(e) => form.setData('broadcast_batch_cooldown_max_sec', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>

                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">Kuota Maks. Per Jam (5–120)</label>
                        <input
                            type="number"
                            min={5}
                            max={120}
                            value={form.data.broadcast_hourly_limit}
                            onChange={(e) => form.setData('broadcast_hourly_limit', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">Kuota Maks. Per Hari (10–500)</label>
                        <input
                            type="number"
                            min={10}
                            max={500}
                            value={form.data.broadcast_daily_limit}
                            onChange={(e) => form.setData('broadcast_daily_limit', Number(e.target.value))}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>

                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Jam Mulai Kirim Broadcast (WIB · Forward Grup 24 jam)
                        </label>
                        <input
                            type="time"
                            value={form.data.broadcast_window_start}
                            onChange={(e) => form.setData('broadcast_window_start', e.target.value)}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Jam Selesai Kirim Broadcast (WIB)
                        </label>
                        <input
                            type="time"
                            value={form.data.broadcast_window_end}
                            onChange={(e) => form.setData('broadcast_window_end', e.target.value)}
                            className="royale-input w-full py-1.5 text-xs"
                        />
                    </div>
                </div>

                <div className="flex justify-end gap-2 pt-3 border-t border-[#E2E7F5]">
                    <button type="button" onClick={onClose} className="royale-btn-soft">
                        Batal
                    </button>
                    <button type="submit" disabled={form.processing} className="royale-btn-primary">
                        <i
                            className={form.processing ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-floppy-disk'}
                            aria-hidden="true"
                        />
                        <span>{form.processing ? 'Menyimpan...' : 'Simpan Pengaturan Pacing'}</span>
                    </button>
                </div>
            </form>
        </div>
    );
}
