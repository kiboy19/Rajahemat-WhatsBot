import { useMemo, useState, type FormEvent } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime, type SharedProps } from '../../types';

interface ShiftRow {
    id?: number;
    day_of_week: number;
    start_time: string;
    end_time: string;
    is_active: boolean;
}

interface HolidayRow {
    id: number;
    holiday_date: string;
    name: string;
    custom_message: string;
    reopen_date: string | null;
    reopen_note: string | null;
    is_active: boolean;
}

interface MenuNodeRow {
    id: number;
    parent_id: number | null;
    option_key: string | null;
    title: string;
    body_template: string | null;
    action_type: string;
    target_catalog_item_id: number | null;
    target_category: string | null;
    sort_order: number;
    is_root: boolean;
    is_active: boolean;
}

interface KeywordRow {
    id: number;
    normalized_keyword: string;
    match_type: 'exact' | 'contains';
    priority: number;
    action_type: string;
    response_text: string | null;
    target_menu_node_id: number | null;
    target_catalog_item_id: number | null;
    target_category: string | null;
    is_active: boolean;
}

interface CatalogOption {
    id: number;
    category: string;
    name: string;
}

interface BotConfigProps {
    account: {
        id: number;
        label: string;
        waha_session_name: string;
        timezone: string;
        closed_message_template: string;
        fallback_message_template: string;
        admin_handoff_message: string;
        stale_message_minutes: number;
        fallback_repeat_limit: number;
    };
    activeSnapshot: {
        version: number;
        published_at: string | null;
    } | null;
    hasUnpublishedChanges: boolean;
    shifts: ShiftRow[];
    holidays: HolidayRow[];
    menus: MenuNodeRow[];
    keywords: KeywordRow[];
    catalogItems: CatalogOption[];
    categories: string[];
}

const DAY_NAMES = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

export default function BotConfigEdit(props: BotConfigProps) {
    return <BotConfigEditForm key={props.account.id} {...props} />;
}

function BotConfigEditForm({
    account,
    activeSnapshot,
    hasUnpublishedChanges,
    shifts,
    holidays,
    menus,
    keywords,
    catalogItems,
    categories,
}: BotConfigProps) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const [tab, setTab] = useState<'schedule' | 'holidays' | 'menus' | 'keywords'>('schedule');
    const [editingMenuId, setEditingMenuId] = useState<number | null>(null);
    const [previewNodeId, setPreviewNodeId] = useState<number | null>(() => {
        const root = menus.find((m) => m.is_root);
        return root?.id ?? menus[0]?.id ?? null;
    });

    const [draftShifts, setDraftShifts] = useState<ShiftRow[]>(
        shifts.length > 0
            ? shifts.map((s) => ({ ...s }))
            : [{ day_of_week: 1, start_time: '09:00', end_time: '17:00', is_active: true }],
    );

    const scheduleForm = useForm({
        closed_message_template: account.closed_message_template,
        fallback_message_template: account.fallback_message_template,
        admin_handoff_message: account.admin_handoff_message,
        stale_message_minutes: account.stale_message_minutes,
        fallback_repeat_limit: account.fallback_repeat_limit,
    });

    const holidayForm = useForm({
        holiday_date: '',
        name: '',
        custom_message: '',
        reopen_date: '',
        reopen_note: '',
    });

    const menuForm = useForm({
        parent_id: '' as string | number,
        option_key: '',
        title: '',
        body_template: '',
        action_type: 'submenu',
        target_catalog_item_id: '' as string | number,
        target_category: '',
        sort_order: 0,
        is_root: false,
    });

    const keywordForm = useForm({
        keyword: '',
        match_type: 'exact' as 'exact' | 'contains',
        priority: 100,
        action_type: 'static_reply',
        response_text: '',
        target_menu_node_id: '' as string | number,
        target_catalog_item_id: '' as string | number,
        target_category: '',
    });

    const publishErrors = useMemo(() => {
        const raw = pageErrors.publish as unknown;
        if (Array.isArray(raw)) {
            return raw.map(String);
        }
        if (typeof raw === 'string' && raw !== '') {
            return [raw];
        }
        return [];
    }, [pageErrors.publish]);

    const formValidationErrors = useMemo(() => {
        return Object.entries(pageErrors)
            .filter(([key, val]) => key !== 'publish' && Boolean(val))
            .flatMap(([, val]) => (Array.isArray(val) ? val.map(String) : [String(val)]));
    }, [pageErrors]);

    const saveSchedule = (e: FormEvent) => {
        e.preventDefault();
        router.put(`/accounts/${account.id}/bot-config/schedule`, {
            ...scheduleForm.data,
            shifts: draftShifts.map((s) => ({
                day_of_week: Number(s.day_of_week),
                start_time: s.start_time.slice(0, 5),
                end_time: s.end_time.slice(0, 5),
                is_active: s.is_active,
            })),
        });
    };

    const startEditMenu = (node: MenuNodeRow) => {
        setEditingMenuId(node.id);
        menuForm.setData({
            parent_id: node.parent_id ?? '',
            option_key: node.option_key ?? '',
            title: node.title,
            body_template: node.body_template ?? '',
            action_type: node.action_type,
            target_catalog_item_id: node.target_catalog_item_id ?? '',
            target_category: node.target_category ?? '',
            sort_order: node.sort_order,
            is_root: node.is_root,
        });
    };

    const cancelEditMenu = () => {
        setEditingMenuId(null);
        menuForm.reset();
    };

    const submitMenu = (e: FormEvent) => {
        e.preventDefault();
        if (editingMenuId !== null) {
            menuForm.patch(`/accounts/${account.id}/bot-config/menus/${editingMenuId}`, {
                onSuccess: () => {
                    setEditingMenuId(null);
                    menuForm.reset();
                },
            });
            return;
        }
        menuForm.post(`/accounts/${account.id}/bot-config/menus`, {
            onSuccess: () => menuForm.reset(),
        });
    };

    const normalizedInitialShifts = useMemo(
        () =>
            (shifts.length > 0
                ? shifts
                : [{ day_of_week: 1, start_time: '09:00', end_time: '17:00', is_active: true }]
            ).map((s) => ({
                day_of_week: Number(s.day_of_week),
                start_time: s.start_time.slice(0, 5),
                end_time: s.end_time.slice(0, 5),
                is_active: Boolean(s.is_active),
            })),
        [shifts],
    );

    const hasUnsavedScheduleEdits = useMemo(() => {
        const currentShifts = draftShifts.map((s) => ({
            day_of_week: Number(s.day_of_week),
            start_time: s.start_time.slice(0, 5),
            end_time: s.end_time.slice(0, 5),
            is_active: Boolean(s.is_active),
        }));

        if (JSON.stringify(currentShifts) !== JSON.stringify(normalizedInitialShifts)) {
            return true;
        }

        return (
            scheduleForm.data.closed_message_template !== account.closed_message_template ||
            scheduleForm.data.fallback_message_template !== account.fallback_message_template ||
            scheduleForm.data.admin_handoff_message !== account.admin_handoff_message ||
            Number(scheduleForm.data.stale_message_minutes) !== Number(account.stale_message_minutes) ||
            Number(scheduleForm.data.fallback_repeat_limit) !== Number(account.fallback_repeat_limit)
        );
    }, [account, draftShifts, normalizedInitialShifts, scheduleForm.data]);

    const handlePublish = () => {
        if (
            hasUnsavedScheduleEdits &&
            !window.confirm(
                'Anda memiliki perubahan belum disimpan pada tab Jam Operasional & Template. Lanjutkan menerbitkan draf tersimpan terakhir?',
            )
        ) {
            return;
        }
        router.post(`/accounts/${account.id}/bot-config/publish`);
    };

    const previewText = useMemo(() => {
        const node = menus.find((m) => m.id === previewNodeId) ?? menus.find((m) => m.is_root);
        if (!node) {
            return 'Belum ada menu utama. Tambahkan node dengan centang "Menu Utama (Root)".';
        }

        if (node.action_type === 'handoff_admin') {
            const handoffMsg =
                scheduleForm.data.admin_handoff_message.trim() ||
                'Baik, percakapan Anda sedang diteruskan ke Admin kami. Mohon tunggu sebentar.';
            return `${handoffMsg}\n\n[Mode percakapan beralih ke Admin — bot berhenti otomatis]`;
        }

        if (node.action_type === 'static_reply') {
            const body = node.body_template?.trim() || '(Isi teks balasan statis belum diisi)';
            return `${body}\n\nKetik MENU untuk awal · ADMIN untuk bantuan`;
        }

        if (node.action_type === 'show_catalog_category') {
            const categoryLabel = node.target_category?.trim() || '(Kategori belum ditentukan)';
            const itemsInCat = catalogItems.filter(
                (i) => i.category.toLowerCase() === categoryLabel.toLowerCase(),
            );
            const lines = [`*Daftar Produk — ${categoryLabel}*`];
            if (node.body_template?.trim()) {
                lines.push(node.body_template.trim());
            }
            lines.push('');
            if (itemsInCat.length > 0) {
                itemsInCat.forEach((item, idx) => lines.push(`${idx + 1}. *${item.name}*\n   (Deskripsi & tautan diambil live dari katalog)`));
            } else {
                lines.push('(Belum ada produk aktif pada kategori ini — data diambil live dari Katalog)');
            }
            lines.push('', 'Ketik 0 untuk kembali · MENU untuk awal · ADMIN untuk bantuan');
            return lines.join('\n');
        }

        if (node.action_type === 'show_catalog_item') {
            const targetItem = catalogItems.find((i) => i.id === node.target_catalog_item_id);
            const lines = [targetItem ? `*${targetItem.name}* (${targetItem.category})` : '*Produk Katalog belum dipilih*'];
            if (node.body_template?.trim()) {
                lines.push(node.body_template.trim());
            }
            lines.push('(Deskripsi lengkap & tautan produk diambil live dari Katalog)');
            lines.push('', 'Ketik 0 untuk kembali · MENU untuk awal · ADMIN untuk bantuan');
            return lines.join('\n');
        }

        const children = menus
            .filter((m) => m.parent_id === node.id && !m.is_root && m.is_active)
            .sort((a, b) => a.sort_order - b.sort_order || a.id - b.id);

        const lines = [`*${node.title}*`];
        if (node.body_template) {
            lines.push(node.body_template);
        }
        if (children.length > 0) {
            lines.push('');
            children.forEach((c) => lines.push(`${c.option_key ?? '?'}. ${c.title}`));
        }
        lines.push('');
        if (node.parent_id) {
            lines.push('0. Kembali ke menu sebelumnya');
        }
        lines.push('Ketik MENU untuk awal · ADMIN untuk bantuan');
        return lines.join('\n');
    }, [catalogItems, menus, previewNodeId, scheduleForm.data.admin_handoff_message]);

    return (
        <AppLayout title={`Konfigurasi Bot — ${account.label}`}>
            <Head title={`Konfigurasi Bot — ${account.label}`} />

            <div className="royale-card-lg p-4 mb-5 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2.5 text-sm">
                    <Link href="/accounts" className="royale-btn-soft py-1.5 px-3 text-xs">
                        <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                        Daftar Nomor
                    </Link>
                    {activeSnapshot ? (
                        <span className="royale-badge bg-emerald-50 text-emerald-700 border border-emerald-200 px-3 py-1">
                            <i className="fa-solid fa-circle-check" aria-hidden="true" />
                            Aktif Live: Versi #{activeSnapshot.version} ({formatWibTime(activeSnapshot.published_at)} WIB)
                        </span>
                    ) : (
                        <span className="royale-badge bg-slate-100 text-slate-700 px-3 py-1">
                            <i className="fa-regular fa-clock" aria-hidden="true" />
                            Belum Pernah Diterbitkan
                        </span>
                    )}
                    {hasUnpublishedChanges && (
                        <span className="royale-badge bg-amber-50 text-amber-800 border border-amber-200 px-3 py-1">
                            <i className="fa-solid fa-circle-dot" aria-hidden="true" />
                            Ada Draf Belum Diterbitkan
                        </span>
                    )}
                    {hasUnsavedScheduleEdits && (
                        <span className="royale-badge bg-orange-50 text-orange-800 border border-orange-200 px-3 py-1">
                            <i className="fa-solid fa-pen-to-square" aria-hidden="true" />
                            Tab Jadwal Belum Disimpan
                        </span>
                    )}
                </div>

                <div className="flex items-center gap-2">
                    <Link href={`/accounts/${account.id}/catalog`} className="royale-btn-soft py-1.5 px-3 text-xs">
                        <i className="fa-solid fa-store text-amber-600" aria-hidden="true" />
                        Kelola Katalog (Live)
                    </Link>
                    <button type="button" onClick={handlePublish} className="royale-btn-primary py-1.5 px-4 text-xs">
                        <i className="fa-solid fa-rocket" aria-hidden="true" />
                        Validasi &amp; Terbitkan
                    </button>
                </div>
            </div>

            {publishErrors.length > 0 && (
                <div className="mb-5 rounded-xl bg-rose-50 border border-rose-200 p-4">
                    <h3 className="text-xs font-semibold text-rose-800 uppercase mb-1.5">
                        Publikasi Ditolak — Perbaiki Konflik Berikut:
                    </h3>
                    <ul className="list-disc list-inside text-xs text-rose-700 space-y-1">
                        {publishErrors.map((err, idx) => (
                            <li key={idx}>{err}</li>
                        ))}
                    </ul>
                </div>
            )}

            {formValidationErrors.length > 0 && (
                <div className="mb-5 rounded-xl bg-rose-50 border border-rose-200 p-4">
                    <h3 className="text-xs font-semibold text-rose-800 uppercase mb-1">Validasi Form Gagal:</h3>
                    <ul className="list-disc list-inside text-xs text-rose-700 space-y-0.5">
                        {formValidationErrors.map((err, idx) => (
                            <li key={idx}>{err}</li>
                        ))}
                    </ul>
                </div>
            )}

            <div className="inline-flex flex-wrap gap-1 bg-white border border-[#E2E7F5] rounded-2xl p-1.5 mb-5 shadow-xs">
                {[
                    ['schedule', 'Jam Operasional & Template', 'fa-regular fa-clock'],
                    ['holidays', `Hari Libur (${holidays.length})`, 'fa-regular fa-calendar-xmark'],
                    ['menus', `Menu Bertingkat (${menus.length})`, 'fa-solid fa-sitemap'],
                    ['keywords', `Keyword (${keywords.length})`, 'fa-solid fa-key'],
                ].map(([key, label, icon]) => (
                    <button
                        key={key}
                        type="button"
                        onClick={() => setTab(key as typeof tab)}
                        className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-semibold transition-all ${
                            tab === key
                                ? 'bg-indigo-700 text-white shadow-[0_4px_10px_rgba(67,56,202,0.22)]'
                                : 'text-[#515678] hover:text-[#14162E] hover:bg-[#F3F5FB]'
                        }`}
                    >
                        <i className={icon} aria-hidden="true" />
                        <span>{label}</span>
                    </button>
                ))}
            </div>

            {tab === 'schedule' && (
                <form onSubmit={saveSchedule} className="space-y-5">
                    <section className="royale-card-lg p-5">
                        <div className="flex items-center justify-between mb-3">
                            <h2 className="text-sm font-semibold text-slate-900">Shift Jam Kerja Mingguan (WIB)</h2>
                            <button
                                type="button"
                                onClick={() =>
                                    setDraftShifts([
                                        ...draftShifts,
                                        { day_of_week: 1, start_time: '09:00', end_time: '17:00', is_active: true },
                                    ])
                                }
                                className="px-3 py-1 rounded-lg border border-slate-300 text-xs font-medium hover:bg-slate-50"
                            >
                                + Tambah Shift
                            </button>
                        </div>

                        <div className="space-y-2">
                            {draftShifts.map((shift, idx) => (
                                <div key={idx} className="grid grid-cols-12 gap-2 items-center">
                                    <select
                                        value={shift.day_of_week}
                                        onChange={(e) => {
                                            const copy = [...draftShifts];
                                            copy[idx] = { ...shift, day_of_week: Number(e.target.value) };
                                            setDraftShifts(copy);
                                        }}
                                        className="col-span-3 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                    >
                                        {DAY_NAMES.map((name, d) => (
                                            <option key={d} value={d}>
                                                {name}
                                            </option>
                                        ))}
                                    </select>
                                    <input
                                        type="text"
                                        value={shift.start_time.slice(0, 5)}
                                        onChange={(e) => {
                                            const copy = [...draftShifts];
                                            copy[idx] = { ...shift, start_time: e.target.value };
                                            setDraftShifts(copy);
                                        }}
                                        placeholder="09:00"
                                        className="col-span-3 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-mono"
                                    />
                                    <input
                                        type="text"
                                        value={shift.end_time.slice(0, 5)}
                                        onChange={(e) => {
                                            const copy = [...draftShifts];
                                            copy[idx] = { ...shift, end_time: e.target.value };
                                            setDraftShifts(copy);
                                        }}
                                        placeholder="17:00 atau 24:00"
                                        className="col-span-3 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-mono"
                                    />
                                    <label className="col-span-2 inline-flex items-center gap-1.5 text-xs text-slate-700">
                                        <input
                                            type="checkbox"
                                            checked={shift.is_active}
                                            onChange={(e) => {
                                                const copy = [...draftShifts];
                                                copy[idx] = { ...shift, is_active: e.target.checked };
                                                setDraftShifts(copy);
                                            }}
                                            className="rounded border-slate-300 text-emerald-600"
                                        />
                                        Aktif
                                    </label>
                                    <button
                                        type="button"
                                        onClick={() => setDraftShifts(draftShifts.filter((_, i) => i !== idx))}
                                        className="col-span-1 text-xs text-rose-600 hover:underline text-right"
                                    >
                                        Hapus
                                    </button>
                                </div>
                            ))}
                        </div>
                    </section>

                    <section className="royale-card-lg p-5 space-y-3">
                        <h2 className="text-sm font-semibold text-slate-900">Template Pesan & Batas Operasional</h2>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">
                                    Batas Pesan Basi / Stale (Menit)
                                </label>
                                <input
                                    type="number"
                                    min={1}
                                    max={1440}
                                    value={scheduleForm.data.stale_message_minutes}
                                    onChange={(e) => scheduleForm.setData('stale_message_minutes', Number(e.target.value))}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">
                                    Batas Pengulangan Fallback (per 30 Menit)
                                </label>
                                <input
                                    type="number"
                                    min={1}
                                    max={10}
                                    value={scheduleForm.data.fallback_repeat_limit}
                                    onChange={(e) => scheduleForm.setData('fallback_repeat_limit', Number(e.target.value))}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Pesan Di Luar Jam Kerja</label>
                            <textarea
                                rows={2}
                                value={scheduleForm.data.closed_message_template}
                                onChange={(e) => scheduleForm.setData('closed_message_template', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Pesan Fallback</label>
                            <textarea
                                rows={2}
                                value={scheduleForm.data.fallback_message_template}
                                onChange={(e) => scheduleForm.setData('fallback_message_template', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Pesan Pengalihan ke Admin</label>
                            <textarea
                                rows={2}
                                value={scheduleForm.data.admin_handoff_message}
                                onChange={(e) => scheduleForm.setData('admin_handoff_message', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <button
                            type="submit"
                            className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                        >
                            Simpan Draf Jadwal & Template
                        </button>
                    </section>
                </form>
            )}

            {tab === 'holidays' && (
                <div className="space-y-5">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            holidayForm.post(`/accounts/${account.id}/bot-config/holidays`, {
                                onSuccess: () => holidayForm.reset(),
                            });
                        }}
                        className="royale-card-lg p-5 grid grid-cols-1 md:grid-cols-2 gap-3"
                    >
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Tanggal Libur</label>
                            <input
                                type="date"
                                required
                                value={holidayForm.data.holiday_date}
                                onChange={(e) => holidayForm.setData('holiday_date', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                            {holidayForm.errors.holiday_date && (
                                <p className="text-xs text-rose-600 mt-1">{holidayForm.errors.holiday_date}</p>
                            )}
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Nama Hari Libur</label>
                            <input
                                type="text"
                                required
                                value={holidayForm.data.name}
                                onChange={(e) => holidayForm.setData('name', e.target.value)}
                                placeholder="Contoh: Hari Raya Idul Fitri"
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="block text-xs font-medium text-slate-600 mb-1">Pesan Khusus Libur</label>
                            <textarea
                                rows={2}
                                required
                                value={holidayForm.data.custom_message}
                                onChange={(e) => holidayForm.setData('custom_message', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Tanggal Buka Kembali (Opsional)</label>
                            <input
                                type="date"
                                value={holidayForm.data.reopen_date}
                                onChange={(e) => holidayForm.setData('reopen_date', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                            {holidayForm.errors.reopen_date && (
                                <p className="text-xs text-rose-600 mt-1">{holidayForm.errors.reopen_date}</p>
                            )}
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Catatan Buka Kembali (Opsional)</label>
                            <input
                                type="text"
                                value={holidayForm.data.reopen_note}
                                onChange={(e) => holidayForm.setData('reopen_note', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <button
                                type="submit"
                                className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                            >
                                Tambah Hari Libur
                            </button>
                        </div>
                    </form>

                    <div className="royale-card-lg divide-y divide-slate-100">
                        {holidays.map((h) => (
                            <div key={h.id} className="p-4 flex items-start justify-between gap-4">
                                <div>
                                    <div className="text-sm font-semibold text-slate-900">
                                        {h.holiday_date} — {h.name}
                                    </div>
                                    <p className="text-xs text-slate-600 mt-1">{h.custom_message}</p>
                                    {h.reopen_date && (
                                        <p className="text-xs text-slate-400 mt-0.5">Buka kembali: {h.reopen_date}</p>
                                    )}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => router.delete(`/accounts/${account.id}/bot-config/holidays/${h.id}`)}
                                    className="text-xs text-rose-600 hover:underline"
                                >
                                    Hapus
                                </button>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {tab === 'menus' && (
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">
                    <div className="lg:col-span-7 space-y-5">
                        <form onSubmit={submitMenu} className="royale-card-lg p-5 space-y-3">
                            <div className="flex items-center justify-between">
                                <h2 className="text-sm font-semibold text-slate-900">
                                    {editingMenuId !== null ? `Edit Node Menu #${editingMenuId}` : 'Tambah Node Menu'}
                                </h2>
                                {editingMenuId !== null && (
                                    <button
                                        type="button"
                                        onClick={cancelEditMenu}
                                        className="text-xs text-slate-500 hover:text-slate-800 underline"
                                    >
                                        Batal Edit
                                    </button>
                                )}
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-medium text-slate-600 mb-1">Judul Menu</label>
                                    <input
                                        type="text"
                                        required
                                        value={menuForm.data.title}
                                        onChange={(e) => menuForm.setData('title', e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-medium text-slate-600 mb-1">Tipe Aksi</label>
                                    <select
                                        value={menuForm.data.action_type}
                                        onChange={(e) => menuForm.setData('action_type', e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    >
                                        <option value="submenu">Buka Submenu</option>
                                        <option value="show_catalog_category">Tampilkan Kategori Katalog</option>
                                        <option value="show_catalog_item">Tampilkan Detail Produk</option>
                                        <option value="static_reply">Balasan Teks Statis</option>
                                        <option value="handoff_admin">Alihkan ke Admin</option>
                                    </select>
                                </div>
                            </div>

                            {editingMenuId === null && (
                                <label className="inline-flex items-center gap-2 text-xs text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={menuForm.data.is_root}
                                        onChange={(e) => menuForm.setData('is_root', e.target.checked)}
                                        className="rounded border-slate-300 text-emerald-600"
                                    />
                                    Jadikan Menu Utama (Root)
                                </label>
                            )}

                            {!menuForm.data.is_root && (
                                <div className="grid grid-cols-3 gap-3">
                                    <div className="col-span-2">
                                        <label className="block text-xs font-medium text-slate-600 mb-1">Menu Induk</label>
                                        <select
                                            value={menuForm.data.parent_id}
                                            onChange={(e) => menuForm.setData('parent_id', e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                        >
                                            <option value="">-- Pilih Induk --</option>
                                            {menus
                                                .filter((m) => m.action_type === 'submenu' && m.id !== editingMenuId)
                                                .map((m) => (
                                                    <option key={m.id} value={m.id}>
                                                        {m.is_root ? '[ROOT] ' : ''}
                                                        {m.title}
                                                    </option>
                                                ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block text-xs font-medium text-slate-600 mb-1">Angka Pilihan</label>
                                        <input
                                            type="text"
                                            value={menuForm.data.option_key}
                                            onChange={(e) => menuForm.setData('option_key', e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono"
                                        />
                                    </div>
                                </div>
                            )}

                            {menuForm.data.action_type === 'show_catalog_category' && (
                                <div>
                                    <label className="block text-xs font-medium text-slate-600 mb-1">Kategori Katalog</label>
                                    <input
                                        type="text"
                                        list="catalog-category-list"
                                        value={menuForm.data.target_category}
                                        onChange={(e) => menuForm.setData('target_category', e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    />
                                    <datalist id="catalog-category-list">
                                        {categories.map((cat) => (
                                            <option key={cat} value={cat} />
                                        ))}
                                    </datalist>
                                </div>
                            )}

                            {menuForm.data.action_type === 'show_catalog_item' && (
                                <div>
                                    <label className="block text-xs font-medium text-slate-600 mb-1">Produk Katalog</label>
                                    <select
                                        value={menuForm.data.target_catalog_item_id}
                                        onChange={(e) => menuForm.setData('target_catalog_item_id', e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    >
                                        <option value="">-- Pilih Produk --</option>
                                        {catalogItems.map((item) => (
                                            <option key={item.id} value={item.id}>
                                                [{item.category}] {item.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">Isi Pesan / Keterangan</label>
                                <textarea
                                    rows={2}
                                    value={menuForm.data.body_template}
                                    onChange={(e) => menuForm.setData('body_template', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>

                            <button
                                type="submit"
                                className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                            >
                                {editingMenuId !== null ? 'Simpan Perubahan Menu' : 'Tambah Node Menu'}
                            </button>
                        </form>

                        <div className="royale-card-lg divide-y divide-slate-100">
                            {menus.map((m) => (
                                <div key={m.id} className="p-3.5 flex items-center justify-between gap-3">
                                    <button
                                        type="button"
                                        onClick={() => setPreviewNodeId(m.id)}
                                        className="text-left flex-1"
                                    >
                                        <div className="text-sm font-medium text-slate-900">
                                            {m.is_root ? '[ROOT] ' : `${m.option_key ?? '-'}. `}
                                            {m.title}
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            Aksi: {m.action_type}
                                            {m.target_category ? ` · Kategori: ${m.target_category}` : ''}
                                        </div>
                                    </button>
                                    <div className="flex items-center gap-3 shrink-0">
                                        <button
                                            type="button"
                                            onClick={() => startEditMenu(m)}
                                            className="text-xs text-slate-700 hover:underline"
                                        >
                                            Edit
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => router.delete(`/accounts/${account.id}/bot-config/menus/${m.id}`)}
                                            className="text-xs text-rose-600 hover:underline"
                                        >
                                            Hapus
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <aside className="lg:col-span-5">
                        <div className="bg-emerald-950 text-emerald-50 rounded-xl p-5 sticky top-6">
                            <h3 className="text-xs font-semibold uppercase tracking-wide text-emerald-300 mb-3">
                                Live Preview Tampilan WhatsApp
                            </h3>
                            <div className="bg-white text-slate-900 rounded-xl p-4 text-sm whitespace-pre-wrap shadow-sm">
                                {previewText}
                            </div>
                        </div>
                    </aside>
                </div>
            )}

            {tab === 'keywords' && (
                <div className="space-y-5">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            keywordForm.post(`/accounts/${account.id}/bot-config/keywords`, {
                                onSuccess: () => keywordForm.reset(),
                            });
                        }}
                        className="royale-card-lg p-5 grid grid-cols-1 md:grid-cols-4 gap-3"
                    >
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Kata Kunci</label>
                            <input
                                type="text"
                                required
                                value={keywordForm.data.keyword}
                                onChange={(e) => keywordForm.setData('keyword', e.target.value)}
                                placeholder="mis. harga promo"
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Tipe Cocok</label>
                            <select
                                value={keywordForm.data.match_type}
                                onChange={(e) => keywordForm.setData('match_type', e.target.value as 'exact' | 'contains')}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            >
                                <option value="exact">Persis (Default)</option>
                                <option value="contains">Mengandung Kata</option>
                            </select>
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Prioritas</label>
                            <input
                                type="number"
                                min={1}
                                value={keywordForm.data.priority}
                                onChange={(e) => keywordForm.setData('priority', Number(e.target.value))}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-600 mb-1">Tipe Aksi</label>
                            <select
                                value={keywordForm.data.action_type}
                                onChange={(e) => keywordForm.setData('action_type', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            >
                                <option value="static_reply">Balasan Teks Statis</option>
                                <option value="open_menu_node">Buka Node Menu</option>
                                <option value="show_catalog_category">Tampilkan Kategori Katalog</option>
                                <option value="show_catalog_item">Tampilkan Produk Katalog</option>
                                <option value="handoff_admin">Alihkan ke Admin</option>
                            </select>
                        </div>

                        {keywordForm.data.action_type === 'open_menu_node' && (
                            <div className="md:col-span-4">
                                <label className="block text-xs font-medium text-slate-600 mb-1">Target Node Menu</label>
                                <select
                                    value={keywordForm.data.target_menu_node_id}
                                    onChange={(e) => keywordForm.setData('target_menu_node_id', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                >
                                    <option value="">-- Pilih Menu --</option>
                                    {menus.map((m) => (
                                        <option key={m.id} value={m.id}>
                                            {m.is_root ? '[ROOT] ' : ''}
                                            {m.title}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        {keywordForm.data.action_type === 'show_catalog_category' && (
                            <div className="md:col-span-4">
                                <label className="block text-xs font-medium text-slate-600 mb-1">Kategori Katalog</label>
                                <input
                                    type="text"
                                    list="kw-catalog-category-list"
                                    value={keywordForm.data.target_category}
                                    onChange={(e) => keywordForm.setData('target_category', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                                <datalist id="kw-catalog-category-list">
                                    {categories.map((cat) => (
                                        <option key={cat} value={cat} />
                                    ))}
                                </datalist>
                            </div>
                        )}

                        {keywordForm.data.action_type === 'show_catalog_item' && (
                            <div className="md:col-span-4">
                                <label className="block text-xs font-medium text-slate-600 mb-1">Produk Katalog</label>
                                <select
                                    value={keywordForm.data.target_catalog_item_id}
                                    onChange={(e) => keywordForm.setData('target_catalog_item_id', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                >
                                    <option value="">-- Pilih Produk --</option>
                                    {catalogItems.map((item) => (
                                        <option key={item.id} value={item.id}>
                                            [{item.category}] {item.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}

                        {['static_reply', 'handoff_admin'].includes(keywordForm.data.action_type) && (
                            <div className="md:col-span-4">
                                <label className="block text-xs font-medium text-slate-600 mb-1">
                                    Teks Balasan {keywordForm.data.action_type === 'static_reply' ? '(Wajib)' : '(Opsional)'}
                                </label>
                                <textarea
                                    rows={2}
                                    required={keywordForm.data.action_type === 'static_reply'}
                                    value={keywordForm.data.response_text}
                                    onChange={(e) => keywordForm.setData('response_text', e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>
                        )}

                        <div className="md:col-span-4">
                            <button
                                type="submit"
                                className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-medium hover:bg-slate-800"
                            >
                                Tambah Keyword
                            </button>
                        </div>
                    </form>

                    <div className="royale-card-lg divide-y divide-slate-100">
                        {keywords.map((k) => (
                            <div key={k.id} className="p-4 flex items-center justify-between gap-3">
                                <div>
                                    <span className="font-mono text-xs bg-slate-100 px-2 py-0.5 rounded mr-2">
                                        {k.normalized_keyword}
                                    </span>
                                    <span className="text-xs text-slate-500">
                                        ({k.match_type} · prioritas {k.priority} · {k.action_type})
                                    </span>
                                    {k.response_text && <p className="text-xs text-slate-700 mt-1">{k.response_text}</p>}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => router.delete(`/accounts/${account.id}/bot-config/keywords/${k.id}`)}
                                    className="text-xs text-rose-600 hover:underline"
                                >
                                    Hapus
                                </button>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
