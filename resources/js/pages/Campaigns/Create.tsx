import { useEffect, useMemo, useState, type ChangeEvent, type FormEvent } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import type { SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    can_send: boolean;
    connection_status: string;
}

interface OptedInContact {
    id: number;
    whatsapp_account_id: number;
    display_name: string | null;
    phone_e164: string | null;
    external_chat_id: string;
    tags: string[] | null;
}

interface CreateCampaignProps {
    accounts: AccountOption[];
    optedInContacts: OptedInContact[];
    tagsByAccount: Record<number, string[]>;
}

export default function CampaignsCreate({
    accounts,
    optedInContacts,
    tagsByAccount,
}: CreateCampaignProps) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
    const [imagePreviewUrl, setImagePreviewUrl] = useState<string | null>(null);
    const [audienceCount, setAudienceCount] = useState<number | null>(null);
    const [loadingAudience, setLoadingAudience] = useState(false);

    const form = useForm({
        whatsapp_account_id: accounts[0]?.id ?? ('' as string | number),
        name: '',
        content_type: 'text' as 'text' | 'image',
        body_snapshot: '',
        image: null as File | null,
        all_opted_in: true,
        tags: [] as string[],
        contact_ids: [] as number[],
        warm_days: '' as string | number,
        frequency_cap_days: 7 as string | number,
        append_opt_out_footer: true,
        send_mode: 'now' as 'now' | 'scheduled',
        scheduled_at_wib: '',
        expires_at_wib: '',
        confirm_now: true,
    });

    const selectedAccountId = Number(form.data.whatsapp_account_id || 0);
    const availableTags = tagsByAccount[selectedAccountId] ?? [];
    const accountContacts = useMemo(
        () => optedInContacts.filter((c) => c.whatsapp_account_id === selectedAccountId),
        [optedInContacts, selectedAccountId],
    );

    useEffect(() => {
        return () => {
            if (imagePreviewUrl) {
                URL.revokeObjectURL(imagePreviewUrl);
            }
        };
    }, [imagePreviewUrl]);

    useEffect(() => {
        if (!selectedAccountId) {
            setAudienceCount(0);
            return;
        }
        let cancelled = false;
        const params = new URLSearchParams();
        params.set('whatsapp_account_id', String(selectedAccountId));
        if (form.data.all_opted_in) {
            params.set('all_opted_in', '1');
        }
        form.data.tags.forEach((t) => params.append('tags[]', t));
        form.data.contact_ids.forEach((id) => params.append('contact_ids[]', String(id)));
        if (form.data.warm_days !== '' && Number(form.data.warm_days) > 0) {
            params.set('warm_days', String(form.data.warm_days));
        }
        if (form.data.frequency_cap_days !== '' && Number(form.data.frequency_cap_days) > 0) {
            params.set('frequency_cap_days', String(form.data.frequency_cap_days));
        }

        setLoadingAudience(true);
        fetch(`/campaigns/audience-preview?${params.toString()}`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((json) => {
                if (!cancelled && json && typeof json.count === 'number') {
                    setAudienceCount(json.count);
                }
            })
            .finally(() => {
                if (!cancelled) setLoadingAudience(false);
            });

        return () => {
            cancelled = true;
        };
    }, [
        selectedAccountId,
        form.data.all_opted_in,
        form.data.tags,
        form.data.contact_ids,
        form.data.warm_days,
        form.data.frequency_cap_days,
    ]);

    const onImageChange = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0] ?? null;
        if (imagePreviewUrl) {
            URL.revokeObjectURL(imagePreviewUrl);
        }
        form.setData('image', file);
        setImagePreviewUrl(file ? URL.createObjectURL(file) : null);
    };

    const toggleTag = (tag: string) => {
        const exists = form.data.tags.includes(tag);
        const nextTags = exists ? form.data.tags.filter((t) => t !== tag) : [...form.data.tags, tag];
        form.setData({ ...form.data, all_opted_in: false, tags: nextTags });
    };

    const toggleContact = (id: number) => {
        const exists = form.data.contact_ids.includes(id);
        const nextIds = exists ? form.data.contact_ids.filter((c) => c !== id) : [...form.data.contact_ids, id];
        form.setData({ ...form.data, all_opted_in: false, contact_ids: nextIds });
    };

    const submit = (confirmNow: boolean) => (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            confirm_now: confirmNow,
        }));
        form.post('/campaigns', { forceFormData: true });
    };

    const allErrors = Object.values(pageErrors).filter(Boolean);

    return (
        <AppLayout title="Buat Kampanye Broadcast (Wizard 4 Langkah)">
            <Head title="Buat Kampanye" />

            <div className="mb-4">
                <Link href="/campaigns" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Daftar Kampanye
                </Link>
            </div>

            {allErrors.length > 0 && (
                <div className="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-700 space-y-1">
                    <div className="font-bold text-rose-800 flex items-center gap-1.5">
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

            {/* Step Indicator */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-5">
                {[
                    [1, '1. Nomor & Nama', 'fa-brands fa-whatsapp'],
                    [2, '2. Konten & Preview', 'fa-regular fa-pen-to-square'],
                    [3, '3. Audiens Opt-In', 'fa-solid fa-users'],
                    [4, '4. Jadwal & Konfirmasi', 'fa-regular fa-calendar-check'],
                ].map(([num, label, icon]) => (
                    <button
                        key={num}
                        type="button"
                        onClick={() => setStep(num as 1 | 2 | 3 | 4)}
                        className={`rounded-2xl px-3.5 py-2.5 text-xs font-bold border text-left flex items-center gap-2 transition-all ${
                            step === num
                                ? 'bg-indigo-700 text-white border-indigo-700 shadow-[0_4px_12px_rgba(67,56,202,0.22)]'
                                : 'bg-white text-[#515678] border-[#E2E7F5] hover:bg-indigo-50/50'
                        }`}
                    >
                        <i className={icon as string} aria-hidden="true" />
                        <span>{label}</span>
                    </button>
                ))}
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">
                <form onSubmit={submit(true)} className="lg:col-span-7 royale-card-lg p-5 space-y-4">
                    {step === 1 && (
                        <>
                            <h2 className="text-sm font-semibold text-slate-900">Langkah 1: Pilih Nomor Pengirim & Nama Kampanye</h2>
                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">Nomor WhatsApp Pengirim</label>
                                <select
                                    required
                                    value={form.data.whatsapp_account_id}
                                    onChange={(e) =>
                                        form.setData({
                                            ...form.data,
                                            whatsapp_account_id: Number(e.target.value),
                                            tags: [],
                                            contact_ids: [],
                                            all_opted_in: true,
                                        })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.label} ({a.can_send ? 'Siap Kirim' : `Status: ${a.connection_status}`})
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">Nama Kampanye</label>
                                <input
                                    type="text"
                                    required
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    placeholder="Contoh: Promo Akhir Tahun Paket Hemat"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>
                            <div className="flex justify-end">
                                <button
                                    type="button"
                                    onClick={() => setStep(2)}
                                    className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold"
                                >
                                    Lanjut ke Konten &rarr;
                                </button>
                            </div>
                        </>
                    )}

                    {step === 2 && (
                        <>
                            <h2 className="text-sm font-semibold text-slate-900">Langkah 2: Susun Pesan Teks atau 1 Gambar + Caption</h2>
                            <div className="flex gap-3">
                                {(['text', 'image'] as const).map((ct) => (
                                    <button
                                        key={ct}
                                        type="button"
                                        onClick={() => form.setData('content_type', ct)}
                                        className={`px-3 py-1.5 rounded-lg border text-xs font-medium ${
                                            form.data.content_type === ct
                                                ? 'border-emerald-600 bg-emerald-50 text-emerald-800'
                                                : 'border-slate-300 text-slate-600'
                                        }`}
                                    >
                                        {ct === 'text' ? 'Pesan Teks' : 'Gambar + Caption (Maks 5 MB)'}
                                    </button>
                                ))}
                            </div>

                            {form.data.content_type === 'image' && (
                                <div className="space-y-1.5">
                                    <label className="block text-xs font-medium text-slate-600">
                                        Gambar Promo (JPEG / PNG / WebP, maks 5 MB)
                                    </label>
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        onChange={onImageChange}
                                        className="w-full text-xs text-slate-700"
                                    />
                                    {form.data.image && (
                                        <div className="flex items-center justify-between rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-1.5 text-xs text-emerald-800">
                                            <span className="truncate">
                                                Terpilih: <strong>{form.data.image.name}</strong> ({(form.data.image.size / 1024).toFixed(1)} KB)
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    if (imagePreviewUrl) {
                                                        URL.revokeObjectURL(imagePreviewUrl);
                                                    }
                                                    setImagePreviewUrl(null);
                                                    form.setData('image', null);
                                                }}
                                                className="text-rose-600 hover:underline ml-2 shrink-0"
                                            >
                                                Hapus
                                            </button>
                                        </div>
                                    )}
                                </div>
                            )}

                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">
                                    {form.data.content_type === 'image' ? 'Caption Gambar (Opsional)' : 'Isi Pesan Promo'}
                                </label>
                                <textarea
                                    rows={5}
                                    required={form.data.content_type === 'text'}
                                    value={form.data.body_snapshot}
                                    onChange={(e) => form.setData('body_snapshot', e.target.value)}
                                    placeholder="Gunakan {nama} untuk menyapa nama kontak (otomatis fallback 'Kak'). Contoh: Halo {nama}, ada promo spesial..."
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                                <p className="text-[11px] text-slate-500 mt-1">
                                    Tips: tulis <code className="font-mono bg-slate-100 px-1 rounded">{'{nama}'}</code> agar setiap pesan menyapa nama penerima secara personal.
                                </p>
                            </div>

                            <label className="inline-flex items-center gap-2 text-xs text-slate-700">
                                <input
                                    type="checkbox"
                                    checked={form.data.append_opt_out_footer}
                                    onChange={(e) => form.setData('append_opt_out_footer', e.target.checked)}
                                    className="rounded border-slate-300 text-emerald-600"
                                />
                                Otomatis tambahkan pengingat <em>&ldquo;Balas STOP jika tidak ingin menerima info promo lagi&rdquo;</em> (mengurangi risiko blokir/report)
                            </label>

                            <div className="flex justify-between">
                                <button type="button" onClick={() => setStep(1)} className="text-xs text-slate-500 underline">
                                    &larr; Kembali
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setStep(3)}
                                    className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold"
                                >
                                    Lanjut ke Audiens &rarr;
                                </button>
                            </div>
                        </>
                    )}

                    {step === 3 && (
                        <>
                            <h2 className="text-sm font-semibold text-slate-900">Langkah 3: Pilih Audiens Opt-In</h2>
                            <div className="rounded-lg bg-emerald-50 border border-emerald-200 px-3.5 py-2.5 text-xs text-emerald-900">
                                Estimasi penerima unik berstatus <strong>Opt-In Aktif</strong>:{' '}
                                <strong className="text-base">{loadingAudience ? '...' : (audienceCount ?? 0)}</strong> kontak
                            </div>

                            {/* Audience Safety Filters */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs">
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Filter Kontak Aktif (Pernah Chat dalam X Hari)
                                    </label>
                                    <select
                                        value={form.data.warm_days}
                                        onChange={(e) => form.setData('warm_days', e.target.value ? Number(e.target.value) : '')}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                    >
                                        <option value="">Semua Opt-In (termasuk belum pernah chat)</option>
                                        <option value={7}>Pernah chat 7 hari terakhir (Paling Aman)</option>
                                        <option value={30}>Pernah chat 30 hari terakhir (Disarankan)</option>
                                        <option value={90}>Pernah chat 90 hari terakhir</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block font-medium text-slate-700 mb-1">
                                        Jeda Frekuensi per Kontak (Frequency Cap)
                                    </label>
                                    <select
                                        value={form.data.frequency_cap_days}
                                        onChange={(e) => form.setData('frequency_cap_days', Number(e.target.value))}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                    >
                                        <option value={7}>Lewati yang sudah dikirimi 7 hari terakhir (Disarankan)</option>
                                        <option value={3}>Lewati yang sudah dikirimi 3 hari terakhir</option>
                                        <option value={14}>Lewati yang sudah dikirimi 14 hari terakhir</option>
                                        <option value={0}>Nonaktifkan batas frekuensi</option>
                                    </select>
                                </div>
                            </div>

                            <label className="inline-flex items-center gap-2 text-xs text-slate-800">
                                <input
                                    type="checkbox"
                                    checked={form.data.all_opted_in}
                                    onChange={(e) =>
                                        form.setData({
                                            ...form.data,
                                            all_opted_in: e.target.checked,
                                            tags: e.target.checked ? [] : form.data.tags,
                                            contact_ids: e.target.checked ? [] : form.data.contact_ids,
                                        })
                                    }
                                    className="rounded border-slate-300 text-emerald-600"
                                />
                                Kirim ke seluruh kontak Opt-In pada nomor ini
                            </label>

                            {availableTags.length > 0 && (
                                <div>
                                    <div className="text-xs font-medium text-slate-600 mb-1.5">Atau pilih berdasarkan Tag:</div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {availableTags.map((tag) => {
                                            const active = form.data.tags.includes(tag);
                                            return (
                                                <button
                                                    key={tag}
                                                    type="button"
                                                    onClick={() => toggleTag(tag)}
                                                    className={`px-2.5 py-1 rounded-full text-xs border ${
                                                        active
                                                            ? 'bg-emerald-600 text-white border-emerald-600'
                                                            : 'bg-slate-50 text-slate-700 border-slate-300'
                                                    }`}
                                                >
                                                    #{tag}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            <div>
                                <div className="text-xs font-medium text-slate-600 mb-1.5">
                                    Atau pilih kontak manual ({accountContacts.length} Opt-In tersedia):
                                </div>
                                <div className="max-h-48 overflow-y-auto border border-slate-200 rounded-lg divide-y divide-slate-100">
                                    {accountContacts.length === 0 ? (
                                        <p className="p-3 text-xs text-slate-400">
                                            Belum ada kontak berstatus Opt-In pada nomor ini.
                                        </p>
                                    ) : (
                                        accountContacts.map((c) => (
                                            <label key={c.id} className="flex items-center gap-2 px-3 py-2 text-xs hover:bg-slate-50">
                                                <input
                                                    type="checkbox"
                                                    checked={form.data.contact_ids.includes(c.id)}
                                                    onChange={() => toggleContact(c.id)}
                                                    className="rounded border-slate-300 text-emerald-600"
                                                />
                                                <span className="font-medium text-slate-800">
                                                    {c.display_name || c.phone_e164 || c.external_chat_id}
                                                </span>
                                                <span className="font-mono text-[11px] text-slate-400">{c.phone_e164}</span>
                                            </label>
                                        ))
                                    )}
                                </div>
                            </div>

                            <div className="flex justify-between">
                                <button type="button" onClick={() => setStep(2)} className="text-xs text-slate-500 underline">
                                    &larr; Kembali
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setStep(4)}
                                    className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold"
                                >
                                    Lanjut ke Jadwal &rarr;
                                </button>
                            </div>
                        </>
                    )}

                    {step === 4 && (
                        <>
                            <h2 className="text-sm font-semibold text-slate-900">Langkah 4: Jadwal WIB, Batas Kedaluwarsa & Konfirmasi</h2>
                            <div className="flex gap-3">
                                {(['now', 'scheduled'] as const).map((mode) => (
                                    <button
                                        key={mode}
                                        type="button"
                                        onClick={() => form.setData('send_mode', mode)}
                                        className={`px-3 py-1.5 rounded-lg border text-xs font-medium ${
                                            form.data.send_mode === mode
                                                ? 'border-emerald-600 bg-emerald-50 text-emerald-800'
                                                : 'border-slate-300 text-slate-600'
                                        }`}
                                    >
                                        {mode === 'now' ? 'Kirim Sekarang' : 'Jadwalkan (WIB)'}
                                    </button>
                                ))}
                            </div>

                            {form.data.send_mode === 'scheduled' && (
                                <div>
                                    <label className="block text-xs font-medium text-slate-600 mb-1">
                                        Waktu Mulai Kirim (Asia/Jakarta — WIB)
                                    </label>
                                    <input
                                        type="datetime-local"
                                        required
                                        value={form.data.scheduled_at_wib}
                                        onChange={(e) => form.setData('scheduled_at_wib', e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    />
                                </div>
                            )}

                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">
                                    Batas Kedaluwarsa / expires_at WIB (Kosongkan untuk default +24 jam)
                                </label>
                                <input
                                    type="datetime-local"
                                    value={form.data.expires_at_wib}
                                    onChange={(e) => form.setData('expires_at_wib', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>

                            <div className="rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs text-slate-700 space-y-1">
                                <div>
                                    Kampanye: <strong>{form.data.name || '(belum diisi)'}</strong>
                                </div>
                                <div>
                                    Target Opt-In Unik: <strong>{audienceCount ?? 0}</strong> penerima
                                </div>
                                <div className="text-[11px] text-slate-500">
                                    Menekan Konfirmasi akan membekukan snapshot penerima dan konten secara imutabel.
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 pt-2">
                                <button type="button" onClick={() => setStep(3)} className="text-xs text-slate-500 underline">
                                    &larr; Kembali
                                </button>
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        disabled={form.processing}
                                        onClick={submit(false)}
                                        className="px-4 py-2 rounded-lg border border-slate-300 text-slate-700 text-xs font-medium hover:bg-slate-50"
                                    >
                                        Simpan Sebagai Draf
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={form.processing}
                                        className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50"
                                    >
                                        {form.processing ? 'Memproses...' : 'Konfirmasi Snapshot & Jalankan'}
                                    </button>
                                </div>
                            </div>
                        </>
                    )}
                </form>

                {/* Live WhatsApp Bubble Preview */}
                <aside className="lg:col-span-5">
                    <div className="bg-emerald-950 text-emerald-50 rounded-xl p-5 sticky top-6">
                        <h3 className="text-xs font-semibold uppercase tracking-wide text-emerald-300 mb-3">
                            Live Preview Bubble WhatsApp
                        </h3>
                        <div className="bg-white text-slate-900 rounded-xl p-3.5 text-sm shadow-sm space-y-2">
                            {form.data.content_type === 'image' && imagePreviewUrl && (
                                <img
                                    src={imagePreviewUrl}
                                    alt="Pratinjau gambar promo"
                                    className="w-full max-h-56 object-cover rounded-lg border border-slate-200"
                                />
                            )}
                            <p className="whitespace-pre-wrap break-words">
                                {form.data.body_snapshot.trim() ||
                                    (form.data.content_type === 'image'
                                        ? '(Tanpa caption)'
                                        : 'Isi pesan promo Anda akan tampil di sini...')}
                            </p>
                        </div>
                    </div>
                </aside>
            </div>
        </AppLayout>
    );
}
