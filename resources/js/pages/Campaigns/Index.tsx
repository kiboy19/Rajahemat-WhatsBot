import { Head, Link } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime } from '../../types';

interface CampaignRow {
    id: number;
    name: string;
    account_label: string;
    status: string;
    content_type: 'text' | 'image';
    total_recipients: number;
    scheduled_at: string | null;
    expires_at: string | null;
    confirmed_at: string | null;
    finished_at: string | null;
    paused_reason: string | null;
    created_at: string | null;
}

const STATUS_BADGES: Record<string, { label: string; cls: string; icon: string }> = {
    draft: { label: 'Draf', cls: 'bg-slate-100 text-slate-700', icon: 'fa-regular fa-file-lines' },
    scheduled: { label: 'Terjadwal', cls: 'bg-indigo-50 text-indigo-700', icon: 'fa-regular fa-clock' },
    queued: { label: 'Antre', cls: 'bg-indigo-100 text-indigo-800', icon: 'fa-solid fa-hourglass-start' },
    running: { label: 'Sedang Berjalan', cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200', icon: 'fa-solid fa-play' },
    paused: { label: 'Dijeda', cls: 'bg-amber-50 text-amber-800 border border-amber-200', icon: 'fa-solid fa-pause' },
    completed: { label: 'Selesai', cls: 'bg-emerald-50 text-emerald-700', icon: 'fa-solid fa-circle-check' },
    completed_with_errors: { label: 'Selesai (Ada Error)', cls: 'bg-rose-50 text-rose-700', icon: 'fa-solid fa-triangle-exclamation' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-slate-100 text-slate-600', icon: 'fa-solid fa-ban' },
    expired: { label: 'Kedaluwarsa', cls: 'bg-orange-50 text-orange-800', icon: 'fa-regular fa-calendar-xmark' },
};

export default function CampaignsIndex({ campaigns }: { campaigns: CampaignRow[] }) {
    const runningCount = campaigns.filter((c) => ['running', 'queued'].includes(c.status)).length;
    const pausedCount = campaigns.filter((c) => c.status === 'paused').length;

    return (
        <AppLayout
            title="Kampanye Broadcast"
            subtitle="Maksimal 1 kampanye berjalan per nomor WhatsApp dengan Pacing 5 Lapis & pemeriksaan ulang Opt-Out."
        >
            <Head title="Kampanye Broadcast" />

            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2 text-xs">
                    <span className="royale-badge bg-white border border-[#E2E7F5] text-[#14162E] px-3 py-1">
                        <i className="fa-solid fa-bullhorn text-indigo-600" aria-hidden="true" />
                        Total: {campaigns.length}
                    </span>
                    <span className="royale-badge bg-emerald-50 text-emerald-700 px-3 py-1">
                        <i className="fa-solid fa-play" aria-hidden="true" />
                        Aktif/Antre: {runningCount}
                    </span>
                    {pausedCount > 0 && (
                        <span className="royale-badge bg-amber-50 text-amber-800 px-3 py-1">
                            <i className="fa-solid fa-pause" aria-hidden="true" />
                            Dijeda: {pausedCount}
                        </span>
                    )}
                </div>
                <Link href="/campaigns/create" className="royale-btn-primary">
                    <i className="fa-solid fa-plus" aria-hidden="true" />
                    <span>Buat Kampanye Baru</span>
                </Link>
            </div>

            <div className="royale-card-lg overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="bg-[#FAFBFD] border-b border-[#E2E7F5] text-[#7C82A1] font-bold">
                        <tr>
                            <th className="px-5 py-3.5">Nama Kampanye</th>
                            <th className="px-4 py-3.5">Nomor Pengirim</th>
                            <th className="px-4 py-3.5">Status</th>
                            <th className="px-4 py-3.5">Penerima</th>
                            <th className="px-4 py-3.5">Jadwal / Kedaluwarsa (WIB)</th>
                            <th className="px-5 py-3.5 text-right">Detail</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#F1F4FB]">
                        {campaigns.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="px-4 py-12 text-center text-[#7C82A1]">
                                    <div className="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-500 text-lg mb-2">
                                        <i className="fa-solid fa-bullhorn" aria-hidden="true" />
                                    </div>
                                    <div>Belum ada kampanye broadcast.</div>
                                </td>
                            </tr>
                        ) : (
                            campaigns.map((c) => {
                                const badge = STATUS_BADGES[c.status] ?? STATUS_BADGES.draft;
                                return (
                                    <tr key={c.id} className="hover:bg-[#FAFBFD] transition-colors">
                                        <td className="px-5 py-3.5">
                                            <div className="font-bold text-[#14162E]">{c.name}</div>
                                            <div className="text-[11px] text-[#7C82A1] flex items-center gap-1 mt-0.5">
                                                <i
                                                    className={
                                                        c.content_type === 'image'
                                                            ? 'fa-regular fa-image text-indigo-500'
                                                            : 'fa-regular fa-comment-dots text-indigo-500'
                                                    }
                                                    aria-hidden="true"
                                                />
                                                {c.content_type === 'image' ? 'Gambar + Caption' : 'Teks'}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3.5 text-[#515678] font-medium">
                                            <i className="fa-brands fa-whatsapp text-emerald-600 mr-1.5" aria-hidden="true" />
                                            {c.account_label}
                                        </td>
                                        <td className="px-4 py-3.5">
                                            <span className={`royale-badge ${badge.cls}`}>
                                                <i className={badge.icon} aria-hidden="true" />
                                                {badge.label}
                                            </span>
                                            {c.paused_reason && c.status === 'paused' && (
                                                <div className="text-[10.5px] text-amber-700 mt-1">{c.paused_reason}</div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3.5 font-bold text-[#14162E]">{c.total_recipients}</td>
                                        <td className="px-4 py-3.5 text-[#515678]">
                                            <div>
                                                <i className="fa-regular fa-calendar mr-1 text-indigo-400" aria-hidden="true" />
                                                {c.scheduled_at ? `${formatWibTime(c.scheduled_at)} WIB` : 'Langsung'}
                                            </div>
                                            <div className="text-[11px] text-[#7C82A1] mt-0.5">
                                                Batas: {c.expires_at ? `${formatWibTime(c.expires_at)} WIB` : '-'}
                                            </div>
                                        </td>
                                        <td className="px-5 py-3.5 text-right">
                                            <Link href={`/campaigns/${c.id}`} className="royale-btn-soft py-1.5 px-3 text-xs">
                                                <i className="fa-solid fa-eye text-indigo-600" aria-hidden="true" />
                                                Kelola
                                            </Link>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
