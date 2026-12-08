import { useMemo, useState, type FormEvent } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime, type SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    connection_status: string;
    can_send: boolean;
}

interface BatchRow {
    id: number;
    name: string;
    account_label: string;
    status: string;
    auto_tags: string[];
    total_links: number;
    joined_count: number;
    pending_approval_count: number;
    already_member_count: number;
    invalid_count: number;
    failed_count: number;
    pending_count: number;
    status_note: string | null;
    next_dispatch_at: string | null;
    created_at: string | null;
}

interface Props {
    accounts: AccountOption[];
    batches: BatchRow[];
    limits: {
        max_links_per_batch: number;
        min_delay_sec: number;
    };
}

const BATCH_STATUS_META: Record<string, { label: string; cls: string; icon: string }> = {
    queued: { label: 'Antre', cls: 'bg-indigo-100 text-indigo-800', icon: 'fa-solid fa-hourglass-start' },
    running: { label: 'Sedang Join', cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200', icon: 'fa-solid fa-spinner fa-spin' },
    paused: { label: 'Dijeda', cls: 'bg-amber-50 text-amber-800 border border-amber-200', icon: 'fa-solid fa-pause' },
    completed: { label: 'Selesai', cls: 'bg-emerald-50 text-emerald-700', icon: 'fa-solid fa-circle-check' },
    completed_with_errors: { label: 'Selesai (Ada Catatan)', cls: 'bg-orange-50 text-orange-800', icon: 'fa-solid fa-triangle-exclamation' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-slate-100 text-slate-600', icon: 'fa-solid fa-ban' },
};

function extractUniqueInviteCodes(rawText: string): string[] {
    const found = new Set<string>();
    const urlRegex = /(?:https?:\/\/)?(?:www\.)?chat\.whatsapp\.com\/(?:invite\/)?([A-Za-z0-9]{15,32})/gi;
    let match: RegExpExecArray | null;
    while ((match = urlRegex.exec(rawText)) !== null) {
        if (match[1]) found.add(match[1]);
    }
    for (const line of rawText.split(/\r?\n/)) {
        const trimmed = line.trim();
        if (/^[A-Za-z0-9]{20,26}$/.test(trimmed)) {
            found.add(trimmed);
        }
    }
    return Array.from(found);
}

export default function GroupForwardsJoinIndex({ accounts, batches, limits }: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const firstReady = accounts.find((a) => a.can_send) ?? accounts[0];
    const [showAdvancedPacing, setShowAdvancedPacing] = useState(false);

    const form = useForm({
        whatsapp_account_id: firstReady?.id ?? ('' as string | number),
        name: '',
        links_text: '',
        auto_tags: '',
        delay_min_sec: 45,
        delay_max_sec: 90,
        batch_size: 5,
        batch_cooldown_min_sec: 600,
        batch_cooldown_max_sec: 900,
    });

    const detectedCodes = useMemo(() => extractUniqueInviteCodes(form.data.links_text), [form.data.links_text]);
    const overLimit = detectedCodes.length > limits.max_links_per_batch;

    const selectedAccount = accounts.find((a) => a.id === Number(form.data.whatsapp_account_id));
    const allErrors = Object.values(pageErrors).filter(Boolean);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (detectedCodes.length === 0 || overLimit) return;
        form.post('/group-forwards/join', {
            onSuccess: () => form.reset('name', 'links_text'),
        });
    };

    return (
        <AppLayout
            title="Auto Join Grup WhatsApp Massal"
            subtitle="Tempel 1 hingga banyak link grup sekaligus — sistem memproses berurutan dengan jeda aman & otomatis menyimpan ke daftar Forward Grup."
        >
            <Head title="Auto Join Grup" />

            <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                <Link href="/group-forwards" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Forward Grup
                </Link>
                <span className="royale-badge bg-amber-50 text-amber-800 border border-amber-200 px-3 py-1">
                    <i className="fa-solid fa-shield-halved" aria-hidden="true" />
                    Antrean Berurutan 1-per-1 + Istirahat Batch Otomatis
                </span>
            </div>

            {allErrors.length > 0 && (
                <div className="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-700 space-y-1">
                    <div className="font-bold flex items-center gap-1.5">
                        <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                        Validasi Gagal:
                    </div>
                    <ul className="list-disc list-inside">
                        {allErrors.map((err, i) => (
                            <li key={i}>{err}</li>
                        ))}
                    </ul>
                </div>
            )}

            {/* Create Join Batch Form */}
            <form onSubmit={submit} className="royale-card-lg p-5 sm:p-6 mb-6 space-y-4">
                <div className="flex items-start justify-between gap-3 flex-wrap border-b border-[#E2E7F5] pb-3.5">
                    <div className="flex items-center gap-3">
                        <span className="royale-icon-tile bg-indigo-50 text-indigo-700">
                            <i className="fa-solid fa-user-group" aria-hidden="true" />
                        </span>
                        <div>
                            <h2 className="font-display text-base font-bold text-[#14162E]">
                                Buat Antrean Auto Join Grup Baru
                            </h2>
                            <p className="text-xs text-[#515678]">
                                Paste banyak link <code>https://chat.whatsapp.com/...</code> (atau salinan chat penuh). Duplikat otomatis dibersihkan.
                            </p>
                        </div>
                    </div>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">Nomor WhatsApp</label>
                        <select
                            required
                            value={form.data.whatsapp_account_id}
                            onChange={(e) => form.setData('whatsapp_account_id', Number(e.target.value))}
                            className="royale-input w-full text-xs"
                        >
                            {accounts.length === 0 ? (
                                <option value="">Belum ada nomor WA</option>
                            ) : (
                                accounts.map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.label} ({a.can_send ? 'Siap' : a.connection_status})
                                    </option>
                                ))
                            )}
                        </select>
                        {selectedAccount && !selectedAccount.can_send && (
                            <p className="text-[11px] text-amber-700 mt-1">
                                Nomor ini belum berstatus Working &amp; terverifikasi.
                            </p>
                        )}
                    </div>

                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Nama Tugas (Opsional)
                        </label>
                        <input
                            type="text"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            placeholder="Contoh: Join Grup Jual Beli Batch 1"
                            className="royale-input w-full text-xs"
                        />
                    </div>

                    <div>
                        <label className="block font-semibold text-[#515678] mb-1">
                            Label Preset Otomatis (Opsional)
                        </label>
                        <input
                            type="text"
                            value={form.data.auto_tags}
                            onChange={(e) => form.setData('auto_tags', e.target.value)}
                            placeholder="promo-utama, jual-beli"
                            className="royale-input w-full text-xs"
                        />
                        <p className="text-[11px] text-[#7C82A1] mt-1">
                            Otomatis ditempel ke grup yang berhasil di-join agar mudah dipilih di Forward Grup.
                        </p>
                    </div>
                </div>

                <div>
                    <div className="flex items-center justify-between gap-2 mb-1.5 text-xs">
                        <label className="font-semibold text-[#515678]">
                            Daftar Link Grup WhatsApp (1 hingga {limits.max_links_per_batch} link unik)
                        </label>
                        <span
                            className={`royale-badge ${
                                overLimit
                                    ? 'bg-rose-50 text-rose-700'
                                    : detectedCodes.length > 0
                                      ? 'bg-emerald-50 text-emerald-700'
                                      : 'bg-slate-100 text-slate-600'
                            }`}
                        >
                            <i className="fa-solid fa-link" aria-hidden="true" />
                            Terdeteksi: {detectedCodes.length} / {limits.max_links_per_batch} link unik
                        </span>
                    </div>
                    <textarea
                        rows={6}
                        required
                        value={form.data.links_text}
                        onChange={(e) => form.setData('links_text', e.target.value)}
                        placeholder={
                            'Tempel link grup di sini (satu per baris atau campur teks):\nhttps://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv\nhttps://chat.whatsapp.com/ZyXwVuTsRqPoNmLkJiHgFe'
                        }
                        className="royale-input w-full font-mono text-xs"
                    />
                    {overLimit && (
                        <p className="text-xs text-rose-600 mt-1">
                            Maksimal {limits.max_links_per_batch} link unik per batch demi keamanan akun. Bagi menjadi beberapa batch.
                        </p>
                    )}
                </div>

                {/* Safe Pacing Preset & Collapsible Controls */}
                <div className="rounded-2xl bg-[#F8FAFE] border border-[#E2E7F5] p-4 space-y-3 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="font-bold text-[#14162E] flex items-center gap-1.5">
                            <i className="fa-solid fa-gauge-high text-indigo-600" aria-hidden="true" />
                            Pacing Join Aman: Jeda {form.data.delay_min_sec}–{form.data.delay_max_sec} dtk · Istirahat{' '}
                            {Math.round(form.data.batch_cooldown_min_sec / 60)}–
                            {Math.round(form.data.batch_cooldown_max_sec / 60)} mnt tiap {form.data.batch_size} grup
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                onClick={() =>
                                    form.setData({
                                        ...form.data,
                                        delay_min_sec: 60,
                                        delay_max_sec: 120,
                                        batch_size: 4,
                                        batch_cooldown_min_sec: 900,
                                        batch_cooldown_max_sec: 1200,
                                    })
                                }
                                className="px-2.5 py-1 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 font-semibold hover:bg-amber-100"
                            >
                                <i className="fa-solid fa-shield-heart mr-1" aria-hidden="true" />
                                Super Aman
                            </button>
                            <button
                                type="button"
                                onClick={() =>
                                    form.setData({
                                        ...form.data,
                                        delay_min_sec: 45,
                                        delay_max_sec: 90,
                                        batch_size: 5,
                                        batch_cooldown_min_sec: 600,
                                        batch_cooldown_max_sec: 900,
                                    })
                                }
                                className="px-2.5 py-1 rounded-lg bg-indigo-50 border border-indigo-200 text-indigo-800 font-semibold hover:bg-indigo-100"
                            >
                                Standar Aman
                            </button>
                            <button
                                type="button"
                                onClick={() => setShowAdvancedPacing((v) => !v)}
                                className="px-2.5 py-1 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50"
                            >
                                <i className="fa-solid fa-sliders mr-1" aria-hidden="true" />
                                {showAdvancedPacing ? 'Tutup Kustom' : 'Atur Kustom'}
                            </button>
                        </div>
                    </div>

                    {showAdvancedPacing && (
                        <div className="grid grid-cols-2 sm:grid-cols-5 gap-2.5 pt-2 border-t border-[#E2E7F5]">
                            <div>
                                <label className="block text-[11px] font-semibold text-[#515678] mb-1">
                                    Jeda Min (dtk, ≥{limits.min_delay_sec})
                                </label>
                                <input
                                    type="number"
                                    min={limits.min_delay_sec}
                                    max={300}
                                    value={form.data.delay_min_sec}
                                    onChange={(e) => form.setData('delay_min_sec', Number(e.target.value))}
                                    className="royale-input w-full py-1 text-xs bg-white"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#515678] mb-1">Jeda Maks (dtk)</label>
                                <input
                                    type="number"
                                    min={limits.min_delay_sec}
                                    max={600}
                                    value={form.data.delay_max_sec}
                                    onChange={(e) => form.setData('delay_max_sec', Number(e.target.value))}
                                    className="royale-input w-full py-1 text-xs bg-white"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#515678] mb-1">Grup / Batch (2–15)</label>
                                <input
                                    type="number"
                                    min={2}
                                    max={15}
                                    value={form.data.batch_size}
                                    onChange={(e) => form.setData('batch_size', Number(e.target.value))}
                                    className="royale-input w-full py-1 text-xs bg-white"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#515678] mb-1">Istirahat Min (dtk)</label>
                                <input
                                    type="number"
                                    min={180}
                                    max={3600}
                                    value={form.data.batch_cooldown_min_sec}
                                    onChange={(e) => form.setData('batch_cooldown_min_sec', Number(e.target.value))}
                                    className="royale-input w-full py-1 text-xs bg-white"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-[#515678] mb-1">Istirahat Maks (dtk)</label>
                                <input
                                    type="number"
                                    min={180}
                                    max={7200}
                                    value={form.data.batch_cooldown_max_sec}
                                    onChange={(e) => form.setData('batch_cooldown_max_sec', Number(e.target.value))}
                                    className="royale-input w-full py-1 text-xs bg-white"
                                />
                            </div>
                        </div>
                    )}
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <p className="text-[11.5px] text-[#7C82A1]">
                        <i className="fa-solid fa-circle-info text-indigo-500 mr-1" aria-hidden="true" />
                        Disarankan memakai nomor operasional terpisah untuk join grup massal.
                    </p>
                    <button
                        type="submit"
                        disabled={form.processing || detectedCodes.length === 0 || overLimit || !selectedAccount?.can_send}
                        className="royale-btn-primary"
                    >
                        <i
                            className={form.processing ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-rocket'}
                            aria-hidden="true"
                        />
                        <span>
                            {form.processing
                                ? 'Membuat Antrean...'
                                : `Mulai Auto Join (${detectedCodes.length} Grup)`}
                        </span>
                    </button>
                </div>
            </form>

            {/* Recent Join Batches */}
            <section className="royale-card-lg overflow-x-auto">
                <div className="px-5 py-3.5 border-b border-[#E2E7F5] flex items-center justify-between">
                    <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                            <i className="fa-solid fa-list-check" aria-hidden="true" />
                        </span>
                        Riwayat Tugas Auto Join Grup
                    </h2>
                    <span className="royale-badge bg-indigo-50 text-indigo-700">{batches.length} tugas</span>
                </div>
                <table className="w-full text-left text-xs">
                    <thead className="bg-[#FAFBFD] border-b border-[#E2E7F5] text-[#7C82A1] font-bold">
                        <tr>
                            <th className="px-5 py-3">Nama Tugas &amp; Label</th>
                            <th className="px-4 py-3">Nomor WA</th>
                            <th className="px-4 py-3">Ringkasan Hasil</th>
                            <th className="px-4 py-3">Status</th>
                            <th className="px-5 py-3 text-right">Detail</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#F1F4FB]">
                        {batches.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="px-4 py-10 text-center text-[#7C82A1]">
                                    Belum ada tugas Auto Join Grup. Tempel link grup di form atas untuk memulai.
                                </td>
                            </tr>
                        ) : (
                            batches.map((b) => {
                                const meta = BATCH_STATUS_META[b.status] ?? BATCH_STATUS_META.queued;
                                return (
                                    <tr key={b.id} className="hover:bg-[#FAFBFD] transition-colors">
                                        <td className="px-5 py-3">
                                            <div className="font-bold text-[#14162E]">{b.name}</div>
                                            <div className="text-[11px] text-[#7C82A1] mt-0.5">
                                                Dibuat: {formatWibTime(b.created_at)} WIB
                                                {b.auto_tags.length > 0 && (
                                                    <span className="ml-1.5 text-indigo-600 font-semibold">
                                                        {b.auto_tags.map((t) => `#${t}`).join(' ')}
                                                    </span>
                                                )}
                                            </div>
                                            {b.status_note && (
                                                <div className="text-[11px] text-indigo-700 mt-0.5">{b.status_note}</div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-[#515678] font-medium">
                                            <i className="fa-brands fa-whatsapp text-emerald-600 mr-1.5" aria-hidden="true" />
                                            {b.account_label}
                                        </td>
                                        <td className="px-4 py-3 text-[#515678]">
                                            <span className="text-emerald-700 font-bold">{b.joined_count}</span> join ·{' '}
                                            <span className="text-sky-700 font-semibold">{b.pending_approval_count}</span>{' '}
                                            approval · <strong>{b.already_member_count}</strong> sudah join ·{' '}
                                            <span className="text-amber-700">{b.invalid_count}</span> invalid ·{' '}
                                            <span className="text-rose-600 font-bold">{b.failed_count}</span> gagal ·{' '}
                                            <strong>{b.pending_count}</strong> sisa
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`royale-badge ${meta.cls}`}>
                                                <i className={meta.icon} aria-hidden="true" />
                                                {meta.label}
                                            </span>
                                        </td>
                                        <td className="px-5 py-3 text-right">
                                            <Link href={`/group-forwards/join/${b.id}`} className="royale-btn-soft py-1.5 px-3 text-xs">
                                                <i className="fa-solid fa-eye text-indigo-600" aria-hidden="true" />
                                                Pantau
                                            </Link>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </section>
        </AppLayout>
    );
}
