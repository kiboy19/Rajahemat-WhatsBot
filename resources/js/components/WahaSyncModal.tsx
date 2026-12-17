import { useEffect, useMemo, useState, type FormEvent } from 'react';

export interface WahaSyncPreviewItem {
    key: string;
    phone_e164: string;
    chat_id: string;
    external_lid: string | null;
    display_name: string | null;
    source_tags: string[];
    match_status: 'new' | 'existing_unknown' | 'existing_opted_in' | 'existing_opted_out';
    default_selected: boolean;
}

export interface WahaSyncPreviewPayload {
    sync_token: string;
    whatsapp_account_id: number;
    account_label: string;
    source: 'contacts' | 'chats' | 'both';
    expires_at: string;
    truncated: boolean;
    skipped_stats: {
        groups?: number;
        non_personal?: number;
        self?: number;
        unresolved_lid?: number;
        invalid_phone?: number;
        not_saved_contact?: number;
    };
    counts: {
        total: number;
        new: number;
        existing_unknown: number;
        existing_opted_in: number;
        existing_opted_out: number;
    };
    items: WahaSyncPreviewItem[];
}

interface WahaSyncModalProps {
    preview: WahaSyncPreviewPayload;
    submitting: boolean;
    commitError: string | null;
    onClose: () => void;
    onCommit: (payload: {
        selected_keys: string[];
        mark_opted_in: boolean;
        extra_tags: string;
    }) => void;
}

const MATCH_BADGES: Record<WahaSyncPreviewItem['match_status'], { label: string; cls: string }> = {
    new: { label: 'Kontak Baru', cls: 'bg-sky-100 text-sky-800' },
    existing_unknown: { label: 'Sudah Ada · Belum Ada Izin', cls: 'bg-slate-100 text-slate-700' },
    existing_opted_in: { label: 'Sudah Ada · Opt-In', cls: 'bg-emerald-100 text-emerald-800' },
    existing_opted_out: { label: 'Opt-Out · Dilindungi', cls: 'bg-rose-100 text-rose-800' },
};

const SOURCE_LABELS: Record<string, string> = {
    'wa-kontak': 'Kontak HP',
    'wa-chat': 'Riwayat Chat',
};

const PAGE_SLICE = 200;

export function WahaSyncModal({
    preview,
    submitting,
    commitError,
    onClose,
    onCommit,
}: WahaSyncModalProps) {
    const [selectedKeys, setSelectedKeys] = useState<Set<string>>(
        () => new Set(preview.items.filter((i) => i.default_selected).map((i) => i.key)),
    );
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<string>('all');
    const [sourceFilter, setSourceFilter] = useState<string>('all');
    const [extraTags, setExtraTags] = useState('');
    const [markOptedIn, setMarkOptedIn] = useState(true);
    const [visibleLimit, setVisibleLimit] = useState(PAGE_SLICE);

    useEffect(() => {
        const handleKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape' && !submitting) {
                onClose();
            }
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [submitting, onClose]);

    const filteredItems = useMemo(() => {
        const needle = search.trim().toLowerCase();

        return preview.items.filter((item) => {
            if (statusFilter === 'new' && item.match_status !== 'new') return false;
            if (statusFilter === 'existing' && item.match_status === 'new') return false;
            if (statusFilter === 'opted_out' && item.match_status !== 'existing_opted_out') return false;

            if (sourceFilter !== 'all' && !item.source_tags.includes(sourceFilter)) return false;

            if (needle !== '') {
                const name = (item.display_name ?? '').toLowerCase();
                const phone = item.phone_e164.toLowerCase();
                if (!name.includes(needle) && !phone.includes(needle)) {
                    return false;
                }
            }

            return true;
        });
    }, [preview.items, search, statusFilter, sourceFilter]);

    const visibleItems = useMemo(
        () => filteredItems.slice(0, visibleLimit),
        [filteredItems, visibleLimit],
    );

    const skippedSummaryParts = useMemo(() => {
        const s = preview.skipped_stats;
        const parts: string[] = [];
        if ((s.groups ?? 0) > 0) parts.push(`${s.groups} grup`);
        if ((s.non_personal ?? 0) > 0) parts.push(`${s.non_personal} status/saluran`);
        if ((s.self ?? 0) > 0) parts.push(`${s.self} nomor sendiri`);
        if ((s.not_saved_contact ?? 0) > 0) parts.push(`${s.not_saved_contact} belum tersimpan di HP`);
        if ((s.unresolved_lid ?? 0) > 0) parts.push(`${s.unresolved_lid} @lid tanpa nomor`);
        if ((s.invalid_phone ?? 0) > 0) parts.push(`${s.invalid_phone} format nomor tidak valid`);
        return parts;
    }, [preview.skipped_stats]);

    const toggleOne = (key: string) => {
        if (submitting) return;
        setSelectedKeys((prev) => {
            const next = new Set(prev);
            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }
            return next;
        });
    };

    const selectAllFiltered = () => {
        setSelectedKeys((prev) => {
            const next = new Set(prev);
            for (const item of filteredItems) {
                if (item.match_status !== 'existing_opted_out') {
                    next.add(item.key);
                }
            }
            return next;
        });
    };

    const clearAllFiltered = () => {
        setSelectedKeys((prev) => {
            const next = new Set(prev);
            for (const item of filteredItems) {
                next.delete(item.key);
            }
            return next;
        });
    };

    const uncheckAll = () => {
        if (submitting) return;
        setSelectedKeys(new Set());
    };

    const selectableFilteredKeys = useMemo(
        () => filteredItems.filter((i) => i.match_status !== 'existing_opted_out').map((i) => i.key),
        [filteredItems],
    );

    const allFilteredSelected =
        selectableFilteredKeys.length > 0 && selectableFilteredKeys.every((k) => selectedKeys.has(k));

    const toggleMasterFiltered = () => {
        if (submitting) return;
        if (allFilteredSelected) {
            clearAllFiltered();
        } else {
            selectAllFiltered();
        }
    };

    const isFilteredView = search.trim() !== '' || statusFilter !== 'all' || sourceFilter !== 'all';

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (selectedKeys.size === 0 || submitting) return;
        onCommit({
            selected_keys: Array.from(selectedKeys),
            mark_opted_in: markOptedIn,
            extra_tags: extraTags,
        });
    };

    return (
        <div className="fixed inset-0 bg-[#14162E]/50 backdrop-blur-xs flex items-center justify-center p-4 z-50">
            <form
                onSubmit={handleSubmit}
                className="bg-white rounded-[22px] border border-[#E2E7F5] max-w-4xl w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden"
            >
                {/* Header */}
                <div className="px-6 py-4 border-b border-[#E2E7F5] flex items-start justify-between gap-4">
                    <div className="flex items-start gap-3">
                        <span className="royale-icon-tile bg-indigo-50 text-indigo-700">
                            <i className="fa-brands fa-whatsapp" aria-hidden="true" />
                        </span>
                        <div>
                            <h3 className="font-display text-base font-bold text-[#14162E]">
                                Pratinjau &amp; Pilih Kontak WhatsApp — {preview.account_label}
                            </h3>
                            <p className="text-xs text-[#515678] mt-0.5">
                                Buang centang nomor pribadi/keluarga sebelum menyimpan. Kontak <strong>Opt-Out</strong>{' '}
                                tetap terkunci aman.
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        disabled={submitting}
                        onClick={onClose}
                        aria-label="Tutup pratinjau"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-xl text-[#7C82A1] hover:bg-[#F3F5FB] hover:text-[#14162E]"
                    >
                        <i className="fa-solid fa-xmark" aria-hidden="true" />
                    </button>
                </div>

                {/* Summary & Warnings */}
                <div className="px-5 py-3 bg-slate-50 border-b border-slate-200 space-y-2 text-xs">
                    <div className="flex flex-wrap gap-2 items-center">
                        <span className="px-2.5 py-1 rounded-full bg-white border border-slate-200 text-slate-800">
                            Total Kandidat: <strong>{preview.counts.total}</strong>
                        </span>
                        <span className="px-2.5 py-1 rounded-full bg-sky-50 border border-sky-200 text-sky-800">
                            Baru: <strong>{preview.counts.new}</strong>
                        </span>
                        <span className="px-2.5 py-1 rounded-full bg-slate-100 border border-slate-200 text-slate-700">
                            Sudah Ada (Belum Izin): <strong>{preview.counts.existing_unknown}</strong>
                        </span>
                        <span className="px-2.5 py-1 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-800">
                            Sudah Opt-In: <strong>{preview.counts.existing_opted_in}</strong>
                        </span>
                        {preview.counts.existing_opted_out > 0 && (
                            <span className="px-2.5 py-1 rounded-full bg-rose-50 border border-rose-200 text-rose-800">
                                Opt-Out Terkunci: <strong>{preview.counts.existing_opted_out}</strong>
                            </span>
                        )}
                    </div>

                    {skippedSummaryParts.length > 0 && (
                        <div className="text-[11px] text-slate-500">
                            Otomatis dilewati: {skippedSummaryParts.join(', ')}.
                        </div>
                    )}

                    {preview.truncated && (
                        <div className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-1.5 text-[11px] text-amber-800">
                            Hasil dibatasi maksimal 5.000 kontak per tarikan agar server tetap stabil.
                        </div>
                    )}

                    {commitError && (
                        <div className="rounded-lg bg-rose-50 border border-rose-200 px-3 py-1.5 text-xs text-rose-700">
                            {commitError}
                        </div>
                    )}
                </div>

                {/* Filter Toolbar */}
                <div className="px-5 py-3 border-b border-slate-200 flex flex-wrap gap-2 items-center text-xs">
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => {
                            setSearch(e.target.value);
                            setVisibleLimit(PAGE_SLICE);
                        }}
                        placeholder="Cari nama atau nomor di pratinjau..."
                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs w-56"
                    />

                    <select
                        value={statusFilter}
                        onChange={(e) => {
                            setStatusFilter(e.target.value);
                            setVisibleLimit(PAGE_SLICE);
                        }}
                        className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                    >
                        <option value="all">Semua Status ({preview.items.length})</option>
                        <option value="new">Hanya Kontak Baru ({preview.counts.new})</option>
                        <option value="existing">Sudah Ada di Sistem</option>
                        <option value="opted_out">Opt-Out Terkunci ({preview.counts.existing_opted_out})</option>
                    </select>

                    <select
                        value={sourceFilter}
                        onChange={(e) => {
                            setSourceFilter(e.target.value);
                            setVisibleLimit(PAGE_SLICE);
                        }}
                        className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                    >
                        <option value="all">Semua Sumber</option>
                        <option value="wa-kontak">Kontak HP (wa-kontak)</option>
                        <option value="wa-chat">Riwayat Chat (wa-chat)</option>
                    </select>

                    <div className="ml-auto flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            disabled={submitting || selectableFilteredKeys.length === 0}
                            onClick={selectAllFiltered}
                            className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 font-semibold hover:bg-slate-50 disabled:opacity-40 inline-flex items-center gap-1.5"
                        >
                            <i className="fa-regular fa-square-check text-indigo-600" aria-hidden="true" />
                            <span>{isFilteredView ? 'Pilih Semua Tampil' : 'Centang Semua'}</span>
                        </button>
                        {isFilteredView && (
                            <button
                                type="button"
                                disabled={submitting || selectedKeys.size === 0}
                                onClick={clearAllFiltered}
                                className="px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                            >
                                Hapus Pilihan Tampil
                            </button>
                        )}
                        <button
                            type="button"
                            disabled={submitting || selectedKeys.size === 0}
                            onClick={uncheckAll}
                            className="px-2.5 py-1.5 rounded-lg border border-rose-200 bg-rose-50 text-rose-700 font-semibold hover:bg-rose-100 disabled:opacity-40 inline-flex items-center gap-1.5"
                        >
                            <i className="fa-regular fa-square" aria-hidden="true" />
                            <span>Uncheck All ({selectedKeys.size})</span>
                        </button>
                    </div>
                </div>

                {/* Scrollable Candidate Table */}
                <div className="flex-1 overflow-y-auto">
                    {filteredItems.length === 0 ? (
                        <div className="p-8 text-center text-xs text-slate-400">
                            {preview.items.length === 0
                                ? 'Tidak ada kontak personal yang ditemukan dari WhatsApp pada sumber ini.'
                                : 'Tidak ada kontak yang cocok dengan filter pencarian.'}
                        </div>
                    ) : (
                        <>
                            <table className="w-full text-left text-xs">
                                <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase sticky top-0">
                                    <tr>
                                        <th className="px-4 py-2.5 w-14">
                                            <label className="inline-flex items-center gap-1.5 cursor-pointer">
                                                <input
                                                    type="checkbox"
                                                    disabled={submitting || selectableFilteredKeys.length === 0}
                                                    checked={allFilteredSelected}
                                                    onChange={toggleMasterFiltered}
                                                    title={allFilteredSelected ? 'Batal centang semua tampil' : 'Centang semua tampil'}
                                                    className="rounded border-slate-300 text-indigo-600 disabled:opacity-40"
                                                />
                                                <span>Pilih</span>
                                            </label>
                                        </th>
                                        <th className="px-4 py-2.5">Nama &amp; Nomor</th>
                                        <th className="px-4 py-2.5">Sumber</th>
                                        <th className="px-4 py-2.5">Status di Sistem</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {visibleItems.map((item) => {
                                        const checked = selectedKeys.has(item.key);
                                        const badge = MATCH_BADGES[item.match_status];
                                        const isOptedOut = item.match_status === 'existing_opted_out';

                                        return (
                                            <tr
                                                key={item.key}
                                                onClick={() => toggleOne(item.key)}
                                                className={`cursor-pointer ${
                                                    checked ? 'bg-emerald-50/40' : 'hover:bg-slate-50'
                                                }`}
                                            >
                                                <td className="px-4 py-2.5" onClick={(e) => e.stopPropagation()}>
                                                    <input
                                                        type="checkbox"
                                                        disabled={submitting}
                                                        checked={checked}
                                                        onChange={() => toggleOne(item.key)}
                                                        className="rounded border-slate-300 text-emerald-600 disabled:opacity-50"
                                                    />
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <div className="font-medium text-slate-900">
                                                        {item.display_name || item.phone_e164}
                                                    </div>
                                                    <div className="font-mono text-[11px] text-slate-500">
                                                        {item.phone_e164}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <div className="flex flex-wrap gap-1">
                                                        {item.source_tags.map((tag) => (
                                                            <span
                                                                key={tag}
                                                                className="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px]"
                                                            >
                                                                {SOURCE_LABELS[tag] ?? tag}
                                                            </span>
                                                        ))}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}>
                                                        {badge.label}
                                                    </span>
                                                    {isOptedOut && (
                                                        <div className="text-[10px] text-rose-600 mt-0.5">
                                                            Izin promosi tidak akan diaktifkan ulang
                                                        </div>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>

                            {filteredItems.length > visibleLimit && (
                                <div className="p-3 text-center border-t border-slate-100">
                                    <button
                                        type="button"
                                        onClick={() => setVisibleLimit((n) => n + PAGE_SLICE)}
                                        className="px-3 py-1.5 rounded-lg border border-slate-300 text-xs text-slate-700 hover:bg-slate-50"
                                    >
                                        Tampilkan lebih banyak ({visibleItems.length} dari {filteredItems.length})
                                    </button>
                                </div>
                            )}
                        </>
                    )}
                </div>

                {/* Footer Options & Commit */}
                <div className="px-5 py-4 border-t border-slate-200 bg-slate-50 space-y-3">
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
                        <div className="md:col-span-6">
                            <label className="block text-[11px] font-medium text-slate-600 mb-1">
                                Tag Tambahan Opsional (pisahkan koma atau |)
                            </label>
                            <input
                                type="text"
                                disabled={submitting}
                                value={extraTags}
                                onChange={(e) => setExtraTags(e.target.value)}
                                placeholder="mis. promo-desember, pelanggan-lama"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs disabled:opacity-50"
                            />
                        </div>
                        <div className="md:col-span-6 pt-3 md:pt-4">
                            <label className="inline-flex items-center gap-2 text-xs text-slate-700">
                                <input
                                    type="checkbox"
                                    disabled={submitting}
                                    checked={markOptedIn}
                                    onChange={(e) => setMarkOptedIn(e.target.checked)}
                                    className="rounded border-slate-300 text-emerald-600 disabled:opacity-50"
                                />
                                Tandai kontak terpilih sebagai <strong>Opt-In</strong> (siap terima broadcast)
                            </label>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <div className="text-xs text-slate-600">
                            Terpilih: <strong className="text-slate-900">{selectedKeys.size}</strong> dari{' '}
                            <strong>{preview.items.length}</strong> kontak
                        </div>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                disabled={submitting}
                                onClick={onClose}
                                className="px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-xs text-slate-700 hover:bg-slate-50"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={selectedKeys.size === 0 || submitting}
                                className="royale-btn-primary text-xs"
                            >
                                <i
                                    className={submitting ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-check'}
                                    aria-hidden="true"
                                />
                                <span>
                                    {submitting
                                        ? 'Menyimpan...'
                                        : `Simpan ${selectedKeys.size} Kontak Terpilih`}
                                </span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    );
}
