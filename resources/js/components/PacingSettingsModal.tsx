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
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
            <form
                onSubmit={submit}
                className="bg-white rounded-xl max-w-xl w-full max-h-[90vh] overflow-y-auto p-5 shadow-2xl space-y-4"
            >
                <div className="flex items-start justify-between gap-3 border-b border-slate-200 pb-3">
                    <div>
                        <h3 className="text-sm font-semibold text-slate-900">
                            Pengaturan Pacing &amp; Kuota Aman — {account.label}
                        </h3>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Berlaku gabungan untuk <strong>Broadcast Kontak</strong> dan <strong>Forward Grup</strong> pada nomor ini.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="text-xs text-slate-500 hover:text-slate-900 underline"
                    >
                        Tutup
                    </button>
                </div>

                {/* One-Click Presets */}
                <div className="space-y-1.5">
                    <div className="text-xs font-medium text-slate-700">Preset Cepat 1-Klik:</div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                        <button
                            type="button"
                            onClick={() => form.setData({ ...form.data, ...PRESET_RECOVERY })}
                            className="text-left rounded-lg border border-emerald-300 bg-emerald-50/70 p-2.5 hover:bg-emerald-100/70"
                        >
                            <div className="font-semibold text-emerald-900">Pemulihan / Super Aman</div>
                            <div className="text-[11px] text-emerald-700 mt-0.5">
                                Jeda 45–90 dtk · Istirahat 15–20 mnt / 10 pesan · 20/jam · 50/hari
                            </div>
                        </button>
                        <button
                            type="button"
                            onClick={() => form.setData({ ...form.data, ...PRESET_NORMAL })}
                            className="text-left rounded-lg border border-sky-300 bg-sky-50/70 p-2.5 hover:bg-sky-100/70"
                        >
                            <div className="font-semibold text-sky-900">Normal (Akun Matang)</div>
                            <div className="text-[11px] text-sky-700 mt-0.5">
                                Jeda 30–60 dtk · Istirahat 10–15 mnt / 15 pesan · 30/jam · 100/hari
                            </div>
                        </button>
                    </div>
                </div>

                {allErrors.length > 0 && (
                    <div className="rounded-lg bg-rose-50 border border-rose-200 p-3 text-xs text-rose-700 space-y-1">
                        {allErrors.map((err, i) => (
                            <div key={i}>{err}</div>
                        ))}
                    </div>
                )}

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Jeda Min. Antar-Pesan (detik, min 15)</label>
                        <input
                            type="number"
                            min={15}
                            max={300}
                            value={form.data.broadcast_delay_min_sec}
                            onChange={(e) => form.setData('broadcast_delay_min_sec', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Jeda Maks. Antar-Pesan (detik)</label>
                        <input
                            type="number"
                            min={15}
                            max={600}
                            value={form.data.broadcast_delay_max_sec}
                            onChange={(e) => form.setData('broadcast_delay_max_sec', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>

                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Ukuran 1 Batch (pesan, 5–50)</label>
                        <input
                            type="number"
                            min={5}
                            max={50}
                            value={form.data.broadcast_batch_size}
                            onChange={(e) => form.setData('broadcast_batch_size', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Rem Darurat Error Beruntun (2–10)</label>
                        <input
                            type="number"
                            min={2}
                            max={10}
                            value={form.data.broadcast_circuit_breaker_threshold}
                            onChange={(e) => form.setData('broadcast_circuit_breaker_threshold', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>

                    <div>
                        <label className="block font-medium text-slate-600 mb-1">
                            Istirahat Batch Min. (detik · {Math.round(form.data.broadcast_batch_cooldown_min_sec / 60)} mnt)
                        </label>
                        <input
                            type="number"
                            min={180}
                            max={3600}
                            value={form.data.broadcast_batch_cooldown_min_sec}
                            onChange={(e) => form.setData('broadcast_batch_cooldown_min_sec', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium text-slate-600 mb-1">
                            Istirahat Batch Maks. (detik · {Math.round(form.data.broadcast_batch_cooldown_max_sec / 60)} mnt)
                        </label>
                        <input
                            type="number"
                            min={180}
                            max={7200}
                            value={form.data.broadcast_batch_cooldown_max_sec}
                            onChange={(e) => form.setData('broadcast_batch_cooldown_max_sec', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>

                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Kuota Maks. Per Jam (5–120)</label>
                        <input
                            type="number"
                            min={5}
                            max={120}
                            value={form.data.broadcast_hourly_limit}
                            onChange={(e) => form.setData('broadcast_hourly_limit', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Kuota Maks. Per Hari (10–500)</label>
                        <input
                            type="number"
                            min={10}
                            max={500}
                            value={form.data.broadcast_daily_limit}
                            onChange={(e) => form.setData('broadcast_daily_limit', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>

                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Jam Mulai Kirim (WIB)</label>
                        <input
                            type="time"
                            value={form.data.broadcast_window_start}
                            onChange={(e) => form.setData('broadcast_window_start', e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium text-slate-600 mb-1">Jam Selesai Kirim (WIB)</label>
                        <input
                            type="time"
                            value={form.data.broadcast_window_end}
                            onChange={(e) => form.setData('broadcast_window_end', e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                </div>

                <div className="flex justify-end gap-2 pt-2 border-t border-slate-200">
                    <button
                        type="button"
                        onClick={onClose}
                        className="px-3.5 py-2 rounded-lg border border-slate-300 text-xs text-slate-700 hover:bg-slate-50"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50"
                    >
                        {form.processing ? 'Menyimpan...' : 'Simpan Pengaturan Pacing'}
                    </button>
                </div>
            </form>
        </div>
    );
}
