import { useEffect, useState, type FormEvent } from 'react';
import { Head, router } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime } from '../../types';

interface AuditLogRow {
    id: number;
    action: string;
    actor_name: string;
    account_label: string | null;
    subject_type: string | null;
    subject_id: number | null;
    metadata: Record<string, unknown>;
    ip_address: string | null;
    created_at: string | null;
}

interface AuditLogsPageProps {
    logs: AuditLogRow[];
    actions: string[];
    accounts: Array<{ id: number; label: string }>;
    filters: {
        action: string;
        account_id: number | null;
        search: string;
    };
}

export default function AuditLogsIndex({ logs, actions, accounts, filters }: AuditLogsPageProps) {
    const [searchText, setSearchText] = useState(filters.search);

    useEffect(() => {
        setSearchText(filters.search);
    }, [filters.search]);

    const applyFilters = (next: Partial<typeof filters>) => {
        const merged = { ...filters, search: searchText, ...next };
        router.get(
            '/audit-logs',
            {
                action: merged.action || undefined,
                account_id: merged.account_id || undefined,
                search: merged.search || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const submitSearch = (e: FormEvent) => {
        e.preventDefault();
        applyFilters({ search: searchText });
    };

    return (
        <AppLayout
            title="Audit Log Operasional"
            subtitle="Catatan permanen seluruh aktivitas konfigurasi, perubahan izin, broadcast, dan sesi WAHA."
        >
            <Head title="Audit Log" />

            <div className="royale-card-lg p-4 mb-5 flex flex-wrap items-center gap-3">
                <select
                    value={filters.action}
                    onChange={(e) => applyFilters({ action: e.target.value })}
                    className="royale-input py-1.5 text-xs"
                >
                    <option value="">Semua Aksi</option>
                    {actions.map((act) => (
                        <option key={act} value={act}>
                            {act}
                        </option>
                    ))}
                </select>

                <select
                    value={filters.account_id ?? ''}
                    onChange={(e) => applyFilters({ account_id: e.target.value ? Number(e.target.value) : null })}
                    className="royale-input py-1.5 text-xs"
                >
                    <option value="">Semua Nomor WA</option>
                    {accounts.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.label}
                        </option>
                    ))}
                </select>

                <form onSubmit={submitSearch} className="flex gap-2 ml-auto">
                    <div className="relative">
                        <i
                            className="fa-solid fa-magnifying-glass text-[#7C82A1] text-xs absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"
                            aria-hidden="true"
                        />
                        <input
                            type="text"
                            value={searchText}
                            onChange={(e) => setSearchText(e.target.value)}
                            placeholder="Cari aktor, aksi, IP..."
                            className="royale-input pl-8 pr-3 py-1.5 text-xs w-56"
                        />
                    </div>
                    <button type="submit" className="royale-btn-primary py-1.5 px-3.5 text-xs">
                        <i className="fa-solid fa-filter" aria-hidden="true" />
                        Filter
                    </button>
                </form>
            </div>

            <div className="royale-card-lg overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="bg-[#FAFBFD] border-b border-[#E2E7F5] text-[#7C82A1] font-bold">
                        <tr>
                            <th className="px-5 py-3.5">Waktu (WIB)</th>
                            <th className="px-4 py-3.5">Aktor</th>
                            <th className="px-4 py-3.5">Aksi</th>
                            <th className="px-4 py-3.5">Nomor WA</th>
                            <th className="px-4 py-3.5">Metadata Non-Sensitif</th>
                            <th className="px-5 py-3.5">IP</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#F1F4FB]">
                        {logs.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="px-4 py-10 text-center text-[#7C82A1]">
                                    <i className="fa-solid fa-clock-rotate-left text-indigo-300 text-xl mb-2 block" aria-hidden="true" />
                                    Belum ada catatan audit log sesuai filter.
                                </td>
                            </tr>
                        ) : (
                            logs.map((log) => (
                                <tr key={log.id} className="hover:bg-[#FAFBFD] align-top transition-colors">
                                    <td className="px-5 py-3 whitespace-nowrap text-[#515678]">
                                        <i className="fa-regular fa-clock text-indigo-400 mr-1.5" aria-hidden="true" />
                                        {formatWibTime(log.created_at)} WIB
                                    </td>
                                    <td className="px-4 py-3 font-bold text-[#14162E]">{log.actor_name}</td>
                                    <td className="px-4 py-3">
                                        <span className="font-mono text-[11px] px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-800 font-semibold">
                                            {log.action}
                                        </span>
                                        {log.subject_type && (
                                            <div className="text-[10.5px] text-[#7C82A1] mt-1">
                                                {log.subject_type} #{log.subject_id}
                                            </div>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-[#515678]">{log.account_label ?? '-'}</td>
                                    <td className="px-4 py-3 font-mono text-[11px] text-[#515678] max-w-md break-all">
                                        {Object.keys(log.metadata).length > 0 ? JSON.stringify(log.metadata) : '-'}
                                    </td>
                                    <td className="px-5 py-3 font-mono text-[11px] text-[#7C82A1] whitespace-nowrap">
                                        {log.ip_address ?? '-'}
                                    </td>
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
