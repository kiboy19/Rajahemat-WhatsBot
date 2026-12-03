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

const STATUS_BADGES: Record<string, { label: string; cls: string }> = {
    draft: { label: 'Draf', cls: 'bg-slate-100 text-slate-700' },
    scheduled: { label: 'Terjadwal', cls: 'bg-sky-100 text-sky-800' },
    queued: { label: 'Antre', cls: 'bg-indigo-100 text-indigo-800' },
    running: { label: 'Sedang Berjalan', cls: 'bg-emerald-100 text-emerald-800' },
    paused: { label: 'Dijeda', cls: 'bg-amber-100 text-amber-800' },
    completed: { label: 'Selesai', cls: 'bg-emerald-50 text-emerald-700 border border-emerald-200' },
    completed_with_errors: { label: 'Selesai (Ada Error)', cls: 'bg-rose-100 text-rose-800' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-slate-200 text-slate-600' },
    expired: { label: 'Kedaluwarsa', cls: 'bg-orange-100 text-orange-800' },
};

export default function CampaignsIndex({ campaigns }: { campaigns: CampaignRow[] }) {
    return (
        <AppLayout title="Kampanye Broadcast">
            <Head title="Kampanye Broadcast" />

            <div className="mb-5 flex items-center justify-between gap-3">
                <p className="text-xs text-slate-500">
                    Maksimal 1 kampanye berjalan per nomor WhatsApp dengan jeda aman otomatis & pemeriksaan ulang Opt-Out sebelum kirim.
                </p>
                <Link
                    href="/campaigns/create"
                    className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 shrink-0"
                >
                    + Buat Kampanye Baru
                </Link>
            </div>

            <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                        <tr>
                            <th className="px-4 py-3">Nama Kampanye</th>
                            <th className="px-4 py-3">Nomor Pengirim</th>
                            <th className="px-4 py-3">Status</th>
                            <th className="px-4 py-3">Penerima</th>
                            <th className="px-4 py-3">Jadwal / Kedaluwarsa (WIB)</th>
                            <th className="px-4 py-3 text-right">Detail</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {campaigns.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                    Belum ada kampanye broadcast.
                                </td>
                            </tr>
                        ) : (
                            campaigns.map((c) => {
                                const badge = STATUS_BADGES[c.status] ?? STATUS_BADGES.draft;
                                return (
                                    <tr key={c.id} className="hover:bg-slate-50/70">
                                        <td className="px-4 py-3">
                                            <div className="font-semibold text-slate-900">{c.name}</div>
                                            <div className="text-[11px] text-slate-500">
                                                {c.content_type === 'image' ? 'Gambar + Caption' : 'Teks'}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-slate-700">{c.account_label}</td>
                                        <td className="px-4 py-3">
                                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}>
                                                {badge.label}
                                            </span>
                                            {c.paused_reason && c.status === 'paused' && (
                                                <div className="text-[10px] text-amber-700 mt-0.5">{c.paused_reason}</div>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 font-medium text-slate-800">{c.total_recipients}</td>
                                        <td className="px-4 py-3 text-slate-600">
                                            <div>Jadwal: {c.scheduled_at ? `${formatWibTime(c.scheduled_at)} WIB` : 'Langsung'}</div>
                                            <div className="text-[11px] text-slate-400">
                                                Batas: {c.expires_at ? `${formatWibTime(c.expires_at)} WIB` : '-'}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={`/campaigns/${c.id}`}
                                                className="px-3 py-1 rounded-lg border border-slate-300 text-slate-700 hover:bg-slate-100 font-medium"
                                            >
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
