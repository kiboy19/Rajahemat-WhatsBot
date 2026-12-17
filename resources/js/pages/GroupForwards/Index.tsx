import { useMemo, useState, type FormEvent } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    connection_status: string;
    can_send: boolean;
}

interface ForwardJobRow {
    id: number;
    name: string;
    account_label: string;
    status: string;
    schedule_mode: 'now' | 'multi_once' | 'recurring';
    source_type: 'inbox' | 'waha_chat' | 'promo_studio';
    source_preview: string | null;
    source_has_media: boolean;
    target_groups_count: number;
    total_runs: number;
    completed_runs: number;
    next_run_at: string | null;
    next_run_status: string | null;
    pacing_status_note: string | null;
    created_at: string | null;
}

interface GroupRow {
    id: number;
    whatsapp_account_id: number;
    account_label: string;
    group_jid: string;
    subject: string;
    is_announce: boolean;
    tags: string[];
    last_synced_at: string | null;
}

interface Props {
    accounts: AccountOption[];
    jobs: ForwardJobRow[];
    groups: GroupRow[];
    selectedAccountId: number | null;
}

const MODE_LABELS: Record<string, string> = {
    now: 'Kirim Sekarang',
    multi_once: 'Multi Tanggal & Jam',
    recurring: 'Jadwal Berulang',
};

const JOB_STATUS_BADGE: Record<string, { label: string; cls: string }> = {
    active: { label: 'Aktif', cls: 'bg-emerald-100 text-emerald-800' },
    paused: { label: 'Dijeda', cls: 'bg-amber-100 text-amber-800' },
    completed: { label: 'Selesai', cls: 'bg-slate-200 text-slate-700' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-rose-100 text-rose-800' },
};

export default function GroupForwardsIndex({ accounts, jobs, groups, selectedAccountId }: Props) {
    const firstReady = accounts.find((a) => a.can_send) ?? accounts[0];
    const [syncAccountId, setSyncAccountId] = useState<number | string>(selectedAccountId ?? firstReady?.id ?? '');
    const [syncing, setSyncing] = useState(false);
    const [groupSearch, setGroupSearch] = useState('');
    const [editingGroup, setEditingGroup] = useState<GroupRow | null>(null);
    const [tagsInput, setTagsInput] = useState('');
    const [savingTags, setSavingTags] = useState(false);
    const [tagError, setTagError] = useState<string | null>(null);

    const selectedSyncAcc = accounts.find((a) => a.id === Number(syncAccountId));

    const filteredGroups = useMemo(() => {
        const needle = groupSearch.trim().toLowerCase();
        if (!needle) return groups;
        return groups.filter(
            (g) =>
                g.subject.toLowerCase().includes(needle) ||
                g.tags.some((t) => t.toLowerCase().includes(needle)),
        );
    }, [groups, groupSearch]);

    const handleSyncGroups = (e: FormEvent) => {
        e.preventDefault();
        if (!syncAccountId || syncing) return;
        router.post(
            '/group-forwards/sync-groups',
            { whatsapp_account_id: Number(syncAccountId) },
            {
                preserveScroll: true,
                onStart: () => setSyncing(true),
                onFinish: () => setSyncing(false),
            },
        );
    };

    const submitTags = (e: FormEvent) => {
        e.preventDefault();
        if (!editingGroup || savingTags) return;
        setTagError(null);
        router.patch(
            `/group-forwards/groups/${editingGroup.id}/tags`,
            { tags: tagsInput },
            {
                preserveScroll: true,
                onStart: () => setSavingTags(true),
                onFinish: () => setSavingTags(false),
                onSuccess: () => {
                    setEditingGroup(null);
                    setTagError(null);
                },
                onError: (errors) => {
                    const first = Object.values(errors)[0];
                    setTagError(first ?? 'Gagal menyimpan label grup.');
                },
            },
        );
    };

    return (
        <AppLayout title="Forward Pesan ke Grup WhatsApp">
            <Head title="Forward Grup" />

            <div className="flex flex-wrap items-center justify-between gap-3 mb-5">
                <p className="text-xs sm:text-sm text-[#515678]">
                    Teruskan pesan dari Inbox atau Chat/Grup WAHA ke grup yang sudah diikuti dengan Pacing 5 Lapis &amp; multi-jadwal.
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <Link href="/group-forwards/promo-studio" className="royale-btn-emerald">
                        <i className="fa-solid fa-wand-magic-sparkles" aria-hidden="true" />
                        <span>Buat Pesan Promo</span>
                    </Link>
                    <Link href="/group-forwards/join" className="royale-btn-soft">
                        <i className="fa-solid fa-user-group text-indigo-600" aria-hidden="true" />
                        <span>Auto Join Grup</span>
                    </Link>
                    <Link href="/group-forwards/create" className="royale-btn-primary">
                        <i className="fa-solid fa-plus" aria-hidden="true" />
                        <span>Buat Jadwal Forward Grup</span>
                    </Link>
                </div>
            </div>

            {/* Jobs List */}
            <section className="royale-card-lg overflow-x-auto mb-6">
                <div className="px-5 py-3.5 border-b border-[#E2E7F5] flex items-center justify-between">
                    <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                            <i className="fa-solid fa-share-from-square" aria-hidden="true" />
                        </span>
                        Daftar Tugas Forward Grup
                    </h2>
                    <span className="royale-badge bg-indigo-50 text-indigo-700">{jobs.length} tugas</span>
                </div>
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-3">Tugas &amp; Cuplikan Pesan</th>
                            <th className="px-4 py-3">Nomor WA</th>
                            <th className="px-4 py-3">Mode &amp; Jadwal</th>
                            <th className="px-4 py-3">Progres</th>
                            <th className="px-4 py-3">Status</th>
                            <th className="px-4 py-3 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {jobs.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                    Belum ada tugas forward grup. Sinkronkan daftar grup dulu di bawah lalu klik &ldquo;Buat Jadwal Forward Grup&rdquo;.
                                </td>
                            </tr>
                        ) : (
                            jobs.map((job) => {
                                const badge = JOB_STATUS_BADGE[job.status] ?? JOB_STATUS_BADGE.active;
                                return (
                                    <tr key={job.id} className="hover:bg-slate-50/70">
                                        <td className="px-4 py-3 max-w-xs">
                                            <div className="font-semibold text-slate-900 flex items-center gap-1.5 flex-wrap">
                                                <span>{job.name}</span>
                                                {job.source_type === 'promo_studio' && (
                                                    <span className="px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 text-[10px] font-bold">
                                                        Promo Studio
                                                    </span>
                                                )}
                                            </div>
                                            <div className="text-[11px] text-slate-500 truncate">
                                                {job.source_has_media ? '[Media] ' : ''}
                                                {job.source_preview || '(Pesan media tanpa teks)'}
                                            </div>
                                            {job.pacing_status_note && (
                                                <div className="text-[11px] text-sky-700 mt-0.5">{job.pacing_status_note}</div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-slate-700">{job.account_label}</td>
                                        <td className="px-4 py-3">
                                            <div className="font-medium text-slate-800">{MODE_LABELS[job.schedule_mode] ?? job.schedule_mode}</div>
                                            <div className="text-[11px] text-slate-500">
                                                {job.target_groups_count} grup · Berikutnya: {formatWibTime(job.next_run_at)}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-slate-700">
                                            <strong>{job.completed_runs}</strong> / {job.total_runs} jadwal
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}>
                                                {badge.label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={`/group-forwards/${job.id}`}
                                                className="text-emerald-700 font-semibold hover:underline"
                                            >
                                                Detail &amp; Jadwal &rarr;
                                            </Link>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </section>

            {/* Synced Groups Directory & Presets */}
            <section className="royale-card-lg p-5 space-y-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-amber-50 text-amber-600 text-xs">
                                <i className="fa-solid fa-users-rectangle" aria-hidden="true" />
                            </span>
                            Daftar Grup WhatsApp &amp; Label Preset
                        </h2>
                        <p className="text-xs text-[#515678] mt-0.5">
                            Tarik daftar grup yang diikuti akun WA Anda lalu beri label (mis. <code className="font-mono">promo-utama</code>,{' '}
                            <code className="font-mono">reseller</code>) supaya mudah dipilih saat menjadwalkan.
                        </p>
                    </div>

                    <form onSubmit={handleSyncGroups} className="flex flex-wrap items-center gap-2 text-xs">
                        <select
                            value={syncAccountId}
                            onChange={(e) => setSyncAccountId(Number(e.target.value))}
                            className="rounded-lg border border-slate-300 px-3 py-1.5"
                        >
                            {accounts.map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.label} {!a.can_send ? '(Belum aktif)' : ''}
                                </option>
                            ))}
                        </select>
                        <button
                            type="submit"
                            disabled={syncing || !selectedSyncAcc?.can_send}
                            className="px-3.5 py-1.5 rounded-lg bg-slate-900 text-white font-semibold hover:bg-slate-800 disabled:opacity-50"
                        >
                            {syncing ? 'Menyinkronkan...' : 'Sinkronkan Grup WAHA'}
                        </button>
                    </form>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <input
                        type="text"
                        value={groupSearch}
                        onChange={(e) => setGroupSearch(e.target.value)}
                        placeholder="Cari nama grup atau label preset..."
                        className="rounded-lg border border-slate-300 px-3 py-1.5 w-64"
                    />
                    <span className="text-slate-500">Total grup tersinkron: {filteredGroups.length}</span>
                </div>

                <div className="overflow-x-auto border border-slate-200 rounded-lg">
                    <table className="w-full text-left text-xs">
                        <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                            <tr>
                                <th className="px-4 py-2.5">Nama Grup</th>
                                <th className="px-4 py-2.5">Nomor WA</th>
                                <th className="px-4 py-2.5">Status Kirim</th>
                                <th className="px-4 py-2.5">Label Preset</th>
                                <th className="px-4 py-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {filteredGroups.length === 0 ? (
                                <tr>
                                    <td colSpan={5} className="px-4 py-6 text-center text-slate-400">
                                        Belum ada grup tersinkron. Klik &ldquo;Sinkronkan Grup WAHA&rdquo; di atas.
                                    </td>
                                </tr>
                            ) : (
                                filteredGroups.map((g) => (
                                    <tr key={g.id} className="hover:bg-slate-50/70">
                                        <td className="px-4 py-2.5">
                                            <div className="font-medium text-slate-900">{g.subject}</div>
                                            <div className="font-mono text-[10px] text-slate-400">{g.group_jid}</div>
                                        </td>
                                        <td className="px-4 py-2.5 text-slate-600">{g.account_label}</td>
                                        <td className="px-4 py-2.5">
                                            {g.is_announce ? (
                                                <span className="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[11px] font-medium">
                                                    Hanya Admin (Read-Only)
                                                </span>
                                            ) : (
                                                <span className="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[11px] font-medium">
                                                    Bisa Dikirimi
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <div className="flex flex-wrap gap-1">
                                                {g.tags.length === 0 ? (
                                                    <span className="text-slate-400">-</span>
                                                ) : (
                                                    g.tags.map((t) => (
                                                        <span key={t} className="px-2 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px]">
                                                            #{t}
                                                        </span>
                                                    ))
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-4 py-2.5 text-right">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setEditingGroup(g);
                                                    setTagsInput(g.tags.join(', '));
                                                }}
                                                className="text-sky-700 hover:underline"
                                            >
                                                Edit Label
                                            </button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>

            {/* Edit Group Tags Modal */}
            {editingGroup && (
                <div className="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4">
                    <form onSubmit={submitTags} className="bg-white rounded-xl max-w-md w-full p-5 space-y-3 shadow-xl">
                        <h3 className="text-sm font-semibold text-slate-900">Edit Label Preset — {editingGroup.subject}</h3>
                        {tagError && (
                            <p className="text-xs text-rose-600 bg-rose-50 border border-rose-200 rounded-lg px-3 py-1.5">
                                {tagError}
                            </p>
                        )}
                        <input
                            type="text"
                            value={tagsInput}
                            onChange={(e) => setTagsInput(e.target.value)}
                            placeholder="promo-utama, reseller, jual-beli"
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                disabled={savingTags}
                                onClick={() => {
                                    setEditingGroup(null);
                                    setTagError(null);
                                }}
                                className="px-3 py-1.5 rounded-lg border border-slate-300 text-xs disabled:opacity-50"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={savingTags}
                                className="px-4 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-semibold disabled:opacity-50"
                            >
                                {savingTags ? 'Menyimpan...' : 'Simpan Label'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AppLayout>
    );
}
