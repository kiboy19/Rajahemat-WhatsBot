import { useRef, useState, type FormEvent } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime, type SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    connection_status: string;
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
    mergeTargets: MergeTarget[];
    filters: {
        account_id: number | null;
        consent: string;
        needs_review: boolean;
        search: string;
    };
    importSummary: ImportSummary | null;
}

const CONSENT_LABELS: Record<string, { label: string; cls: string }> = {
    opted_in: { label: 'Opt-In Aktif', cls: 'bg-emerald-100 text-emerald-800' },
    opted_out: { label: 'Opt-Out (Berhenti)', cls: 'bg-rose-100 text-rose-800' },
    unknown: { label: 'Belum Ada Izin', cls: 'bg-slate-100 text-slate-600' },
};

export default function ContactsIndex({
    accounts,
    contacts,
    mergeTargets,
    filters,
    importSummary,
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

    const importForm = useForm({
        whatsapp_account_id: accounts[0]?.id ?? ('' as string | number),
        csv_file: null as File | null,
        mark_opted_in: true,
    });

    const applyFilters = (next: Partial<typeof filters>) => {
        const merged = { ...filters, ...next };
        router.get(
            '/contacts',
            {
                account_id: merged.account_id || undefined,
                consent: merged.consent || undefined,
                needs_review: merged.needs_review ? 1 : undefined,
                search: merged.search || undefined,
            },
            { preserveState: true, replace: true },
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

            {/* CSV Import Card */}
            <section className="bg-white rounded-xl border border-slate-200 p-5 mb-6">
                <h2 className="text-sm font-semibold text-slate-900 mb-1">Impor Kontak CSV (Aman Opt-Out)</h2>
                <p className="text-xs text-slate-500 mb-4">
                    Format kolom: <code className="font-mono">phone,display_name,tags</code> (pisahkan tag dengan{' '}
                    <code className="font-mono">|</code>). Kontak yang sudah <strong>Opt-Out</strong> tidak pernah diubah kembali oleh impor CSV.
                </p>

                <form onSubmit={submitImport} className="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                    <div className="md:col-span-3">
                        <label className="block text-xs font-medium text-slate-600 mb-1">Nomor WhatsApp</label>
                        <select
                            required
                            value={importForm.data.whatsapp_account_id}
                            onChange={(e) => importForm.setData('whatsapp_account_id', Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        >
                            {accounts.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.label}
                                </option>
                            ))}
                        </select>
                    </div>

                    <div className="md:col-span-4">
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

                    <div className="md:col-span-3">
                        <label className="inline-flex items-center gap-2 text-xs text-slate-700 py-2">
                            <input
                                type="checkbox"
                                checked={importForm.data.mark_opted_in}
                                onChange={(e) => importForm.setData('mark_opted_in', e.target.checked)}
                                className="rounded border-slate-300 text-emerald-600"
                            />
                            Tandai kontak baru/unknown sebagai Opt-In
                        </label>
                    </div>

                    <div className="md:col-span-2">
                        <button
                            type="submit"
                            disabled={importForm.processing}
                            className="w-full px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50"
                        >
                            {importForm.processing ? 'Mengimpor...' : 'Impor CSV'}
                        </button>
                    </div>
                </form>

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

            {/* Filter Bar */}
            <div className="bg-white rounded-xl border border-slate-200 p-4 mb-4 flex flex-wrap gap-3 items-center">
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
            <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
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
