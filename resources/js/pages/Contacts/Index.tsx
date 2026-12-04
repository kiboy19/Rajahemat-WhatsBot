import { useRef, useState, type FormEvent } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { WahaSyncModal, type WahaSyncPreviewPayload } from '../../components/WahaSyncModal';
import { formatWibTime, type SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    connection_status: string;
    requires_manual_verification: boolean;
    can_sync: boolean;
}

interface PaginationMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

interface SyncSummary {
    created: number;
    updated: number;
    opted_in_applied: number;
    skipped_opted_out: number;
}

interface ContactRow {
    id: number;
    whatsapp_account_id: number;
    account_label: string;
    external_chat_id: string;
    external_lid: string | null;
    phone_e164: string | null;
    display_name: string | null;
    identity_needs_review: boolean;
    tags: string[];
    consent_status: 'opted_in' | 'opted_out' | 'unknown';
    consent_source: string | null;
    consented_at: string | null;
    revoked_at: string | null;
}

interface MergeTarget {
    id: number;
    whatsapp_account_id: number;
    phone_e164: string;
    display_name: string | null;
}

interface ConsentHistoryRow {
    id: number;
    previous_status: string | null;
    new_status: string;
    source: string;
    actor_name: string | null;
    note: string | null;
    created_at: string | null;
}

interface ImportSummary {
    created: number;
    updated: number;
    opted_in_applied: number;
    skipped_opted_out: number;
    invalid_rows: number;
    row_errors: string[];
}

interface ContactsPageProps {
    accounts: AccountOption[];
    contacts: ContactRow[];
    pagination: PaginationMeta;
    mergeTargets: MergeTarget[];
    filters: {
        account_id: number | null;
        consent: string;
        needs_review: boolean;
        search: string;
    };
    importSummary: ImportSummary | null;
    syncSummary: SyncSummary | null;
}

function getXsrfTokenFromCookie(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

const CONSENT_LABELS: Record<string, { label: string; cls: string }> = {
    opted_in: { label: 'Opt-In Aktif', cls: 'bg-emerald-100 text-emerald-800' },
    opted_out: { label: 'Opt-Out (Berhenti)', cls: 'bg-rose-100 text-rose-800' },
    unknown: { label: 'Belum Ada Izin', cls: 'bg-slate-100 text-slate-600' },
};

export default function ContactsIndex({
    accounts,
    contacts,
    pagination,
    mergeTargets,
    filters,
    importSummary,
    syncSummary,
}: ContactsPageProps) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [searchText, setSearchText] = useState(filters.search);
    const [editingTagsContact, setEditingTagsContact] = useState<ContactRow | null>(null);
    const [tagsInput, setTagsInput] = useState('');
    const [consentContact, setConsentContact] = useState<ContactRow | null>(null);
    const [consentStatus, setConsentStatus] = useState<'opted_in' | 'opted_out' | 'unknown'>('opted_in');
    const [consentNote, setConsentNote] = useState('');
    const [mergeTargetByContact, setMergeTargetByContact] = useState<Record<number, string>>({});
    const [historyDrawer, setHistoryDrawer] = useState<{ contact: ContactRow; rows: ConsentHistoryRow[] } | null>(null);
    const [loadingHistory, setLoadingHistory] = useState(false);
    const [historyError, setHistoryError] = useState<string | null>(null);
    const csvFileInputRef = useRef<HTMLInputElement | null>(null);

    const firstSyncableAccount = accounts.find((a) => a.can_sync) ?? accounts[0];
    const [syncAccountId, setSyncAccountId] = useState<number | string>(firstSyncableAccount?.id ?? '');
    const [syncSource, setSyncSource] = useState<'both' | 'contacts' | 'chats'>('both');
    const [loadingSyncPreview, setLoadingSyncPreview] = useState(false);
    const [syncPreviewError, setSyncPreviewError] = useState<string | null>(null);
    const [syncPreview, setSyncPreview] = useState<WahaSyncPreviewPayload | null>(null);
    const [committingSync, setCommittingSync] = useState(false);
    const [syncCommitError, setSyncCommitError] = useState<string | null>(null);

    const selectedSyncAccount = accounts.find((a) => a.id === Number(syncAccountId));

    const importForm = useForm({
        whatsapp_account_id: accounts[0]?.id ?? ('' as string | number),
        csv_file: null as File | null,
        mark_opted_in: true,
    });

    const applyFilters = (next: Partial<typeof filters>, page?: number) => {
        const merged = { ...filters, ...next };
        router.get(
            '/contacts',
            {
                account_id: merged.account_id || undefined,
                consent: merged.consent || undefined,
                needs_review: merged.needs_review ? 1 : undefined,
                search: merged.search || undefined,
                page: page && page > 1 ? page : undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const requestSyncPreview = async (e: FormEvent) => {
        e.preventDefault();
        if (!syncAccountId || loadingSyncPreview) return;

        setLoadingSyncPreview(true);
        setSyncPreviewError(null);
        setSyncCommitError(null);

        try {
            const res = await fetch('/contacts/waha-sync/preview', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': getXsrfTokenFromCookie(),
                },
                body: JSON.stringify({
                    whatsapp_account_id: Number(syncAccountId),
                    source: syncSource,
                }),
            });

            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                if (res.status === 419) {
                    setSyncPreviewError('Sesi halaman kedaluwarsa. Muat ulang (refresh) halaman lalu coba lagi.');
                    return;
                }
                if (res.status === 429) {
                    setSyncPreviewError('Terlalu banyak permintaan sinkronisasi dalam 1 menit. Tunggu sebentar lalu coba lagi.');
                    return;
                }
                const validationMsg =
                    json?.errors?.whatsapp_account_id?.[0] ??
                    json?.errors?.source?.[0] ??
                    json?.message ??
                    `Gagal menarik pratinjau kontak (HTTP ${res.status}).`;
                setSyncPreviewError(validationMsg);
                return;
            }

            setSyncPreview(json as WahaSyncPreviewPayload);
        } catch {
            setSyncPreviewError('Gagal terhubung ke server saat menarik kontak dari WhatsApp.');
        } finally {
            setLoadingSyncPreview(false);
        }
    };

    const commitSyncSelection = (payload: {
        selected_keys: string[];
        mark_opted_in: boolean;
        extra_tags: string;
    }) => {
        if (!syncPreview) return;

        setCommittingSync(true);
        setSyncCommitError(null);

        router.post(
            '/contacts/waha-sync/commit',
            {
                whatsapp_account_id: syncPreview.whatsapp_account_id,
                sync_token: syncPreview.sync_token,
                selected_keys: payload.selected_keys,
                mark_opted_in: payload.mark_opted_in,
                extra_tags: payload.extra_tags,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSyncPreview(null);
                },
                onError: (errors) => {
                    const firstErr = Object.values(errors)[0];
                    setSyncCommitError(
                        errors.sync_token ||
                            errors.selected_keys ||
                            errors.extra_tags ||
                            errors.whatsapp_account_id ||
                            firstErr ||
                            'Gagal menyimpan kontak terpilih.',
                    );
                },
                onFinish: () => {
                    setCommittingSync(false);
                },
            },
        );
    };

    const submitImport = (e: FormEvent) => {
        e.preventDefault();
        importForm.post('/contacts/import', {
            forceFormData: true,
            onSuccess: () => {
                importForm.reset('csv_file');
                if (csvFileInputRef.current) {
                    csvFileInputRef.current.value = '';
                }
            },
        });
    };

    const openConsentModal = (c: ContactRow) => {
        setConsentContact(c);
        setConsentStatus(c.consent_status);
        setConsentNote('');
    };

    const submitConsent = (e: FormEvent) => {
        e.preventDefault();
        if (!consentContact) return;
        router.post(
            `/contacts/${consentContact.id}/consent`,
            { status: consentStatus, note: consentNote },
            {
                preserveScroll: true,
                onSuccess: () => setConsentContact(null),
            },
        );
    };

    const submitTags = (e: FormEvent) => {
        e.preventDefault();
        if (!editingTagsContact) return;
        router.patch(
            `/contacts/${editingTagsContact.id}/tags`,
            { tags: tagsInput },
            {
                preserveScroll: true,
                onSuccess: () => setEditingTagsContact(null),
            },
        );
    };

    const openHistory = async (c: ContactRow) => {
        setLoadingHistory(true);
        setHistoryError(null);
        try {
            const res = await fetch(`/contacts/${c.id}/consent-history`, {
                headers: { Accept: 'application/json' },
            });
            if (!res.ok) {
                setHistoryError(`Gagal memuat riwayat persetujuan (HTTP ${res.status}).`);
                return;
            }
            const json = await res.json();
            setHistoryDrawer({ contact: c, rows: json.histories ?? [] });
        } catch {
            setHistoryError('Gagal terhubung ke server saat memuat riwayat persetujuan.');
        } finally {
            setLoadingHistory(false);
        }
    };

    return (
        <AppLayout title="Kontak & Persetujuan Promosi">
            <Head title="Kontak & Persetujuan" />

            {/* Top Action Cards: WAHA Contact Sync + CSV Import */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
                {/* WAHA Sync Card */}
                <section className="royale-card-lg p-5 flex flex-col justify-between">
                    <div>
                        <h2 className="font-display text-sm font-bold text-[#14162E] mb-1 flex items-center gap-2">
                            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 text-xs">
                                <i className="fa-brands fa-whatsapp" aria-hidden="true" />
                            </span>
                            Ekstrak &amp; Sinkronisasi Kontak dari WhatsApp
                        </h2>
                        <p className="text-xs text-slate-500 mb-4">
                            Tarik kontak HP dan/atau riwayat chat 1-on-1 untuk persiapan broadcast. Anda dapat memilih dan membuang nomor pribadi di pratinjau sebelum disimpan.
                        </p>

                        <form onSubmit={requestSyncPreview} className="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                            <div className="sm:col-span-5">
                                <label className="block text-xs font-medium text-slate-600 mb-1">Nomor WhatsApp</label>
                                <select
                                    required
                                    value={syncAccountId}
                                    onChange={(e) => {
                                        setSyncAccountId(Number(e.target.value));
                                        setSyncPreviewError(null);
                                    }}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                >
                                    {accounts.length === 0 ? (
                                        <option value="">Belum ada nomor WA</option>
                                    ) : (
                                        accounts.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.label}
                                                {!a.can_sync ? ' (Belum aktif/verifikasi)' : ''}
                                            </option>
                                        ))
                                    )}
                                </select>
                            </div>

                            <div className="sm:col-span-4">
                                <label className="block text-xs font-medium text-slate-600 mb-1">Sumber Data</label>
                                <select
                                    value={syncSource}
                                    onChange={(e) => setSyncSource(e.target.value as typeof syncSource)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                >
                                    <option value="both">Keduanya (Kontak + Chat)</option>
                                    <option value="contacts">Kontak Tersimpan di HP</option>
                                    <option value="chats">Riwayat Chat 1-on-1</option>
                                </select>
                            </div>

                            <div className="sm:col-span-3">
                                <button
                                    type="submit"
                                    disabled={loadingSyncPreview || !selectedSyncAccount?.can_sync}
                                    className="royale-btn-primary w-full py-2 text-xs"
                                >
                                    <i
                                        className={
                                            loadingSyncPreview ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-arrows-rotate'
                                        }
                                        aria-hidden="true"
                                    />
                                    <span>{loadingSyncPreview ? 'Menarik...' : 'Tarik Pratinjau'}</span>
                                </button>
                            </div>
                        </form>

                        {selectedSyncAccount && !selectedSyncAccount.can_sync && (
                            <p className="mt-2 text-[11px] text-amber-700">
                                Nomor ini belum berstatus Working/terverifikasi. Aktifkan dulu di menu Nomor WA &amp; QR.
                            </p>
                        )}

                        {syncPreviewError && (
                            <div className="mt-3 rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700">
                                {syncPreviewError}
                            </div>
                        )}
                    </div>

                    {syncSummary && (
                        <div className="mt-4 rounded-lg bg-emerald-50/70 border border-emerald-200 p-3 text-xs text-slate-700">
                            <div className="font-semibold text-slate-900 mb-0.5">Ringkasan Sinkronisasi WA Terakhir:</div>
                            <div>
                                Baru: <strong>{syncSummary.created}</strong> · Diperbarui:{' '}
                                <strong>{syncSummary.updated}</strong> · Opt-In diterapkan:{' '}
                                <strong className="text-emerald-700">{syncSummary.opted_in_applied}</strong> · Opt-Out dilindungi:{' '}
                                <strong className="text-amber-700">{syncSummary.skipped_opted_out}</strong>
                            </div>
                        </div>
                    )}
                </section>

                {/* CSV Import Card */}
                <section className="royale-card-lg p-5 flex flex-col justify-between">
                    <div>
                        <h2 className="font-display text-sm font-bold text-[#14162E] mb-1 flex items-center gap-2">
                            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                                <i className="fa-solid fa-file-csv" aria-hidden="true" />
                            </span>
                            Impor Kontak CSV (Aman Opt-Out)
                        </h2>
                        <p className="text-xs text-slate-500 mb-4">
                            Format kolom: <code className="font-mono">phone,display_name,tags</code> (pisahkan tag dengan{' '}
                            <code className="font-mono">|</code>). Kontak yang sudah <strong>Opt-Out</strong> tidak pernah diubah kembali.
                        </p>

                        <form onSubmit={submitImport} className="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
                            <div className="sm:col-span-5">
                                <label className="block text-xs font-medium text-slate-600 mb-1">Nomor WhatsApp</label>
                                <select
                                    required
                                    value={importForm.data.whatsapp_account_id}
                                    onChange={(e) => importForm.setData('whatsapp_account_id', Number(e.target.value))}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="sm:col-span-7">
                                <label className="block text-xs font-medium text-slate-600 mb-1">File CSV (maks 2 MB)</label>
                                <input
                                    ref={csvFileInputRef}
                                    type="file"
                                    accept=".csv,text/csv,text/plain"
                                    required
                                    onChange={(e) => importForm.setData('csv_file', e.target.files?.[0] ?? null)}
                                    className="w-full text-xs text-slate-700 file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-slate-100 file:text-slate-700"
                                />
                                {importForm.errors.csv_file && (
                                    <p className="text-xs text-rose-600 mt-1">{importForm.errors.csv_file}</p>
                                )}
                            </div>

                            <div className="sm:col-span-8">
                                <label className="inline-flex items-center gap-2 text-xs text-slate-700 py-1">
                                    <input
                                        type="checkbox"
                                        checked={importForm.data.mark_opted_in}
                                        onChange={(e) => importForm.setData('mark_opted_in', e.target.checked)}
                                        className="rounded border-slate-300 text-emerald-600"
                                    />
                                    Tandai kontak baru/unknown sebagai Opt-In
                                </label>
                            </div>

                            <div className="sm:col-span-4">
                                <button
                                    type="submit"
                                    disabled={importForm.processing}
                                    className="w-full px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50"
                                >
                                    {importForm.processing ? 'Mengimpor...' : 'Impor CSV'}
                                </button>
                            </div>
                        </form>
                    </div>

                    {importSummary && (
                        <div className="mt-4 rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs text-slate-700 space-y-1">
                            <div className="font-semibold text-slate-900">Ringkasan Impor Terakhir:</div>
                            <div>
                                Baru: <strong>{importSummary.created}</strong> · Diperbarui:{' '}
                                <strong>{importSummary.updated}</strong> · Opt-In diterapkan:{' '}
                                <strong className="text-emerald-700">{importSummary.opted_in_applied}</strong> · Opt-Out dilindungi:{' '}
                                <strong className="text-amber-700">{importSummary.skipped_opted_out}</strong> · Baris invalid:{' '}
                                <strong className="text-rose-700">{importSummary.invalid_rows}</strong>
                            </div>
                            {importSummary.row_errors.length > 0 && (
                                <ul className="list-disc list-inside text-rose-600">
                                    {importSummary.row_errors.map((err, i) => (
                                        <li key={i}>{err}</li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}
                </section>
            </div>

            {/* Filter Bar */}
            <div className="royale-card-lg p-4 mb-4 flex flex-wrap gap-3 items-center">
                <select
                    value={filters.account_id ?? ''}
                    onChange={(e) => applyFilters({ account_id: e.target.value ? Number(e.target.value) : null })}
                    className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                >
                    <option value="">Semua Nomor</option>
                    {accounts.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.label}
                        </option>
                    ))}
                </select>

                <select
                    value={filters.consent}
                    onChange={(e) => applyFilters({ consent: e.target.value })}
                    className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                >
                    <option value="">Semua Status Izin</option>
                    <option value="opted_in">Opt-In Aktif</option>
                    <option value="opted_out">Opt-Out (Berhenti)</option>
                    <option value="unknown">Belum Ada Izin</option>
                </select>

                <label className="inline-flex items-center gap-1.5 text-xs text-slate-700">
                    <input
                        type="checkbox"
                        checked={filters.needs_review}
                        onChange={(e) => applyFilters({ needs_review: e.target.checked })}
                        className="rounded border-slate-300 text-amber-600"
                    />
                    Perlu Pencocokan Nomor (@lid)
                </label>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        applyFilters({ search: searchText });
                    }}
                    className="flex gap-1.5 ml-auto"
                >
                    <input
                        type="text"
                        value={searchText}
                        onChange={(e) => setSearchText(e.target.value)}
                        placeholder="Cari nama / nomor..."
                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs w-52"
                    />
                    <button
                        type="submit"
                        className="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                    >
                        Cari
                    </button>
                </form>
            </div>

            {(pageErrors.target_contact_id || pageErrors.contact || pageErrors.csv_file || historyError) && (
                <div className="mb-4 rounded-lg bg-rose-50 border border-rose-200 px-4 py-2.5 text-xs text-rose-700 space-y-1">
                    {pageErrors.target_contact_id && <div>{pageErrors.target_contact_id}</div>}
                    {pageErrors.contact && <div>{pageErrors.contact}</div>}
                    {pageErrors.csv_file && <div>{pageErrors.csv_file}</div>}
                    {historyError && <div>{historyError}</div>}
                </div>
            )}

            {/* Contacts Table */}
            <div className="royale-card-lg overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-3">Kontak</th>
                            <th className="px-4 py-3">Nomor WA</th>
                            <th className="px-4 py-3">Tag</th>
                            <th className="px-4 py-3">Status Izin</th>
                            <th className="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {contacts.length === 0 ? (
                            <tr>
                                <td colSpan={5} className="px-4 py-8 text-center text-slate-400">
                                    Belum ada kontak sesuai filter.
                                </td>
                            </tr>
                        ) : (
                            contacts.map((c) => {
                                const badge = CONSENT_LABELS[c.consent_status] ?? CONSENT_LABELS.unknown;
                                const sameAccountTargets = mergeTargets.filter(
                                    (t) => t.whatsapp_account_id === c.whatsapp_account_id && t.id !== c.id,
                                );
                                return (
                                    <tr key={c.id} className="hover:bg-slate-50/70">
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-slate-900">
                                                {c.display_name || c.phone_e164 || c.external_chat_id}
                                            </div>
                                            <div className="font-mono text-[11px] text-slate-500">
                                                {c.phone_e164 ?? c.external_chat_id}
                                            </div>
                                            {c.identity_needs_review && (
                                                <div className="mt-1 space-y-1">
                                                    <span className="inline-block px-2 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-medium">
                                                        Perlu Pencocokan Nomor (@lid)
                                                    </span>
                                                    {sameAccountTargets.length > 0 && (
                                                        <div className="flex items-center gap-1.5 mt-1">
                                                            <select
                                                                value={mergeTargetByContact[c.id] ?? ''}
                                                                onChange={(e) =>
                                                                    setMergeTargetByContact({
                                                                        ...mergeTargetByContact,
                                                                        [c.id]: e.target.value,
                                                                    })
                                                                }
                                                                className="rounded border border-slate-300 px-2 py-1 text-[11px]"
                                                            >
                                                                <option value="">Gabung ke kontak...</option>
                                                                {sameAccountTargets.map((t) => (
                                                                    <option key={t.id} value={t.id}>
                                                                        {t.phone_e164} {t.display_name ? `(${t.display_name})` : ''}
                                                                    </option>
                                                                ))}
                                                            </select>
                                                            <button
                                                                type="button"
                                                                disabled={!mergeTargetByContact[c.id]}
                                                                onClick={() =>
                                                                    router.post(`/contacts/${c.id}/merge`, {
                                                                        target_contact_id: Number(mergeTargetByContact[c.id]),
                                                                    })
                                                                }
                                                                className="px-2 py-1 rounded bg-amber-600 text-white text-[11px] font-medium disabled:opacity-40"
                                                            >
                                                                Gabung
                                                            </button>
                                                        </div>
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-slate-700">{c.account_label}</td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-wrap gap-1">
                                                {c.tags.length === 0 ? (
                                                    <span className="text-slate-400">-</span>
                                                ) : (
                                                    c.tags.map((t) => (
                                                        <span
                                                            key={t}
                                                            className="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px]"
                                                        >
                                                            {t}
                                                        </span>
                                                    ))
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}>
                                                {badge.label}
                                            </span>
                                            {c.revoked_at && c.consent_status === 'opted_out' && (
                                                <div className="text-[10px] text-slate-400 mt-0.5">
                                                    Berhenti: {formatWibTime(c.revoked_at)} WIB
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right space-x-2.5 whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setEditingTagsContact(c);
                                                    setTagsInput(c.tags.join(', '));
                                                }}
                                                className="text-slate-600 hover:underline"
                                            >
                                                Edit Tag
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => openConsentModal(c)}
                                                className="text-emerald-700 font-medium hover:underline"
                                            >
                                                Ubah Izin
                                            </button>
                                            <button
                                                type="button"
                                                disabled={loadingHistory}
                                                onClick={() => openHistory(c)}
                                                className="text-sky-700 hover:underline"
                                            >
                                                Riwayat
                                            </button>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>

            {/* Pagination Bar */}
            {pagination && pagination.total > 0 && (
                <div className="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                    <div>
                        Menampilkan <strong>{pagination.from ?? 0}</strong>&ndash;<strong>{pagination.to ?? 0}</strong> dari{' '}
                        <strong>{pagination.total}</strong> kontak
                    </div>
                    {pagination.last_page > 1 && (
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                disabled={pagination.current_page <= 1}
                                onClick={() => applyFilters({}, pagination.current_page - 1)}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                            >
                                Sebelumnya
                            </button>
                            <span>
                                Halaman <strong>{pagination.current_page}</strong> / {pagination.last_page}
                            </span>
                            <button
                                type="button"
                                disabled={pagination.current_page >= pagination.last_page}
                                onClick={() => applyFilters({}, pagination.current_page + 1)}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                            >
                                Berikutnya
                            </button>
                        </div>
                    )}
                </div>
            )}

            {/* WAHA Contact Sync Preview & Select Modal */}
            {syncPreview && (
                <WahaSyncModal
                    key={syncPreview.sync_token}
                    preview={syncPreview}
                    submitting={committingSync}
                    commitError={syncCommitError}
                    onClose={() => {
                        setSyncPreview(null);
                        setSyncCommitError(null);
                    }}
                    onCommit={commitSyncSelection}
                />
            )}

            {/* Edit Tags Modal */}
            {editingTagsContact && (
                <div className="fixed inset-0 bg-black/40 flex items-center justify-center p-4 z-50">
                    <form onSubmit={submitTags} className="bg-white rounded-xl max-w-md w-full p-5 space-y-3 shadow-xl">
                        <h3 className="text-sm font-semibold text-slate-900">
                            Edit Tag — {editingTagsContact.display_name || editingTagsContact.phone_e164}
                        </h3>
                        <input
                            type="text"
                            value={tagsInput}
                            onChange={(e) => setTagsInput(e.target.value)}
                            placeholder="vip, reseller, jakarta"
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                        {pageErrors.tags && <p className="text-xs text-rose-600">{pageErrors.tags}</p>}
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setEditingTagsContact(null)}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 text-xs"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="px-4 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-semibold"
                            >
                                Simpan Tag
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Manual Consent Override Modal */}
            {consentContact && (
                <div className="fixed inset-0 bg-black/40 flex items-center justify-center p-4 z-50">
                    <form onSubmit={submitConsent} className="bg-white rounded-xl max-w-md w-full p-5 space-y-3 shadow-xl">
                        <h3 className="text-sm font-semibold text-slate-900">
                            Ubah Status Izin — {consentContact.display_name || consentContact.phone_e164}
                        </h3>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Status Baru</label>
                            <select
                                value={consentStatus}
                                onChange={(e) => setConsentStatus(e.target.value as typeof consentStatus)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            >
                                <option value="opted_in">Opt-In Aktif</option>
                                <option value="opted_out">Opt-Out (Berhenti)</option>
                                <option value="unknown">Belum Ada Izin</option>
                            </select>
                            {pageErrors.status && <p className="text-xs text-rose-600 mt-1">{pageErrors.status}</p>}
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">
                                Catatan Audit{' '}
                                {consentContact.consent_status === 'opted_out' && consentStatus === 'opted_in' && (
                                    <span className="text-rose-600">(Wajib untuk Re-Opt-In!)</span>
                                )}
                            </label>
                            <textarea
                                rows={3}
                                required={consentContact.consent_status === 'opted_out' && consentStatus === 'opted_in'}
                                value={consentNote}
                                onChange={(e) => setConsentNote(e.target.value)}
                                placeholder="Tuliskan bukti / alasan perubahan persetujuan..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                            {pageErrors.note && <p className="text-xs text-rose-600 mt-1">{pageErrors.note}</p>}
                        </div>
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setConsentContact(null)}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 text-xs"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="px-4 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700"
                            >
                                Simpan Persetujuan
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Consent History Drawer */}
            {historyDrawer && (
                <div className="fixed inset-0 bg-black/40 flex justify-end z-50">
                    <div className="bg-white w-full max-w-md h-full p-5 overflow-y-auto shadow-2xl">
                        <div className="flex items-center justify-between border-b border-slate-200 pb-3 mb-4">
                            <div>
                                <h3 className="text-sm font-semibold text-slate-900">Riwayat Persetujuan (Permanen)</h3>
                                <p className="text-xs text-slate-500">
                                    {historyDrawer.contact.display_name || historyDrawer.contact.phone_e164}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setHistoryDrawer(null)}
                                className="text-xs text-slate-500 hover:text-slate-900 underline"
                            >
                                Tutup
                            </button>
                        </div>

                        {historyDrawer.rows.length === 0 ? (
                            <p className="text-xs text-slate-400">Belum ada catatan riwayat perubahan izin.</p>
                        ) : (
                            <div className="space-y-3">
                                {historyDrawer.rows.map((h) => (
                                    <div key={h.id} className="rounded-lg border border-slate-200 p-3 text-xs space-y-1">
                                        <div className="flex items-center justify-between">
                                            <span className="font-semibold text-slate-900">
                                                {h.previous_status ?? 'unknown'} &rarr; {h.new_status}
                                            </span>
                                            <span className="text-[11px] text-slate-400">
                                                {formatWibTime(h.created_at)} WIB
                                            </span>
                                        </div>
                                        <div className="text-[11px] text-slate-500">
                                            Sumber: {h.source} {h.actor_name ? `· Oleh: ${h.actor_name}` : ''}
                                        </div>
                                        {h.note && <p className="text-slate-700">{h.note}</p>}
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
